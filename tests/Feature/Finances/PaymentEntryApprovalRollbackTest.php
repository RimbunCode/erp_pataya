<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Events\Core\ApprovalDecided;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Finances\Account;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\SalesInvoice;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Approve berskema atas Payment Entry (Requirement 13.7, Q-P2-40): kegagalan `onApproved` (peran akun tak
 * ter-resolve) menggulung keputusan approval sehingga instance dan step tetap pending, dokumen tetap
 * `need_approval`, dan approver dapat mengulang setelah Posting Profile dilengkapi.
 */
class PaymentEntryApprovalRollbackTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private Account $cash;
    private Account $receivable;
    private PaymentEntry $payment;
    private ApprovalInstanceStep $step;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class]);
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->enableEnginePosting(['receivable' => $this->receivable]);
        $method = $this->makeCashPaymentMethod($this->cash);

        $invoice       = $this->makeUnpaidSalesInvoice(1_000_000);
        $this->payment = $this->makePaymentEntry($invoice, 1_000_000, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'status' => [FormStatus::NEED_APPROVAL]]);

        $role = Role::create(['name' => 'Approver Pembayaran', 'description' => '']);
        DB::table('user_role')->insert(['user_id' => $this->user->id, 'role_id' => $role->id, 'created_at' => now(), 'updated_at' => now()]);

        $creator = User::factory()->create();
        $this->payment->forceFill(['created_by_id' => $creator->id])->saveQuietly();
        $this->role = $role;
    }

    private Role $role;

    private function createInstance(bool $advanced): void {
        $this->createScheme($advanced);

        // Pengaju bukan approver, supaya langkahnya tidak disetujui otomatis.
        $this->actingAs(User::findOrFail($this->payment->created_by_id));
        $instance   = ApprovalInstance::makeInstance($this->payment);
        $this->step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->firstOrFail();
        $this->assertSame(FormStatus::PENDING->value, $this->step->status->value);
        $this->actingAs($this->user);
    }

    private function createScheme(bool $advanced): void {
        $schemeId = (string) str()->ulid();
        DB::table('approval_schemes')->insert([
            'id'            => $schemeId,
            'name'          => 'Skema Payment Entry',
            'permission_id' => DB::table('permissions')->where('model', PaymentEntry::class)->value('id'),
            'name_model'    => 'PaymentEntry',
            'model'         => PaymentEntry::class,
            'is_active'     => 1,
            'is_example'    => 0,
            'trigger_on'    => 'submit',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
        $stepId = (string) str()->ulid();
        DB::table('approval_scheme_steps')->insert([
            'id'                 => $stepId,
            'sequence'           => 0,
            'approval_scheme_id' => $schemeId,
            'approver_type'      => 'role',
            'approverable_type'  => Role::class,
            'approverable_id'    => $this->role->id,
            'is_advanced'        => $advanced,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
        if ($advanced) {
            $other = Role::create(['name' => 'Approver Paralel', 'description' => '']);
            foreach ([$this->role, $other] as $approverRole) {
                DB::table('approval_scheme_step_approvers')->insert([
                    'id'                      => (string) str()->ulid(),
                    'approval_scheme_step_id' => $stepId,
                    'approver_type'           => 'role',
                    'approverable_type'       => Role::class,
                    'approverable_id'         => $approverRole->id,
                    'created_at'              => now(),
                    'updated_at'              => now(),
                ]);
            }
        }
    }

    private function approve(): TestResponse {
        return $this->actingAs($this->user)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $this->step->id), ['decision' => 'approve']);
    }

    public function test_unresolved_role_rolls_back_the_approval_so_the_approver_can_retry_after_the_profile_is_completed(): void {
        $this->createInstance(false);
        Event::fake([ApprovalDecided::class]);
        $level = DB::transactionLevel();
        Account::whereKey($this->receivable->id)->update(['is_group' => true]);

        $this->approve()->assertStatus(422)->assertJsonValidationErrors(['status']);

        Event::assertNotDispatched(ApprovalDecided::class);
        $this->assertSame($level, DB::transactionLevel(), 'Tidak ada transaksi menggantung.');
        $this->assertSame(FormStatus::PENDING->value, $this->step->fresh()->status->value);
        $this->assertNull($this->step->fresh()->acted_by_id);
        $this->assertSame(FormStatus::PENDING->value, $this->step->approvalInstance->fresh()->status->value);
        $this->assertContains(FormStatus::NEED_APPROVAL, $this->payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
        // Alokasi ditulis sebelum posting, jadi harus ikut tergulung (Finance Fase 4, Requirement 12.4).
        $this->assertSame(0, DB::table('payment_allocations')->count());

        // Profil dilengkapi: approve ulang berhasil.
        Account::whereKey($this->receivable->id)->update(['is_group' => false]);
        $this->approve()->assertRedirect();

        Event::assertDispatched(ApprovalDecided::class, 1);
        $this->assertSame(FormStatus::APPROVED->value, $this->step->fresh()->status->value);
        $this->assertSame(FormStatus::APPROVED->value, $this->step->approvalInstance->fresh()->status->value);
        $this->assertContains(FormStatus::PAID, $this->payment->fresh()->status);
        $this->assertSame(1, Journal::query()->count());
        $this->assertSame(1, DB::table('payment_allocations')->where('status', 'active')->count());
    }

    /**
     * R-1 (keputusan pemilik produk 3 Desember 2026): pihak yang bukan pemilik invoice ditolak juga saat disetujui;
     * keputusan approval digulung seluruhnya.
     */
    public function test_a_party_that_does_not_own_the_invoice_rolls_back_the_approval(): void {
        $this->createInstance(false);
        $ownerId = $this->makeCustomerId();
        DB::table('sales_invoices')->where('id', $this->payment->paymentable_id)->update(['customer_id' => $ownerId]);
        Event::fake([ApprovalDecided::class]);
        $level = DB::transactionLevel();

        $this->approve()->assertStatus(422)->assertJsonValidationErrors(['partyable' => trans('finances/paymentEntry.errors.party_not_invoice_owner_approval')]);

        Event::assertNotDispatched(ApprovalDecided::class);
        $this->assertSame($level, DB::transactionLevel(), 'Tidak ada transaksi menggantung.');
        $this->assertSame(FormStatus::PENDING->value, $this->step->fresh()->status->value);
        $this->assertSame(FormStatus::PENDING->value, $this->step->approvalInstance->fresh()->status->value);
        $this->assertContains(FormStatus::NEED_APPROVAL, $this->payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
        $this->assertEqualsWithDelta(0, (float) SalesInvoice::whereKey($this->payment->paymentable_id)->value('paid_amount'), 0.01);

        // Pihak diperbaiki: approve ulang berhasil.
        DB::table('payment_entries')->where('id', $this->payment->id)->update(['partyable_id' => $ownerId]);
        $this->approve()->assertRedirect();

        $this->assertContains(FormStatus::PAID, $this->payment->fresh()->status);
        $this->assertSame(1, Journal::query()->count());
    }

    public function test_parallel_approver_child_rows_return_to_pending_after_rollback(): void {
        $this->createInstance(true);
        Event::fake([ApprovalDecided::class]);
        Account::whereKey($this->receivable->id)->update(['is_group' => true]);

        $this->approve()->assertStatus(422);

        Event::assertNotDispatched(ApprovalDecided::class);
        $this->assertSame(FormStatus::PENDING->value, $this->step->fresh()->status->value);
        $children = $this->step->approvers()->get();
        $this->assertCount(2, $children);
        $this->assertTrue($children->every(fn ($child) => $child->status->value === FormStatus::PENDING->value && $child->acted_by_id === null));
        $this->assertContains(FormStatus::NEED_APPROVAL, $this->payment->fresh()->status);

        Account::whereKey($this->receivable->id)->update(['is_group' => false]);
        $this->approve()->assertRedirect();

        $this->assertSame(FormStatus::APPROVED->value, $this->step->fresh()->status->value);
        $this->assertSame(FormStatus::APPROVED->value, $this->step->approvalInstance->fresh()->status->value);
        $this->assertContains(FormStatus::PAID, $this->payment->fresh()->status);
    }

    // T-4 (keputusan pemilik produk 13 Desember 2026): transfer internal dapat diajukan dan disetujui; menggantikan R2-1.

    private function turnIntoTransfer(bool $legacy, FormStatus $status = FormStatus::NEED_APPROVAL, bool $withAccounts = true): void {
        $columns = ['payment_type' => 'internal_transfer', 'status' => json_encode([$status->value])];
        if ($withAccounts) {
            $columns += ['account_paid_from_id' => $this->makeAccount('1110', 'Bank A', 'asset', 'debit', 'bank')->id, 'account_paid_to_id' => $this->makeAccount('1120', 'Bank B', 'asset', 'debit', 'bank')->id];
        } else {
            $columns += ['account_paid_from_id' => null, 'account_paid_to_id' => null];
        }
        if (! $legacy) {
            $columns += ['party_type' => null, 'partyable_type' => null, 'partyable_id' => null, 'paymentable_type' => null, 'paymentable_id' => null];
        }
        DB::table('payment_entries')->where('id', $this->payment->id)->update($columns);
        $this->payment = $this->payment->fresh();
    }

    private function asSubmitter(): static {
        // Pengaju bukan approver, supaya pengajuan tidak disetujui otomatis.
        DB::table('user_role')->where('user_id', $this->user->id)->where('role_id', $this->role->id)->delete();

        return $this->actingAs($this->user)
            ->withSession([
                'permissions'         => [PaymentEntry::class => [0 => [['model' => PaymentEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true, 'submit' => true, 'cancel' => true]]]]],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class]);
    }

    public function test_submitting_a_valid_internal_transfer_under_a_scheme_waits_for_approval_without_a_journal(): void {
        $this->createScheme(false);
        $this->turnIntoTransfer(false, FormStatus::DRAFT);

        $this->asSubmitter()->putJson(route('paymentEntries.submit', $this->payment->id))->assertRedirect();

        $this->assertContains(FormStatus::NEED_APPROVAL, $this->payment->fresh()->status);
        $this->assertSame(1, ApprovalInstance::query()->count());
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_submitting_an_internal_transfer_without_accounts_under_a_scheme_is_rejected_before_it_waits_for_approval(): void {
        $this->createScheme(false);
        $this->turnIntoTransfer(false, FormStatus::DRAFT, withAccounts: false);
        $code  = $this->payment->code;
        $level = DB::transactionLevel();

        $this->asSubmitter()->putJson(route('paymentEntries.submit', $this->payment->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['account_paid_from' => trans('finances/paymentEntry.errors.transfer_account_required')]);

        $this->assertSame($level, DB::transactionLevel(), 'Tidak ada transaksi menggantung.');
        $this->assertContains(FormStatus::DRAFT, $this->payment->fresh()->status);
        $this->assertSame($code, $this->payment->fresh()->code);
        $this->assertSame(0, ApprovalInstance::query()->count());
        $this->assertSame(0, ApprovalInstanceStep::query()->count());
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_the_same_scheme_makes_a_receive_draft_wait_for_approval(): void {
        // Pembanding tes di atas: skema memang berlaku pada submit.
        $this->createScheme(false);
        DB::table('payment_entries')->where('id', $this->payment->id)->update(['status' => json_encode([FormStatus::DRAFT->value])]);

        $this->asSubmitter()->putJson(route('paymentEntries.submit', $this->payment->id))->assertRedirect();

        $this->assertContains(FormStatus::NEED_APPROVAL, $this->payment->fresh()->status);
        $this->assertSame(1, ApprovalInstance::query()->count());
    }

    public function test_approving_a_waiting_internal_transfer_posts_its_journal(): void {
        $this->createInstance(false);
        $this->turnIntoTransfer(false);

        $this->approve()->assertRedirect();

        $this->assertContains(FormStatus::PAID, $this->payment->fresh()->status);
        $journal = Journal::query()->sole();
        $this->assertSame(2, DB::table('general_ledgers')->where('journal_id', $journal->id)->count());
        $this->assertSame(0, DB::table('payment_allocations')->count());
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: string}>
     */
    public static function unsuitableWaitingTransfers(): array {
        return [
            'draft lama berisi pihak dan dokumen' => [true, true, 'payment_type'],
            'tanpa akun'                          => [false, false, 'account_paid_from'],
        ];
    }

    #[DataProvider('unsuitableWaitingTransfers')]
    public function test_approving_a_waiting_internal_transfer_that_is_not_valid_is_rejected_and_rolled_back(bool $legacy, bool $withAccounts, string $field): void {
        $this->createInstance(false);
        $this->turnIntoTransfer($legacy, withAccounts: $withAccounts);
        Event::fake([ApprovalDecided::class]);
        $level = DB::transactionLevel();

        $this->approve()->assertStatus(422)->assertJsonValidationErrors([$field]);

        Event::assertNotDispatched(ApprovalDecided::class);
        $this->assertSame($level, DB::transactionLevel(), 'Tidak ada transaksi menggantung.');
        $this->assertSame(FormStatus::PENDING->value, $this->step->fresh()->status->value);
        $this->assertNull($this->step->fresh()->acted_by_id);
        $this->assertSame(FormStatus::PENDING->value, $this->step->approvalInstance->fresh()->status->value);
        $this->assertContains(FormStatus::NEED_APPROVAL, $this->payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_a_waiting_internal_transfer_can_still_be_rejected(): void {
        $this->createInstance(false);
        $this->turnIntoTransfer(false);

        $this->actingAs($this->user)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $this->step->id), ['decision' => 'reject', 'notes' => 'Ditolak'])
            ->assertRedirect();

        $this->assertContains(FormStatus::REJECTED, $this->payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_a_waiting_internal_transfer_can_still_be_canceled(): void {
        $this->createInstance(false);
        $this->turnIntoTransfer(false);

        $this->asSubmitter()->putJson(route('paymentEntries.cancel', $this->payment->id))->assertRedirect();

        $this->assertContains(FormStatus::CANCELED, $this->payment->fresh()->status);
    }

    public function test_cancel_locks_the_approval_instance_before_the_document_and_cancels_the_pending_step(): void {
        // Q-P2-42: urutan kunci cancel = approve (instance -> step -> dokumen). SQLite tidak menampilkan
        // `for update`, jadi urutan dibuktikan lewat urutan query: instance dibaca sebelum paymentable/dokumen.
        $this->createInstance(false);
        $payment = $this->payment->fresh();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        app(PaymentEntryService::class)->cancel($payment);

        $position = function (string $table) use ($queries): int|false {
            foreach ($queries as $index => $sql) {
                if (str_contains($sql, "from \"{$table}\"")) {
                    return $index;
                }
            }

            return false;
        };
        $instance = $position('approval_instances');
        $this->assertNotFalse($instance);
        $this->assertLessThan($position('sales_invoices'), $instance, 'Instance approval dikunci sebelum paymentable.');
        $this->assertLessThan($position('payment_entries'), $instance, 'Instance approval dikunci sebelum Payment Entry.');

        $this->assertContains(FormStatus::CANCELED, $this->payment->fresh()->status);
        $this->assertSame(FormStatus::CANCELED->value, $this->step->fresh()->status->value);
    }
}
