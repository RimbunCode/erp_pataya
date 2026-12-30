<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Models\Core\Log;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceTaxInvoice;
use App\Models\User\User;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoicePanel;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Spek finance-tax-invoice-issue, Requirement 4 dan 8 (Task 1.6): "tandai dibatalkan" dan "catat pengganti" Sales Invoice
 * lewat HTTP sungguhan. Pembatalan dan penggantian terjadi di Coretax; ERP hanya mencatat hasilnya.
 */
class SalesTaxInvoiceCancelReplaceTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    private const FIRST  = '0100002600000001';
    private const SECOND = '0100002600000002';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
    }

    private function recorded(?SalesInvoice $invoice = null, string $serial = self::FIRST): SalesInvoice {
        $invoice ??= $this->taxSalesInvoice();
        app(SalesInvoiceTaxInvoiceService::class)->record($invoice, '01', $serial, '2026-12-05');

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $permissions
     */
    private function cancel(SalesInvoice $invoice, array $payload = ['reason' => 'Salah nama pembeli'], array $permissions = ['issue_tax_invoice']): TestResponse {
        return $this->taxHttp(SalesInvoice::class, $permissions)->postJson(route('salesInvoices.taxInvoice.cancel', $invoice), $payload);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $permissions
     */
    private function replace(SalesInvoice $invoice, array $overrides = [], array $permissions = ['issue_tax_invoice']): TestResponse {
        return $this->taxHttp(SalesInvoice::class, $permissions)->postJson(route('salesInvoices.taxInvoice.replace', $invoice), [
            'tax_invoice_transaction_code' => '01',
            'tax_invoice_serial_number'    => self::SECOND,
            'tax_invoice_date'             => '2026-12-08',
            ...$overrides,
        ]);
    }

    // ---- Tandai dibatalkan ------------------------------------------------------------------------------------------

    public function test_marking_canceled_keeps_the_history_row_and_empties_the_invoice_columns(): void {
        $invoice = $this->recorded();

        $this->cancel($invoice, ['reason' => '  Salah nama pembeli '])->assertRedirect();

        $entry = SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $invoice->id)->sole();
        $this->assertSame('canceled', $entry->status);
        $this->assertSame(self::FIRST, $entry->serial_number, 'Nomor tetap tersimpan di riwayat.');
        $this->assertSame('Salah nama pembeli', $entry->reason);
        $this->assertSame($this->user->id, $entry->status_changed_by_id);
        $this->assertNotNull($entry->status_changed_at);

        $this->assertTaxColumnsEmpty('sales_invoices', $invoice->id);
    }

    public function test_marking_canceled_changes_no_other_column_and_no_ledger_data_and_not_the_allocator(): void {
        $this->mock(TaxInvoiceSerialAllocator::class, fn ($mock) => $mock->shouldNotReceive('nextSerial'));
        FinanceSetting::updateOrCreate(['singleton' => true], ['tax_invoice_serial_last_used' => 9]);
        $invoice = $this->recorded();
        $this->postTaxInvoiceJournal($invoice);
        $before = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
        $ledger = $this->ledgerFingerprint();

        $this->cancel($invoice)->assertRedirect();

        $after = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
        foreach (['submitted_at', 'status', 'code', 'amount', 'date', 'branch_id'] as $column) {
            $this->assertSame($before[$column], $after[$column], "Kolom {$column} tidak boleh berubah.");
        }
        $this->assertSame($ledger, $this->ledgerFingerprint());
        $this->assertSame(9, (int) FinanceSetting::query()->value('tax_invoice_serial_last_used'));
    }

    public function test_marking_canceled_is_audited_with_the_old_values_and_the_reason(): void {
        $invoice = $this->recorded();

        $this->cancel($invoice, ['reason' => 'Dibatalkan di Coretax'])->assertRedirect();

        $log = Log::query()->where('loggable_id', $invoice->id)->where('action', 'tax_invoice_canceled')->sole();
        $this->assertSame(self::FIRST, $log->data_before['tax_invoice_serial_number']);
        $this->assertNull($log->data_after['tax_invoice_serial_number']);
        $this->assertSame('Dibatalkan di Coretax', $log->data_after['reason']);
    }

    public function test_the_reason_is_required_and_limited(): void {
        $invoice = $this->recorded();

        foreach ([[], ['reason' => ''], ['reason' => '   '], ['reason' => str_repeat('a', 1001)]] as $payload) {
            $this->cancel($invoice, $payload)->assertUnprocessable()->assertJsonValidationErrors('reason');
        }

        $this->assertSame(self::FIRST, $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);
    }

    public function test_an_invoice_without_an_active_tax_invoice_cannot_be_marked_canceled(): void {
        $invoice = $this->taxSalesInvoice();

        $this->cancel($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $recorded = $this->recorded();
        $this->cancel($recorded)->assertRedirect();
        $this->cancel($recorded)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');
        $this->assertSame(1, SalesInvoiceTaxInvoice::query()->where('status', 'canceled')->count());
    }

    public function test_a_legacy_serial_without_history_is_refused_with_a_clear_message(): void {
        $invoice = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['tax_invoice_serial_number' => '040.0000000000001']);

        $this->cancel($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');
        $this->replace($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame('040.0000000000001', $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_a_canceled_invoice_can_still_have_its_tax_invoice_marked_canceled(): void {
        $invoice = $this->recorded();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['status' => json_encode([FormStatus::UNPAID->value, FormStatus::CANCELED->value])]);

        $this->cancel($invoice)->assertRedirect();

        $this->assertSame('canceled', SalesInvoiceTaxInvoice::query()->sole()->status);
    }

    public function test_after_canceling_a_new_number_can_be_recorded_but_the_canceled_number_stays_taken(): void {
        $invoice = $this->recorded();
        $this->cancel($invoice)->assertRedirect();

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.record', $invoice), [
            'tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::FIRST, 'tax_invoice_date' => '2026-12-06',
        ])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.record', $invoice), [
            'tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-06',
        ])->assertRedirect();

        $this->assertSame(self::SECOND, $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(['canceled', 'active'], SalesInvoiceTaxInvoice::query()->orderBy('recorded_at')->orderBy('id')->pluck('status')->all());
    }

    public function test_cancel_and_replace_need_the_issue_permission(): void {
        $invoice = $this->recorded();

        $this->cancel($invoice, permissions: ['read', 'write', 'cancel'])->assertForbidden();
        $this->replace($invoice, permissions: ['read', 'write', 'cancel'])->assertForbidden();

        $this->assertSame(self::FIRST, $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function creatorOnlyActions(): array {
        return ['cancel' => ['cancel'], 'replace' => ['replace']];
    }

    #[DataProvider('creatorOnlyActions')]
    public function test_the_creator_only_permission_blocks_cancel_and_replace_of_documents_made_by_others(string $action): void {
        $others = $this->taxSalesInvoice(['created_by_id' => User::factory()->create()->id]);
        $this->seedActiveTaxInvoice($others, self::FIRST);
        $mine = $this->taxSalesInvoice(['created_by_id' => $this->user->id]);
        $this->seedActiveTaxInvoice($mine, '0100002600000009');
        $payload = $action === 'cancel'
            ? ['reason' => 'x']
            : ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-05'];

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route("salesInvoices.taxInvoice.{$action}", $others), $payload)->assertForbidden();

        $this->assertSame(self::FIRST, $others->fresh()->tax_invoice_serial_number);
        $this->assertSame(1, SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $others->id)->count());
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $others->id)->sole()->status);
        $this->assertSame(2, SalesInvoiceTaxInvoice::query()->count());

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route("salesInvoices.taxInvoice.{$action}", $mine), $payload)->assertRedirect();
    }

    /**
     * Revisi hasil amend yang disetujui dan dibuat pengguna uji; faktur asalnya punya Faktur Pajak aktif dan dibuat `$creatorId`.
     *
     * @return array{0: SalesInvoice, 1: SalesInvoice} faktur asal dan revisi
     */
    private function amendedPair(string $creatorId, string $serial = self::FIRST): array {
        $original = $this->taxSalesInvoice(['created_by_id' => $creatorId]);
        $this->seedActiveTaxInvoice($original, $serial);
        $original->fresh()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $revision = $original->fresh()->amend();
        DB::table('sales_invoices')->where('id', $revision->id)->update([
            'status' => json_encode([FormStatus::UNPAID->value]), 'submitted_at' => '2026-12-02 09:00:00', 'created_by_id' => $this->user->id,
        ]);

        return [$original->fresh(), $revision->fresh()];
    }

    public function test_the_creator_only_permission_refuses_a_replacement_whose_target_was_made_by_someone_else(): void {
        [$original, $revision] = $this->amendedPair(User::factory()->create()->id);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route('salesInvoices.taxInvoice.replace', $revision), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-08'])
            ->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);
        $this->assertSame(self::FIRST, $original->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $revision->id)->count());
        $this->assertNull($revision->fresh()->tax_invoice_serial_number);
    }

    public function test_the_creator_only_permission_allows_a_replacement_whose_target_was_made_by_the_same_user(): void {
        [$original, $revision] = $this->amendedPair($this->user->id);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route('salesInvoices.taxInvoice.replace', $revision), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-08'])
            ->assertRedirect();

        $this->assertSame('replaced', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);
        $this->assertSame(self::SECOND, $revision->fresh()->tax_invoice_serial_number);
    }

    public function test_the_full_permission_allows_a_replacement_whose_target_was_made_by_someone_else(): void {
        [$original, $revision] = $this->amendedPair(User::factory()->create()->id);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])
            ->postJson(route('salesInvoices.taxInvoice.replace', $revision), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-08'])
            ->assertRedirect();

        $this->assertSame('replaced', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);
        $this->assertNull($original->fresh()->tax_invoice_serial_number);
    }

    public function test_the_panel_does_not_offer_replace_when_the_creator_only_target_was_made_by_someone_else(): void {
        [, $revision] = $this->amendedPair(User::factory()->create()->id);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true);
        $panel = app(TaxInvoicePanel::class)->forSales(SalesInvoice::query()->findOrFail($revision->id));

        $this->assertFalse($panel['can_replace']);
        $this->assertNull($panel['replace_target']);
        $this->assertTrue($panel['can_record'], 'Faktur sendiri tetap boleh dicatat normal.');

        [, $ownRevision] = $this->amendedPair($this->user->id, '0100002600000007');
        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true);
        $this->assertTrue(app(TaxInvoicePanel::class)->forSales(SalesInvoice::query()->findOrFail($ownRevision->id))['can_replace']);
    }

    public function test_cancel_and_replace_of_another_branch_invoice_are_answered_404(): void {
        [$limited, $own, $other] = $this->limitedTaxUser();
        $foreign                 = $this->taxSalesInvoice(['branch_id' => $other->id]);
        $this->seedActiveTaxInvoice($foreign, self::FIRST);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], user: $limited, currentBranch: $own->id)
            ->postJson(route('salesInvoices.taxInvoice.cancel', $foreign), ['reason' => 'x'])->assertNotFound();
        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], user: $limited, currentBranch: $own->id)
            ->postJson(route('salesInvoices.taxInvoice.replace', $foreign), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-05'])->assertNotFound();

        $this->assertSame(self::FIRST, $foreign->fresh()->tax_invoice_serial_number);
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);
    }

    public function test_the_service_refuses_cancel_and_replace_on_a_branch_the_actor_cannot_reach(): void {
        [$limited, , $other] = $this->limitedTaxUser();
        $foreign             = $this->taxSalesInvoice(['branch_id' => $other->id]);
        $this->seedActiveTaxInvoice($foreign, self::FIRST);
        $this->actingAs($limited);
        session(['currentBranch' => null]);

        foreach ([
            fn () => app(SalesInvoiceTaxInvoiceService::class)->markCanceled($foreign, 'x'),
            fn () => app(SalesInvoiceTaxInvoiceService::class)->recordReplacement($foreign, '01', self::SECOND, '2026-12-05'),
        ] as $action) {
            try {
                $action();
                $this->fail('Aksi atas faktur cabang lain harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('tax_invoice', $e->errors());
            } catch (ModelNotFoundException) {
                // Sejak SEC-10 baca-ulang terkunci faktur memakai scope cabang (gagal-tertutup): faktur yang tak terjangkau ditolak
                // sebagai tidak ditemukan, sebelum pemeriksaan cabang milik service sendiri. Keduanya penolakan tanpa efek.
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);
    }

    // ---- Catat pengganti --------------------------------------------------------------------------------------------

    public function test_recording_a_replacement_marks_the_old_row_replaced_and_copies_the_new_one_to_the_columns(): void {
        $invoice = $this->recorded();
        $old     = SalesInvoiceTaxInvoice::query()->sole();

        $this->replace($invoice, ['reason' => '  Koreksi alamat '])->assertRedirect();

        $old->refresh();
        $new = SalesInvoiceTaxInvoice::query()->where('serial_number', self::SECOND)->sole();
        $this->assertSame('replaced', $old->status);
        $this->assertSame($this->user->id, $old->status_changed_by_id);
        $this->assertSame('replacement', $new->kind);
        $this->assertSame('active', $new->status);
        $this->assertSame($old->id, $new->replaces_id);
        $this->assertSame('Koreksi alamat', $new->reason);
        $this->assertSame('2026-12-08', $new->tax_invoice_date->toDateString());

        $columns = $this->taxColumns('sales_invoices', $invoice->id);
        $this->assertSame(self::SECOND, $columns['tax_invoice_serial_number']);
        $this->assertSame(TaxInvoiceRules::storedDate('2026-12-08'), $columns['tax_invoice_date']);
        $this->assertSame($old->id, $new->replaces->id);
        $this->assertSame($new->id, $old->replacedBy->id);
    }

    public function test_the_reason_of_a_replacement_is_optional(): void {
        $invoice = $this->recorded();

        $this->replace($invoice)->assertRedirect();

        $this->assertNull(SalesInvoiceTaxInvoice::query()->where('serial_number', self::SECOND)->sole()->reason);
        $this->replace($this->recorded(null, '0100002600000003'), ['tax_invoice_serial_number' => '0100002600000004', 'reason' => str_repeat('a', 1001)])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_a_replacement_changes_nothing_but_the_tax_columns_and_never_touches_the_ledger_or_the_allocator(): void {
        $this->mock(TaxInvoiceSerialAllocator::class, fn ($mock) => $mock->shouldNotReceive('nextSerial'));
        FinanceSetting::updateOrCreate(['singleton' => true], ['tax_invoice_serial_last_used' => 9]);
        $invoice = $this->recorded();
        $this->postTaxInvoiceJournal($invoice);
        $before = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
        $ledger = $this->ledgerFingerprint();

        $this->replace($invoice)->assertRedirect();

        $after = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
        foreach (['submitted_at', 'status', 'code', 'amount', 'date', 'branch_id'] as $column) {
            $this->assertSame($before[$column], $after[$column], "Kolom {$column} tidak boleh berubah.");
        }
        $this->assertSame($ledger, $this->ledgerFingerprint());
        $this->assertSame(9, (int) FinanceSetting::query()->value('tax_invoice_serial_last_used'));
    }

    public function test_a_replacement_is_audited(): void {
        $invoice = $this->recorded();

        $this->replace($invoice, ['reason' => 'Koreksi'])->assertRedirect();

        $log = Log::query()->where('loggable_id', $invoice->id)->where('action', 'tax_invoice_replaced')->sole();
        $this->assertSame(self::FIRST, $log->data_before['tax_invoice_serial_number']);
        $this->assertSame(self::SECOND, $log->data_after['tax_invoice_serial_number']);
        $this->assertSame(self::FIRST, $log->data_after['replaces_serial_number']);
    }

    public function test_a_replacement_needs_something_to_replace_and_a_valid_number_and_date(): void {
        $plain = $this->taxSalesInvoice();
        $this->replace($plain)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $invoice = $this->recorded();
        $this->replace($invoice, ['tax_invoice_serial_number' => self::FIRST])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
        $this->replace($invoice, ['tax_invoice_serial_number' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
        $this->replace($invoice, ['tax_invoice_date' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');
        $this->replace($invoice, ['tax_invoice_date' => '2026-12-12'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');

        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);
        $this->assertSame(self::FIRST, $invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_the_replacement_date_is_bounded_by_the_replaced_tax_invoice_not_the_invoice_date(): void {
        // Faktur bertanggal sebelum Faktur Pajak (5 Des): tanggal faktur bukan batas bawah pengganti (U-FP-18).
        $invoice = $this->recorded();

        $response = $this->replace($invoice, ['tax_invoice_date' => '2026-12-04'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');
        $this->assertSame(__('finances/taxInvoice.errors.date_before_replaced', ['date' => '2026-12-05']), $response->json('errors.tax_invoice_date.0'));
        $this->replace($invoice, ['tax_invoice_date' => '2026-12-12'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);

        $this->replace($invoice, ['tax_invoice_date' => '2026-12-11'])->assertRedirect();
        $this->assertSame('2026-12-11', SalesInvoiceTaxInvoice::query()->where('status', 'active')->sole()->tax_invoice_date->toDateString());
    }

    public function test_the_replacement_date_may_equal_the_replaced_date_and_the_service_enforces_the_same_bounds(): void {
        $invoice = $this->recorded();

        $this->replace($invoice, ['tax_invoice_date' => '2026-12-05'])->assertRedirect();

        $service = app(SalesInvoiceTaxInvoiceService::class);
        try {
            $service->recordReplacement($invoice->fresh(), '01', '0100002600000003', '2026-12-04');
            $this->fail('Tanggal sebelum Faktur Pajak yang diganti harus ditolak service.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tax_invoice_date', $e->errors());
        }
    }

    public function test_the_creator_only_permission_does_not_reveal_the_date_of_a_target_made_by_someone_else(): void {
        [$original, $revision] = $this->amendedPair(User::factory()->create()->id);

        $response = $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route('salesInvoices.taxInvoice.replace', $revision), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SECOND, 'tax_invoice_date' => '2026-12-04'])
            ->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $response->assertJsonMissingValidationErrors('tax_invoice_date');
        $this->assertStringNotContainsString('2026-12-05', $response->getContent());
        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $original->id)->sole()->status);
    }

    public function test_a_normal_tax_invoice_keeps_the_invoice_date_lower_bound(): void {
        $invoice = $this->taxSalesInvoice();

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'])->postJson(route('salesInvoices.taxInvoice.record', $invoice), [
            'tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::FIRST, 'tax_invoice_date' => '2026-11-30',
        ])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');
    }

    public function test_a_replacement_can_follow_a_replacement_and_the_chain_is_kept(): void {
        $invoice = $this->recorded();
        $this->replace($invoice)->assertRedirect();
        $this->replace($invoice, ['tax_invoice_serial_number' => '0100002600000003'])->assertRedirect();

        $rows = SalesInvoiceTaxInvoice::query()->orderBy('recorded_at')->orderBy('id')->get();
        $this->assertSame(['replaced', 'replaced', 'active'], $rows->pluck('status')->all());
        $this->assertSame([null, $rows[0]->id, $rows[1]->id], $rows->pluck('replaces_id')->all());
        $this->assertSame('0100002600000003', $invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_a_replacement_still_needs_an_approved_invoice(): void {
        $invoice = $this->recorded();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->replace($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame('active', SalesInvoiceTaxInvoice::query()->sole()->status);
    }

    public function test_an_invoice_returned_later_keeps_its_tax_invoice_and_can_still_be_replaced(): void {
        $original = $this->recorded();
        $this->taxSalesInvoice(['return_against_id' => $original->id]);
        DB::table('sales_invoices')->where('id', $original->id)->update(['status' => json_encode([FormStatus::RETURNED->value])]);
        $before = $this->taxColumns('sales_invoices', $original->id);

        $this->assertSame($before, $this->taxColumns('sales_invoices', $original->id), 'Retur tidak menyentuh Faktur Pajak asal.');
        $this->replace($original)->assertRedirect();

        $this->assertSame(self::SECOND, $original->fresh()->tax_invoice_serial_number);
    }
}
