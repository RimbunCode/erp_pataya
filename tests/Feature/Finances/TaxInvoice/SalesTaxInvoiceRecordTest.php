<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Enums\FormStatus;
use App\Models\Core\Log;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceTaxInvoice;
use App\Models\User\User;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Spek finance-tax-invoice-issue, Requirement 1, 2, 3 (Task 1.6): aksi "Catat Faktur Pajak" Sales Invoice lewat HTTP
 * sungguhan. Hari uji 11 Desember 2026; faktur bertanggal 1 Desember 2026 (DPP 10.000, PPN 1.100).
 */
class SalesTaxInvoiceRecordTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    private const SERIAL = '010.000-26.00000001';
    private const DIGITS = '0100002600000001';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array {
        return [
            'tax_invoice_transaction_code' => '01',
            'tax_invoice_serial_number'    => self::SERIAL,
            'tax_invoice_date'             => '2026-12-05',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(SalesInvoice $invoice, array $payload = [], array $permissions = ['issue_tax_invoice']): TestResponse {
        return $this->taxHttp(SalesInvoice::class, $permissions)->postJson(route('salesInvoices.taxInvoice.record', $invoice), $this->payload($payload));
    }

    public function test_recording_stores_the_active_history_row_and_copies_it_to_the_invoice_columns(): void {
        $invoice = $this->taxSalesInvoice();

        $this->record($invoice)->assertRedirect();

        $entry = SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $invoice->id)->sole();
        $this->assertSame(self::DIGITS, $entry->serial_number);
        $this->assertSame('01', $entry->transaction_code);
        $this->assertSame('2026-12-05', $entry->tax_invoice_date->toDateString());
        $this->assertSame('normal', $entry->kind);
        $this->assertSame('active', $entry->status);
        $this->assertNull($entry->replaces_id);
        $this->assertEqualsWithDelta(10000, $entry->dpp_amount, 0.001);
        $this->assertEqualsWithDelta(1100, $entry->ppn_amount, 0.001);
        $this->assertSame($this->user->id, $entry->recorded_by_id);
        $this->assertNotNull($entry->recorded_at);

        $columns = $this->taxColumns('sales_invoices', $invoice->id);
        $this->assertSame('01', $columns['tax_invoice_transaction_code']);
        $this->assertSame(self::DIGITS, $columns['tax_invoice_serial_number']);
        $this->assertSame(TaxInvoiceRules::storedDate('2026-12-05'), $columns['tax_invoice_date']);
        $this->assertEqualsWithDelta(10000, $columns['tax_invoice_dpp_amount'], 0.001);
        $this->assertEqualsWithDelta(1100, $columns['tax_invoice_ppn_amount'], 0.001);
        $this->assertEqualsWithDelta(0, $columns['tax_invoice_ppnbm_amount'], 0.001, 'PPnBM tetap 0.');
    }

    public function test_the_serial_is_trimmed_before_it_is_stored(): void {
        $invoice = $this->taxSalesInvoice();

        $this->record($invoice, ['tax_invoice_serial_number' => '  ' . self::SERIAL . ' '])->assertRedirect();

        $this->assertSame(self::DIGITS, $invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_recording_changes_nothing_but_the_tax_invoice_columns_and_the_history_and_never_touches_the_ledger(): void {
        $invoice = $this->taxSalesInvoice();
        $this->postTaxInvoiceJournal($invoice);
        $before      = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
        $ledgerPrior = $this->ledgerFingerprint();
        $this->assertNotSame('[]', DB::table('general_ledgers')->get()->toJson(), 'Fixture harus punya baris buku besar.');

        $this->record($invoice)->assertRedirect();

        $after   = (array) DB::table('sales_invoices')->where('id', $invoice->id)->first();
        $changed = array_values(array_diff(array_keys(array_diff_assoc($after, $before)), ['updated_at']));
        sort($changed);
        $this->assertSame([
            'tax_invoice_date', 'tax_invoice_dpp_amount', 'tax_invoice_ppn_amount', 'tax_invoice_serial_number', 'tax_invoice_transaction_code',
        ], $changed);
        foreach (['submitted_at', 'status', 'code', 'amount', 'date', 'branch_id'] as $column) {
            $this->assertSame($before[$column], $after[$column], "Kolom {$column} tidak boleh berubah.");
        }
        $this->assertSame('2026-12-01 09:00:00', $after['submitted_at']);
        $this->assertSame($ledgerPrior, $this->ledgerFingerprint(), 'Jurnal, buku besar, dan saldo akun tidak berubah.');
    }

    public function test_the_serial_allocator_is_never_used_and_an_empty_range_does_not_block(): void {
        $this->mock(TaxInvoiceSerialAllocator::class, fn ($mock) => $mock->shouldNotReceive('nextSerial'));
        FinanceSetting::updateOrCreate(['singleton' => true], ['tax_invoice_serial_range_start' => 0, 'tax_invoice_serial_range_end' => 0, 'tax_invoice_serial_last_used' => 7]);
        $invoice = $this->taxSalesInvoice();

        $this->record($invoice)->assertRedirect();

        $this->assertSame(self::DIGITS, $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(7, (int) FinanceSetting::query()->value('tax_invoice_serial_last_used'), 'Penghitung alokator tidak naik.');
    }

    public function test_the_action_is_audited_with_before_and_after_values(): void {
        $invoice = $this->taxSalesInvoice();

        $this->record($invoice)->assertRedirect();

        $log = Log::query()->where('loggable_id', $invoice->id)->where('action', 'tax_invoice_recorded')->sole();
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertNull($log->data_before['tax_invoice_serial_number'] ?? null);
        $this->assertSame(self::DIGITS, $log->data_after['tax_invoice_serial_number']);
        $this->assertSame('01', $log->data_after['tax_invoice_transaction_code']);
    }

    // ---- Izin dan cabang --------------------------------------------------------------------------------------------

    public function test_it_needs_the_issue_tax_invoice_permission(): void {
        $invoice = $this->taxSalesInvoice();

        $this->record($invoice, [], ['read', 'write', 'submit', 'cancel'])->assertForbidden();

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_the_creator_only_permission_applies_to_documents_made_by_others(): void {
        $mine   = $this->taxSalesInvoice(['created_by_id' => $this->user->id]);
        $others = $this->taxSalesInvoice(['created_by_id' => User::factory()->create()->id]);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route('salesInvoices.taxInvoice.record', $others), $this->payload())->assertForbidden();
        $this->assertNull($others->fresh()->tax_invoice_serial_number);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], onlyCreator: true)
            ->postJson(route('salesInvoices.taxInvoice.record', $mine), $this->payload())->assertRedirect();
        $this->assertSame(self::DIGITS, $mine->fresh()->tax_invoice_serial_number);
    }

    public function test_an_invoice_of_another_branch_is_answered_404_and_nothing_is_written(): void {
        [$limited, $own, $other] = $this->limitedTaxUser();
        $foreign                 = $this->taxSalesInvoice(['branch_id' => $other->id]);
        $mine                    = $this->taxSalesInvoice(['branch_id' => $own->id]);

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], user: $limited, currentBranch: $own->id)
            ->postJson(route('salesInvoices.taxInvoice.record', $foreign), $this->payload())->assertNotFound();
        $this->assertNull($foreign->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());

        $this->taxHttp(SalesInvoice::class, ['issue_tax_invoice'], user: $limited, currentBranch: $own->id)
            ->postJson(route('salesInvoices.taxInvoice.record', $mine), $this->payload())->assertRedirect();
        $this->assertSame(self::DIGITS, $mine->fresh()->tax_invoice_serial_number);
    }

    public function test_the_service_refuses_an_invoice_of_a_branch_the_actor_cannot_reach(): void {
        [$limited, , $other] = $this->limitedTaxUser();
        $foreign             = $this->taxSalesInvoice(['branch_id' => $other->id]);
        $this->actingAs($limited);
        session(['currentBranch' => null]);

        try {
            app(SalesInvoiceTaxInvoiceService::class)->record($foreign, '01', self::SERIAL, '2026-12-05');
            $this->fail('Faktur cabang lain harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('tax_invoice', $e->errors());
            $this->assertStringNotContainsString($other->name, json_encode($e->errors()));
        } catch (ModelNotFoundException) {
            // Sejak SEC-10 baca-ulang terkunci faktur memakai scope cabang (gagal-tertutup): faktur yang tak terjangkau ditolak
            // sebagai tidak ditemukan, sebelum pemeriksaan cabang milik service sendiri. Keduanya penolakan tanpa efek.
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    // ---- Syarat faktur ----------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: list<FormStatus>}>
     */
    public static function ineligibleStatuses(): array {
        return [
            'draft'                    => [[FormStatus::DRAFT]],
            'menunggu persetujuan'     => [[FormStatus::SUBMITTED]],
            'ditolak'                  => [[FormStatus::REJECTED]],
            'dibatalkan'               => [[FormStatus::CANCELED]],
            'dibatalkan sesudah lunas' => [[FormStatus::PAID, FormStatus::CANCELED]],
        ];
    }

    /**
     * @param  list<FormStatus>  $status
     */
    #[DataProvider('ineligibleStatuses')]
    public function test_only_approved_and_not_canceled_invoices_can_be_recorded(array $status): void {
        $invoice = $this->taxSalesInvoice(['status' => $status]);

        $this->record($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    /**
     * @return array<string, array{0: list<FormStatus>}>
     */
    public static function eligibleStatuses(): array {
        return [
            'belum dibayar'    => [[FormStatus::UNPAID]],
            'dibayar sebagian' => [[FormStatus::PARTIALLY_PAID]],
            'lunas'            => [[FormStatus::PAID]],
            'jatuh tempo'      => [[FormStatus::OVERDUE]],
            'sudah diretur'    => [[FormStatus::RETURNED]],
        ];
    }

    /**
     * @param  list<FormStatus>  $status
     */
    #[DataProvider('eligibleStatuses')]
    public function test_any_payment_status_after_approval_can_be_recorded_including_returned(array $status): void {
        $invoice = $this->taxSalesInvoice(['status' => $status]);

        $this->record($invoice)->assertRedirect();

        $this->assertSame(self::DIGITS, $invoice->fresh()->tax_invoice_serial_number);
    }

    public function test_a_return_invoice_is_not_offered_a_tax_invoice(): void {
        $original = $this->taxSalesInvoice();
        $return   = $this->taxSalesInvoice(['return_against_id' => $original->id]);

        $this->record($return)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertNull($return->fresh()->tax_invoice_serial_number);
    }

    public function test_an_invoice_that_already_has_an_active_tax_invoice_is_left_untouched(): void {
        $invoice = $this->taxSalesInvoice();
        $this->record($invoice)->assertRedirect();
        $before = $this->taxColumns('sales_invoices', $invoice->id);

        // Klik ganda dengan isian yang sama, dan isian lain: keduanya "sudah tercatat".
        $this->record($invoice)->assertUnprocessable()->assertJsonPath('errors.tax_invoice.0', 'The tax invoice is already recorded.');
        $this->record($invoice, ['tax_invoice_serial_number' => '010.000-26.00000002'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame($before, $this->taxColumns('sales_invoices', $invoice->id));
        $this->assertSame(1, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_a_legacy_serial_in_the_invoice_column_counts_as_already_recorded(): void {
        $invoice = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['tax_invoice_serial_number' => '040.0000000000001']);

        $this->record($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice');

        $this->assertSame('040.0000000000001', $invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    // ---- Isian ------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidInput(): array {
        return [
            'nomor kosong'             => [['tax_invoice_serial_number' => ''], 'tax_invoice_serial_number'],
            'nomor berhuruf'           => [['tax_invoice_serial_number' => '010.000-26.0000001X'], 'tax_invoice_serial_number'],
            'nomor bersepasi di dalam' => [['tax_invoice_serial_number' => '010 000'], 'tax_invoice_serial_number'],
            'nomor terlalu panjang'    => [['tax_invoice_serial_number' => str_repeat('1', 33)], 'tax_invoice_serial_number'],
            'nomor bukan teks'         => [['tax_invoice_serial_number' => ['1']], 'tax_invoice_serial_number'],
            'kode tidak dikenal'       => [['tax_invoice_transaction_code' => '99'], 'tax_invoice_transaction_code'],
            'kode kosong'              => [['tax_invoice_transaction_code' => ''], 'tax_invoice_transaction_code'],
            'tanggal salah format'     => [['tax_invoice_date' => '05/12/2026'], 'tax_invoice_date'],
            'tanggal sebelum faktur'   => [['tax_invoice_date' => '2026-11-30'], 'tax_invoice_date'],
            'tanggal di masa depan'    => [['tax_invoice_date' => '2026-12-12'], 'tax_invoice_date'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('invalidInput')]
    public function test_invalid_input_is_refused_on_its_own_field(array $override, string $field): void {
        $invoice = $this->taxSalesInvoice();

        $this->record($invoice, $override)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_the_date_may_be_the_invoice_day_or_today_in_the_company_timezone(): void {
        $first  = $this->taxSalesInvoice();
        $second = $this->taxSalesInvoice();

        $this->record($first, ['tax_invoice_date' => self::TAX_INVOICE_DAY])->assertRedirect();
        $this->record($second, ['tax_invoice_date' => self::TAX_TODAY, 'tax_invoice_serial_number' => '010.000-26.00000002'])->assertRedirect();

        $this->assertSame(2, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_the_service_checks_the_date_bounds_again(): void {
        $invoice = $this->taxSalesInvoice();

        foreach (['2026-11-30', '2026-12-12'] as $day) {
            try {
                app(SalesInvoiceTaxInvoiceService::class)->record($invoice, '01', self::SERIAL, $day);
                $this->fail("Tanggal {$day} harus ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('tax_invoice_date', $e->errors());
            }
        }
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_an_invoice_without_vat_is_refused_unless_the_code_is_07_or_08(): void {
        $invoice = $this->taxSalesInvoice([], dpp: 10000, ppn: 0);

        $this->record($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_transaction_code');
        $this->record($invoice, ['tax_invoice_transaction_code' => '04'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_transaction_code');
        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);

        $this->record($invoice, ['tax_invoice_transaction_code' => '07'])->assertRedirect();
        $this->assertSame('07', $invoice->fresh()->tax_invoice_transaction_code);
        $this->assertEqualsWithDelta(0, $invoice->fresh()->tax_invoice_ppn_amount, 0.001);
    }

    public function test_dpp_and_ppn_come_from_the_ppn_components_of_the_breakdown_when_classified(): void {
        $invoice = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['tax_breakdown' => json_encode([
            'minor_unit' => 2,
            'components' => [
                ['category' => 'ppn_standard', 'dpp_amount' => '12000.00', 'tax_amount' => '1320.00'],
                ['category' => 'pph_23', 'dpp_amount' => '12000.00', 'tax_amount' => '240.00'],
            ],
        ])]);

        $this->record($invoice)->assertRedirect();

        $this->assertEqualsWithDelta(12000, $invoice->fresh()->tax_invoice_dpp_amount, 0.001);
        $this->assertEqualsWithDelta(1320, $invoice->fresh()->tax_invoice_ppn_amount, 0.001);
    }

    // ---- Keunikan nomor ---------------------------------------------------------------------------------------------

    public function test_a_number_already_recorded_on_another_invoice_is_refused_without_naming_that_invoice(): void {
        $first = $this->taxSalesInvoice(['code' => 'SI-RAHASIA-1']);
        $this->record($first)->assertRedirect();
        $second = $this->taxSalesInvoice();

        $response = $this->record($second)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');

        $this->assertStringNotContainsString('SI-RAHASIA-1', $response->getContent());
        $this->assertNull($second->fresh()->tax_invoice_serial_number);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function consumedStatuses(): array {
        return ['dibatalkan' => ['canceled'], 'diganti' => ['replaced']];
    }

    #[DataProvider('consumedStatuses')]
    public function test_a_canceled_or_replaced_number_can_never_be_used_again(string $status): void {
        $first = $this->taxSalesInvoice();
        $this->record($first)->assertRedirect();
        DB::table('sales_invoice_tax_invoices')->where('sales_invoice_id', $first->id)->update(['status' => $status]);
        DB::table('sales_invoices')->where('id', $first->id)->update(['tax_invoice_serial_number' => null]);

        $this->record($this->taxSalesInvoice())->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
        $this->record($first)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');

        $this->assertSame(1, SalesInvoiceTaxInvoice::query()->count());
    }

    public function test_a_number_in_the_column_of_a_soft_deleted_invoice_is_still_taken(): void {
        $old = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $old->id)->update(['tax_invoice_serial_number' => self::SERIAL, 'deleted_at' => now()]);

        $this->record($this->taxSalesInvoice())->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
    }

    public function test_a_unique_index_violation_from_a_concurrent_request_becomes_the_same_422(): void {
        $invoice = $this->taxSalesInvoice();
        $rival   = $this->taxSalesInvoice();
        // Pesaing menyisipkan nomor yang sama tepat sebelum baris kita ditulis (lolos dari pemeriksaan awal).
        Event::listen('eloquent.creating: ' . SalesInvoiceTaxInvoice::class, function () use ($rival): void {
            DB::table('sales_invoice_tax_invoices')->insert([
                'id'               => (string) Str::ulid(), 'sales_invoice_id' => $rival->id, 'serial_number' => self::DIGITS,
                'transaction_code' => '01', 'tax_invoice_date' => '2026-12-05', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->record($invoice)->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');

        $this->assertNull($invoice->fresh()->tax_invoice_serial_number);
        $this->assertSame(0, SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $invoice->id)->count());
    }

    // ---- Lain-lain --------------------------------------------------------------------------------------------------

    public function test_the_history_model_follows_the_sales_invoice_select_permission_for_generic_lookups(): void {
        $this->assertTrue(SalesInvoiceTaxInvoice::lookupRequiresSelectPermission());
        $this->assertSame(SalesInvoice::class, SalesInvoiceTaxInvoice::lookupPermissionModel());
    }

    public function test_the_new_permission_is_declared_on_the_document_models(): void {
        $extra = new \ReflectionMethod(SalesInvoice::class, 'extraPermissions');

        $this->assertContains('issue_tax_invoice', $extra->invoke(null));
        $this->assertContains('record_tax_invoice', (new \ReflectionMethod(PurchaseInvoice::class, 'extraPermissions'))->invoke(null));
    }

    public function test_the_serial_is_stored_as_digits_only_whatever_separators_were_typed(): void {
        foreach (['0100002600000301', '010.000-26.00000302', '010-000.26-00000303'] as $typed) {
            $invoice = $this->taxSalesInvoice();
            $this->record($invoice, ['tax_invoice_serial_number' => $typed])->assertRedirect();

            $this->assertSame(preg_replace('/\D/', '', $typed), $invoice->fresh()->tax_invoice_serial_number);
        }
    }

    public function test_a_number_typed_with_other_separators_is_the_same_number_for_the_duplicate_check(): void {
        $first = $this->taxSalesInvoice();
        $this->record($first, ['tax_invoice_serial_number' => '010.000-26.00000401'])->assertRedirect();

        $this->record($this->taxSalesInvoice(), ['tax_invoice_serial_number' => '0100002600000401'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
        $this->record($this->taxSalesInvoice(), ['tax_invoice_serial_number' => '010-000-26-00000401'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
    }

    public function test_a_legacy_number_stored_with_separators_still_blocks_the_digits_only_form(): void {
        $old = $this->taxSalesInvoice();
        DB::table('sales_invoices')->where('id', $old->id)->update(['tax_invoice_serial_number' => '010.000-26.00000501']);

        $this->record($this->taxSalesInvoice(), ['tax_invoice_serial_number' => '0100002600000501'])->assertUnprocessable()->assertJsonValidationErrors('tax_invoice_serial_number');
    }
}
