<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 10 (temuan verifikasi browser 17 Desember 2026): halaman detail Payment Entry tidak boleh
 * memuat relasi secara lazy, dan akun tujuan/asal tidak boleh dimuat lewat dua query akun yang sama (pola yang
 * ditandai detektor N+1 sebagai `PaymentEntry->Account`).
 */
class PaymentEntryShowQueriesTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private Account $cash;
    private Account $receivable;

    protected function setUp(): void {
        parent::setUp();

        // SQLite uji tidak punya json_overlaps (fungsi MySQL) yang dipakai controller; pola PaymentEntryHttpTest.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', function (?string $a, ?string $b): int {
            $left  = json_decode($a ?? '[]', true) ?? [];
            $right = json_decode($b ?? '[]', true) ?? [];

            return array_intersect($left, $right) !== [] ? 1 : 0;
        }, 2);

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PaymentMethod::class, PostingProfile::class]);
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->enableEnginePosting(['receivable' => $this->receivable]);
    }

    protected function tearDown(): void {
        Model::preventLazyLoading(false);
        Model::handleLazyLoadingViolationUsing(null);

        parent::tearDown();
    }

    private function http(): static {
        $permissions = [PaymentEntry::class => [0 => [[
            'model'       => PaymentEntry::class, 'level' => 0, 'only_creator' => false,
            'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'delete' => true, 'cancel' => true, 'submit' => true],
        ]]]];

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    private function approvedPayment(): PaymentEntry {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 500_000, $this->receivable, $this->cash);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    /**
     * Pengaman umum: tes ini sendiri hijau juga sebelum perbaikan (relasinya memang sudah di-eager load); bukti
     * regresi temuannya ada di tes jumlah query di bawah.
     */
    public function test_show_loads_no_relation_lazily(): void {
        $payment = $this->approvedPayment();

        $violations = [];
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) use (&$violations): void {
            $violations[] = $model::class . '::' . $relation;
        });

        $this->http()->get(route('paymentEntries.show', $payment))->assertOk();

        $this->assertSame([], $violations);
    }

    /**
     * @return list<string>
     */
    private function accountQueriesDuring(callable $callback): array {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/from "accounts"/i', $query->sql) === 1 && str_contains($query->sql, 'in (')) {
                $queries[] = $query->sql;
            }
        });
        $callback();

        return $queries;
    }

    public function test_show_reads_the_accounts_in_a_single_query_and_carries_both(): void {
        $payment = $this->approvedPayment();

        $queries = $this->accountQueriesDuring(function () use ($payment): void {
            $this->http()->get(route('paymentEntries.show', $payment))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('paymentEntry.account_paid_to.id', $payment->account_paid_to_id)
                    ->where('paymentEntry.account_paid_from.id', $payment->account_paid_from_id));
        });

        $this->assertCount(1, $queries, implode("\n", $queries));
    }

    public function test_show_still_carries_a_soft_deleted_account(): void {
        $payment = $this->approvedPayment();
        Account::query()->whereKey($payment->account_paid_to_id)->first()->delete();

        $this->http()->get(route('paymentEntries.show', $payment))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('paymentEntry.account_paid_to.id', $payment->account_paid_to_id)
                ->where('paymentEntry.account_paid_from.id', $payment->account_paid_from_id));
    }

    public function test_partially_selected_model_falls_back_to_the_regular_load(): void {
        $payment = $this->approvedPayment();
        $partial = PaymentEntry::query()->select(['id', 'account_paid_to_id'])->find($payment->id);

        $partial->loadRelations(['accountPaidTo', 'accountPaidFrom'], withTrashed: true);

        $this->assertTrue($partial->relationLoaded('accountPaidTo'));
        $this->assertTrue($partial->relationLoaded('accountPaidFrom'));
        $this->assertSame($payment->account_paid_to_id, $partial->accountPaidTo?->id);
    }
}
