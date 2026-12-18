<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Models\Core\Log;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\PurchaseInvoice;
use App\Models\User\User;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\TaxInvoice\PurchaseInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Spek finance-tax-invoice-issue, Requirement 5 (Task 2.3): Faktur Pajak Masukan Purchase Invoice dicatat dari dokumen pemasok,
 * boleh diubah, diaudit, dan dikosongkan saat faktur dibatalkan. Hari uji 11 Desember 2026.
 */
class PurchaseTaxInvoiceRecordTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    private const SERIAL = '010.000-26.00000101';
    private const DIGITS = '0100002600000101';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  list<string>  $permissions
     */
    private function record(PurchaseInvoice $invoice, array $overrides = [], array $permissions = ['record_tax_invoice']): TestResponse {
        return $this->taxHttp(PurchaseInvoice::class, $permissions)->postJson(route('purchaseInvoices.taxInvoice.record', $invoice), [
            'tax_invoice_transaction_code' => '01',
            'tax_invoice_serial_number'    => self::SERIAL,
            'tax_invoice_date'             => '2026-11-20',
            ...$overrides,
        ]);
    }

    public function test_recording_copies_the_supplier_document_data_and_the_computed_amounts_to_the_invoice(): void {
        $invoice = $this->taxPurchaseInvoice();

        $this->record($invoice)->assertRedirect();

        $columns = $this->taxColumns('purchase_invoices', $invoice->id);
        $this->assertSame('01', $columns['tax_invoice_transaction_code']);
        $this->assertSame(self::DIGITS, $columns['tax_invoice_serial_number']);
        $this->assertSame(TaxInvoiceRules::storedDate('2026-11-20'), $columns['tax_invoice_date']);
        $this->assertEqualsWithDelta(10000, $columns['tax_invoice_dpp_amount'], 0.001);
        $this->assertEqualsWithDelta(1100, $columns['tax_invoice_ppn_amount'], 0.001);
        $this->assertEqualsWithDelta(0, $columns['tax_invoice_ppnbm_amount'], 0.001);
    }

    public function test_the_date_may_precede_the_invoice_date_but_not_be_in_the_future(): void {
        $invoice = $this->taxPurchaseInvoice();

        $this->record($invoice, ['tax_invoice_date' => '2026-12-12'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_date');
        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);

        $this->record($invoice, ['tax_invoice_date' => self::TAX_TODAY])->assertRedirect();
        $this->record($invoice, ['tax_invoice_date' => '2026-01-02'])->assertRedirect();
    }

    public function test_it_changes_nothing_but_the_tax_columns_and_never_touches_the_ledger_or_the_allocator(): void {
        $this->mock(TaxInvoiceSerialAllocator::class, fn ($mock) => $mock->shouldNotReceive('nextSerial'));
        FinanceSetting::updateOrCreate(['singleton' => true], ['tax_invoice_serial_last_used' => 3]);
        $invoice = $this->taxPurchaseInvoice();
        $before  = (array) DB::table('purchase_invoices')->where('id', $invoice->id)->first();
        $ledger  = $this->ledgerFingerprint();

        $this->record($invoice)->assertRedirect();

        $after   = (array) DB::table('purchase_invoices')->where('id', $invoice->id)->first();
        $changed = array_values(array_diff(array_keys(array_diff_assoc($after, $before)), ['updated_at']));
        sort($changed);
        $this->assertSame([
            'tax_invoice_date', 'tax_invoice_dpp_amount', 'tax_invoice_ppn_amount', 'tax_invoice_serial_number', 'tax_invoice_transaction_code',
        ], $changed);
        $this->assertSame('2026-12-01 09:00:00', $after['submitted_at']);
        $this->assertSame($before['status'], $after['status']);
        $this->assertSame($ledger, $this->ledgerFingerprint());
        $this->assertSame(3, (int) FinanceSetting::query()->value('tax_invoice_serial_last_used'));
    }

    public function test_recording_again_edits_the_data_and_both_changes_are_audited(): void {
        $invoice = $this->taxPurchaseInvoice();
        $this->record($invoice)->assertRedirect();

        $this->record($invoice, ['tax_invoice_serial_number' => '010.000-26.00000102', 'tax_invoice_transaction_code' => '04', 'tax_invoice_date' => '2026-11-25'])->assertRedirect();

        $this->assertSame('0100002600000102', $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame('04', $invoice->fresh()->tax_invoice_transaction_code);
        $logs = Log::query()->where('loggable_id', $invoice->id)->where('action', 'tax_invoice_input_recorded')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertNull($logs[0]->data_before['tax_invoice_serial_number']);
        $this->assertSame(self::DIGITS, $logs[1]->data_before['tax_invoice_serial_number']);
        $this->assertSame('0100002600000102', $logs[1]->data_after['tax_invoice_serial_number']);
    }

    public function test_the_same_number_on_another_purchase_invoice_is_refused_but_the_own_number_can_be_resaved(): void {
        $first  = $this->taxPurchaseInvoice();
        $second = $this->taxPurchaseInvoice();
        $this->record($first)->assertRedirect();

        $this->record($second)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
        $this->assertNull($second->fresh()->tax_invoice_serial_number);

        $this->record($first, ['tax_invoice_date' => '2026-11-21'])->assertRedirect();
    }

    public function test_a_number_in_a_soft_deleted_purchase_invoice_is_still_taken(): void {
        $old = $this->taxPurchaseInvoice();
        DB::table('purchase_invoices')->where('id', $old->id)->update(['tax_invoice_serial_number' => self::SERIAL, 'deleted_at' => now()]);

        $this->record($this->taxPurchaseInvoice())->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidInput(): array {
        return [
            'nomor kosong'          => [['tax_invoice_serial_number' => ''], 'tax_invoice_serial_number'],
            'nomor berhuruf'        => [['tax_invoice_serial_number' => '010-ABC'], 'tax_invoice_serial_number'],
            'nomor terlalu panjang' => [['tax_invoice_serial_number' => str_repeat('1', 33)], 'tax_invoice_serial_number'],
            'kode tidak dikenal'    => [['tax_invoice_transaction_code' => '99'], 'tax_invoice_transaction_code'],
            'tanggal salah format'  => [['tax_invoice_date' => '20/11/2026'], 'tax_invoice_date'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('invalidInput')]
    public function test_invalid_input_is_refused_on_its_own_field(array $override, string $field): void {
        $invoice = $this->taxPurchaseInvoice();

        $this->record($invoice, $override)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
    }

    /**
     * @return array<string, array{0: list<FormStatus>}>
     */
    public static function ineligibleStatuses(): array {
        return [
            'draft'      => [[FormStatus::DRAFT]],
            'diajukan'   => [[FormStatus::SUBMITTED]],
            'ditolak'    => [[FormStatus::REJECTED]],
            'dibatalkan' => [[FormStatus::CANCELED]],
        ];
    }

    /**
     * @param  list<FormStatus>  $status
     */
    #[DataProvider('ineligibleStatuses')]
    public function test_only_approved_and_not_canceled_invoices_can_be_recorded(array $status): void {
        $invoice = $this->taxPurchaseInvoice(['status' => $status]);

        $this->record($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_a_purchase_return_is_refused(): void {
        $original = $this->taxPurchaseInvoice();
        $return   = $this->taxPurchaseInvoice(['return_against_id' => $original->id]);

        $this->record($return)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');
    }

    public function test_it_needs_the_record_tax_invoice_permission_and_respects_creator_only(): void {
        $invoice = $this->taxPurchaseInvoice(['created_by_id' => User::factory()->create()->id]);

        $this->record($invoice, [], ['read', 'write', 'cancel'])->assertForbidden();
        $this->taxHttp(PurchaseInvoice::class, ['record_tax_invoice'], onlyCreator: true)
            ->postJson(route('purchaseInvoices.taxInvoice.record', $invoice), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SERIAL, 'tax_invoice_date' => '2026-11-20'])
            ->assertForbidden();

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_an_invoice_of_another_branch_is_answered_404(): void {
        [$limited, $own, $other] = $this->limitedTaxUser();
        $foreign                 = $this->taxPurchaseInvoice(['branch_id' => $other->id]);

        $this->taxHttp(PurchaseInvoice::class, ['record_tax_invoice'], user: $limited, currentBranch: $own->id)
            ->postJson(route('purchaseInvoices.taxInvoice.record', $foreign), ['tax_invoice_transaction_code' => '01', 'tax_invoice_serial_number' => self::SERIAL, 'tax_invoice_date' => '2026-11-20'])
            ->assertNotFound();

        $this->assertNull($foreign->fresh()->tax_invoice_serial_number);
    }

    public function test_the_service_refuses_an_invoice_of_a_branch_the_actor_cannot_reach(): void {
        [$limited, , $other] = $this->limitedTaxUser();
        $foreign             = $this->taxPurchaseInvoice(['branch_id' => $other->id]);
        $this->actingAs($limited);
        session(['currentBranch' => null]);

        // Sejak SEC-10 baca-ulang terkunci faktur memakai scope cabang (gagal-tertutup): faktur yang tak terjangkau ditolak
        // sebagai tidak ditemukan, tanpa efek apa pun.
        $this->expectException(ModelNotFoundException::class);
        try {
            app(PurchaseInvoiceTaxInvoiceService::class)->record($foreign, '01', self::SERIAL, '2026-11-20');
        } finally {
            $this->assertNull($foreign->fresh()->tax_invoice_serial_number);
        }
    }

    public function test_canceling_the_purchase_invoice_empties_the_tax_invoice_and_audits_the_old_values(): void {
        $invoice = $this->taxPurchaseInvoice();
        $this->record($invoice)->assertRedirect();

        app(PurchaseInvoiceService::class)->cancel($invoice->fresh());

        $this->assertContains(FormStatus::CANCELED, (array) $invoice->fresh()->status);
        $this->assertTaxColumnsEmpty('purchase_invoices', $invoice->id);
        $log = Log::query()->where('loggable_id', $invoice->id)->where('action', 'tax_invoice_input_cleared')->sole();
        $this->assertSame(self::DIGITS, $log->data_before['tax_invoice_serial_number']);
        $this->assertNull($log->data_after['tax_invoice_serial_number']);
    }

    public function test_canceling_an_invoice_without_a_tax_invoice_writes_no_clearing_audit(): void {
        $invoice = $this->taxPurchaseInvoice();

        app(PurchaseInvoiceService::class)->cancel($invoice);

        $this->assertSame(0, Log::query()->where('loggable_id', $invoice->id)->where('action', 'tax_invoice_input_cleared')->count());
    }

    public function test_the_serial_is_stored_as_digits_only_and_duplicates_ignore_separators(): void {
        $first = $this->taxPurchaseInvoice();
        $this->record($first, ['tax_invoice_serial_number' => '010-000.26.00000601'])->assertRedirect();
        $this->assertSame('0100002600000601', $first->fresh()->tax_invoice_serial_number);

        $this->record($this->taxPurchaseInvoice(), ['tax_invoice_serial_number' => '010.000-26.00000601'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');

        // Mengulang pencatatan pada faktur yang sama dengan penulisan lain bukan duplikat dirinya sendiri.
        $this->record($first, ['tax_invoice_serial_number' => '0100002600000601'])->assertRedirect();
    }

    public function test_a_legacy_purchase_number_with_separators_still_blocks_the_digits_only_form(): void {
        $old = $this->taxPurchaseInvoice();
        DB::table('purchase_invoices')->where('id', $old->id)->update(['tax_invoice_serial_number' => '010.000-26.00000602']);

        $this->record($this->taxPurchaseInvoice(), ['tax_invoice_serial_number' => '0100002600000602'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
    }
}
