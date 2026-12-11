<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Helpdesk\Ticket;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\User\Role;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use App\Services\Finances\TaxInvoice\PurchaseInvoiceTaxInvoiceService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 15 (Requirement 8.2, U-5-44, U-FP-15): rekonsiliasi Faktur Pajak Masukan (faktur pembelian) dengan
 * PPN Masukan di jurnal pada Rekap Pajak. Himpunan sebab, dasar tanggal, cabang, dan izin sama dengan blok Faktur Pajak
 * keluaran, yang perhitungannya tidak berubah (diuji di `TaxSummaryReportTest`). Hari uji 1 Desember 2026, zona UTC.
 */
class TaxSummaryInputFakturTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [GeneralLedger::class, SalesInvoice::class, PurchaseInvoice::class];

    private Account $taxOutput;
    private Account $taxInput;
    private Account $expense;
    private Tax $ppn;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();

        $this->taxOutput = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit');
        $this->taxInput  = $this->makeAccount('1300', 'PPN Masukan', 'asset', 'debit');
        $this->expense   = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->ppn       = $this->tax('PPN 12', 12, Tax::CATEGORY_PPN_STANDARD);
    }

    public function test_an_input_tax_invoice_that_matches_the_input_vat_in_the_journal_has_no_difference(): void {
        $this->purchaseInvoice('2026-12-02', 1_200_000, faktur: 'FM-OK');

        $props = $this->summary();
        $input = $props['fakturInput'];

        $this->assertSame('132000.0000', $input['faktur']);
        $this->assertSame('132000.0000', $input['ledger']);
        $this->assertSame('0.0000', $input['difference']);
        $this->assertSame([], $input['components']);
        $this->assertSame(1, $input['documents']);
        $this->assertSame('132000.0000', $props['kpi'][1]['value'], 'Sama dengan PPN Masukan pada ringkasan.');
        $this->assertSame('ok', $this->check($props, 'tax_faktur_input')['status']);
        $this->assertSame('0.0000', $props['faktur']['faktur'], 'Blok penjualan tidak membaca faktur pembelian.');
        $this->assertSame('0.0000', $props['faktur']['ledger']);
    }

    public function test_every_cause_of_the_difference_is_named_and_the_causes_add_up_to_the_difference(): void {
        // Sama.
        $this->purchaseInvoice('2026-12-02', 1_200_000, faktur: 'FM-OK');
        // Belum dicatat: PPN sudah dijurnal, tanpa Faktur Pajak Masukan.
        $this->purchaseInvoice('2026-12-03', 2_400_000);
        // Tidak dipisah: Faktur Pajak Masukan ada, jurnal tanpa baris PPN Masukan (mis. PPN tidak dapat dikreditkan).
        $embedded = $this->purchaseDocument('2026-12-04', [[$this->ppn, 1_100_000, 132_000]], $this->fakturColumns('FM-EMB', 132_000));
        $this->postLines($embedded, '2026-12-04', [[$this->expense, 'D', 1_232_000], [$this->payable, 'C', 1_232_000, null, true]]);
        // Beda masa: faktur bertanggal Desember, jurnal Januari.
        $late = $this->purchaseDocument('2026-12-05', [[$this->ppn, 2_200_000, 264_000]], $this->fakturColumns('FM-LATE', 264_000));
        $this->postPurchase($late, '2027-01-05', 2_400_000, 264_000);
        // Jumlah berbeda pada faktur yang sama.
        $this->purchaseInvoice('2026-12-06', 1_200_000, faktur: 'FM-DIFF', fakturAmount: 130_000);
        // Faktur bertanggal November, dijurnal Desember.
        $this->purchaseInvoice('2026-12-07', 600_000, faktur: 'FM-NOV', invoiceDate: '2026-11-28');
        // Disetujui tetapi belum diposting.
        $this->purchaseDocument('2026-12-08', [[$this->ppn, 100, 12]], $this->fakturColumns('FM-NOPOST', 500));

        $props = $this->summary();
        $input = $props['fakturInput'];

        $this->assertSame('594000.0000', $input['ledger']);
        $this->assertSame($props['kpi'][1]['value'], $input['ledger']);
        $this->assertSame('658500.0000', $input['faktur']);
        $this->assertSame(
            ['not_issued' => '-264000.0000', 'not_posted' => '500.0000', 'not_split' => '132000.0000', 'timing' => '198000.0000', 'amount' => '-2000.0000'],
            array_column($input['components'], 'amount', 'key'),
        );
        $this->assertSame($input['difference'], (string) array_reduce($input['components'], fn ($sum, $part) => BigDecimal::of($sum)->plus($part['amount']), BigDecimal::zero())->toScale(4), 'Jumlah sebab = selisih.');
        $this->assertSame('failed', $this->check($props, 'tax_faktur_input')['status'], 'Hanya jumlah berbeda menggagalkan pemeriksaan.');
        $this->assertStringContainsString('1 faktur pembelian', $this->check($props, 'tax_faktur_input')['detail'] ?? '');
        $this->assertSame('ok', $this->check($props, 'tax_faktur')['status'], 'Pemeriksaan sisi keluaran tidak terpengaruh.');
    }

    public function test_the_causes_without_a_failed_check_leave_the_check_passing(): void {
        $this->purchaseInvoice('2026-12-03', 2_400_000);

        $props = $this->summary();

        $this->assertSame(['not_issued' => '-264000.0000'], array_column($props['fakturInput']['components'], 'amount', 'key'));
        $this->assertSame('ok', $this->check($props, 'tax_faktur_input')['status']);
    }

    public function test_the_labels_of_the_input_block_are_its_own_and_the_output_labels_stay_unchanged(): void {
        $this->purchaseInvoice('2026-12-03', 2_400_000);
        $this->salesInvoice('2026-12-03', 1_200_000);

        $props = $this->summary();

        $this->assertSame('Faktur Pajak Masukan belum dicatat untuk faktur pembelian yang pajaknya sudah dijurnal', $props['fakturInput']['components'][0]['label']);
        $this->assertSame('Faktur Pajak belum diterbitkan untuk faktur yang pajaknya sudah dijurnal', $props['faktur']['components'][0]['label']);
        foreach (['id', 'en'] as $locale) {
            foreach (['title', 'faktur', 'ledger', 'difference', 'not_issued_hint', 'cause.not_issued', 'cause.not_split', 'cause.timing', 'cause.amount', 'cause.return', 'cause.reversal', 'cause.not_posted', 'cause.other'] as $key) {
                $this->assertNotSame("report.finance.tax_summary.faktur_input.{$key}", trans("report.finance.tax_summary.faktur_input.{$key}", [], $locale), "{$locale}: {$key}");
            }
            foreach (['name', 'no_permission', 'failed'] as $key) {
                $this->assertNotSame("report.finance.check.tax_faktur_input.{$key}", trans("report.finance.check.tax_faktur_input.{$key}", [], $locale), "{$locale}: {$key}");
            }
        }
        $this->assertSame('Faktur Pajak belum diterbitkan untuk faktur yang pajaknya sudah dijurnal', trans('report.finance.tax_summary.faktur.cause.not_issued', [], 'id'));
    }

    public function test_a_purchase_return_is_its_own_cause_with_a_negative_sign(): void {
        $original = $this->purchaseInvoice('2026-12-01', 1_200_000, faktur: 'FM-1');
        $return   = $this->purchaseDocument('2026-12-03', [[$this->ppn, 550_000, 66_000]], ['return_against_id' => $original->id]);
        $this->postPurchase($return, '2026-12-03', 600_000, 66_000, return: true);

        $input = $this->summary()['fakturInput'];

        $this->assertSame('66000.0000', $input['ledger']);
        $this->assertSame('132000.0000', $input['faktur']);
        $this->assertSame('66000.0000', $input['difference']);
        $this->assertSame(['return' => '66000.0000'], array_column($input['components'], 'amount', 'key'));
    }

    public function test_a_reversed_purchase_journal_is_named_a_reversal(): void {
        $november = $this->purchaseInvoice('2026-11-10', 1_200_000);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $november->id)->firstOrFail(), CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $same = $this->purchaseInvoice('2026-12-03', 2_400_000, faktur: 'FM-SAME');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $same->id)->firstOrFail(), CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));

        $input = $this->summary()['fakturInput'];

        $this->assertSame('-132000.0000', $input['ledger']);
        $this->assertSame(['reversal' => '396000.0000'], array_column($input['components'], 'amount', 'key'));
    }

    public function test_a_canceled_invoice_does_not_count_as_an_issued_input_tax_invoice(): void {
        $invoice = $this->purchaseInvoice('2026-12-02', 1_200_000, faktur: 'FM-CAN');
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['status' => json_encode(['canceled'])]);

        $input = $this->summary()['fakturInput'];

        $this->assertSame('0.0000', $input['faktur']);
        $this->assertSame(0, $input['documents']);
    }

    public function test_a_recorded_input_tax_invoice_through_the_action_counts_and_a_later_edit_follows(): void {
        $invoice = $this->purchaseInvoice('2026-12-01', 1_200_000);
        $this->actingAs($this->user);
        $service = app(PurchaseInvoiceTaxInvoiceService::class);
        $service->record($invoice, '01', '010.000-26.00000001', '2026-12-01');

        $input = $this->summary()['fakturInput'];

        $this->assertSame('132000.0000', $input['faktur']);
        $this->assertSame([], $input['components']);
        $this->assertSame(1, $input['documents']);
    }

    public function test_a_foreign_currency_invoice_is_converted_with_the_stored_rate(): void {
        $invoice = $this->purchaseDocument('2026-12-02', [[$this->ppn, 1_000, 120]], ['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15123.45, ...$this->fakturColumns('FM-USD', 120)]);
        $this->postPurchase($invoice, '2026-12-02', 1_512_345, 1_814_814);

        $input = $this->summary()['fakturInput'];

        $this->assertSame('1814814.0000', $input['faktur'], '120 USD x 15.123,45.');
        $this->assertSame('1814814.0000', $input['ledger']);
        $this->assertSame([], $input['components']);
    }

    public function test_the_tax_month_follows_the_invoice_date_not_the_tax_invoice_date_or_the_journal_date(): void {
        // Faktur bertanggal 28 November dengan Faktur Pajak Masukan bertanggal Desember, dijurnal 1 Desember.
        $this->purchaseInvoice('2026-12-01', 1_200_000, faktur: 'FM-1', invoiceDate: '2026-11-28', extra: ['tax_invoice_date' => '2026-12-01 00:00:00']);

        $november = $this->summary(['month' => '2026-11'])['fakturInput'];
        $december = $this->summary(['month' => '2026-12'])['fakturInput'];

        $this->assertSame('132000.0000', $november['faktur'], 'Masa pajak Faktur Pajak Masukan mengikuti tanggal faktur.');
        $this->assertSame(['timing' => '132000.0000'], array_column($november['components'], 'amount', 'key'));
        $this->assertSame('0.0000', $december['faktur']);
        $this->assertSame(['timing' => '-132000.0000'], array_column($december['components'], 'amount', 'key'), 'PPN dijurnal pada Desember, faktur bertanggal November.');
    }

    public function test_the_invoice_date_boundaries_follow_the_company_timezone(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        foreach ([['2026-11-30 16:59:59', 100_000], ['2026-11-30 17:00:00', 200_000], ['2026-12-31 16:59:59', 400_000], ['2026-12-31 17:00:00', 800_000]] as $i => [$date, $ppn]) {
            $this->purchaseDocument($date, [[$this->ppn, 1, $ppn]], $this->fakturColumns("FM-TZ{$i}", $ppn));
        }

        $this->assertSame('100000.0000', $this->summary(['month' => '2026-11'])['fakturInput']['faktur'], '30 November 23:59:59 Jakarta.');
        $this->assertSame('600000.0000', $this->summary(['month' => '2026-12'])['fakturInput']['faktur']);
    }

    public function test_the_block_follows_the_invoice_branch_and_a_restricted_user_never_sees_another_branch(): void {
        $this->purchaseInvoice('2026-12-01', 1_200_000, faktur: 'FM-N', branch: $this->north);
        $this->purchaseInvoice('2026-12-01', 2_400_000, faktur: 'FM-S', branch: $this->south);

        $north = $this->summary(['branch_id' => ''], self::GRANTS, $this->north, [$this->north])['fakturInput'];
        $south = $this->summary(['branch_id' => $this->south->id])['fakturInput'];
        $all   = $this->summary()['fakturInput'];

        $this->assertSame(['132000.0000', '132000.0000'], [$north['faktur'], $north['ledger']]);
        $this->assertSame(['264000.0000', '264000.0000'], [$south['faktur'], $south['ledger']]);
        $this->assertSame(['396000.0000', '396000.0000'], [$all['faktur'], $all['ledger']]);
    }

    public function test_the_block_follows_the_invoice_branch_when_the_journal_branch_differs(): void {
        $invoice = $this->purchaseInvoice('2026-12-01', 1_200_000, faktur: 'FM-N', branch: $this->north);
        // Jurnal lama tanpa cabang: faktur tetap masuk laporan cabangnya, PPN-nya baru tampil di laporan semua cabang.
        DB::table('journals')->where('source_id', $invoice->id)->update(['branch_id' => null]);
        DB::table('general_ledgers')->whereIn('journal_id', DB::table('journals')->where('source_id', $invoice->id)->pluck('id'))->update(['branch_id' => null]);

        $north = $this->summary(['branch_id' => $this->north->id])['fakturInput'];

        $this->assertSame('132000.0000', $north['faktur']);
        $this->assertSame(1, $north['documents']);
    }

    public function test_the_block_and_the_check_need_the_purchase_invoice_permission(): void {
        $this->purchaseInvoice('2026-12-01', 1_200_000, faktur: 'FM-1');

        foreach ([[GeneralLedger::class], [GeneralLedger::class, SalesInvoice::class], [GeneralLedger::class, PurchaseInvoice::class => [true]]] as $grants) {
            $props = $this->summary([], $grants);

            $this->assertNull($props['fakturInput']);
            $this->assertNotContains('tax_faktur_input', array_column($props['checks'], 'key'));
            $this->assertStringNotContainsString('FM-1', json_encode($props));
            $this->assertSame('132000.0000', $props['kpi'][1]['value'], 'Angka jurnal tetap tampil.');
        }

        $props = $this->summary([], [GeneralLedger::class, PurchaseInvoice::class]);
        $this->assertNotNull($props['fakturInput']);
        $this->assertNull($props['faktur'], 'Izin faktur penjualan tidak ikut terbuka.');
    }

    public function test_the_csv_and_pdf_exports_carry_the_input_block_only_with_the_permission(): void {
        $this->purchaseInvoice('2026-12-01', 1_200_000, faktur: 'FM-OK');
        $this->purchaseInvoice('2026-12-02', 2_400_000);

        $csv = $this->actingWithAccess(self::GRANTS)->downloadCsv('tax_summary', ['month' => '2026-12', 'branch_id' => '']);

        $this->assertStringContainsString('Rekonsiliasi Faktur Pajak Masukan', $csv);
        $this->assertStringContainsString('PPN Masukan di jurnal masa ini', $csv);
        $this->assertStringContainsString('Faktur Pajak Masukan belum dicatat', $csv);
        $this->assertStringContainsString('-264000.00', $csv);
        $this->actingWithAccess(self::GRANTS)->get(route('reports.export', ['report' => 'tax_summary', 'format' => 'pdf', 'month' => '2026-12']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $without = $this->actingWithAccess([GeneralLedger::class, SalesInvoice::class])->downloadCsv('tax_summary', ['month' => '2026-12', 'branch_id' => '']);
        $this->assertStringNotContainsString('Rekonsiliasi Faktur Pajak Masukan', $without);
        $this->assertStringNotContainsString('FM-OK', $without);
    }

    public function test_a_failed_input_check_can_be_reported_only_with_the_purchase_invoice_permission(): void {
        FormatingSeries::firstOrCreate(['model' => Ticket::class], ['name' => 'Ticket', 'format' => '#@[yy]/@[iiii]', 'logs' => ['iy' => []]]);
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        Notification::fake();
        $post = fn (array $grants) => $this->actingWithAccess($grants)->post(route('reports.issues.store'), ['report' => 'tax_summary', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'tax_faktur_input', 'url' => 'http://localhost/reports/tax-summary'], ['Accept' => 'application/json']);

        $post([GeneralLedger::class])->assertForbidden();
        $post([GeneralLedger::class, SalesInvoice::class])->assertForbidden();
        $post([GeneralLedger::class, PurchaseInvoice::class])->assertCreated();
    }

    public function test_the_sales_side_calculation_is_not_changed_by_purchase_documents(): void {
        $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-OK');
        $before = $this->summary()['faktur'];

        $this->purchaseInvoice('2026-12-03', 2_400_000, faktur: 'FM-1');
        $this->purchaseInvoice('2026-12-04', 600_000);
        $after = $this->summary()['faktur'];

        $this->assertSame($before, $after);
        $this->assertSame('132000.0000', $after['faktur']);
        $this->assertSame([], $after['components']);
    }

    // ---------------------------------------------------------------- bahan uji

    /**
     * @param  array<string, mixed>  $extra
     */
    private function purchaseInvoice(string $journalDate, float $net, ?string $faktur = null, ?float $fakturAmount = null, ?string $invoiceDate = null, $branch = null, array $extra = []): PurchaseInvoice {
        $tax     = round($net * 11 / 12 * 0.12, 2);
        $invoice = $this->purchaseDocument($invoiceDate ?? $journalDate, [[$this->ppn, round($net * 11 / 12, 2), $tax]], [
            'branch_id' => ($branch ?? $this->branch)->id,
            ...($faktur === null ? [] : $this->fakturColumns($faktur, $fakturAmount ?? $tax)),
            ...$extra,
        ]);
        $this->postPurchase($invoice, $journalDate, $net, $tax);

        return $invoice->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function fakturColumns(string $serial, float $ppn): array {
        return ['tax_invoice_serial_number' => $serial, 'tax_invoice_ppn_amount' => $ppn, 'tax_invoice_dpp_amount' => 1];
    }

    private function postPurchase(PurchaseInvoice $invoice, string $date, float $net, float $tax, bool $return = false): void {
        $side = $return ? ['C', 'D'] : ['D', 'C'];
        $this->postLines($invoice, $date, [
            [$this->expense, $side[0], $net],
            [$this->taxInput, $side[0], $tax, $this->version($this->ppn)],
            [$this->payable, $side[1], $net + $tax, null, true],
        ]);
    }

    private function salesInvoice(string $journalDate, float $net, ?string $faktur = null): SalesInvoice {
        $tax     = round($net * 11 / 12 * 0.12, 2);
        $invoice = $this->makeUnpaidSalesInvoice(1_000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update([
            'customer_id'   => $this->customerId,
            'date'          => "{$journalDate} 08:00:00",
            'branch_id'     => $this->branch->id,
            'tax_breakdown' => json_encode($this->breakdown([[$this->ppn, round($net * 11 / 12, 2), $tax]])),
            ...($faktur === null ? [] : $this->fakturColumns($faktur, $tax)),
        ]);
        $invoice = $invoice->fresh();
        $this->postLines($invoice, $journalDate, [
            [$this->receivable, 'D', $net + $tax, null, true],
            [$this->sales, 'C', $net],
            [$this->taxOutput, 'C', $tax, $this->version($this->ppn)],
        ]);

        return $invoice->fresh();
    }

    private function purchaseDocument(string $date, array $components, array $extra = []): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice(1_000);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update([
            'supplier_id'   => $this->supplierId,
            'date'          => strlen($date) === 10 ? "{$date} 08:00:00" : $date,
            'branch_id'     => $this->branch->id,
            'tax_breakdown' => json_encode($this->breakdown($components)),
            ...$extra,
        ]);

        return $invoice->fresh();
    }

    /**
     * @param  list<array{0: Tax, 1: float|int, 2: float|int}>  $components
     * @return array<string, mixed>
     */
    private function breakdown(array $components): array {
        return [
            'minor_unit' => 2,
            'components' => array_map(fn (array $component): array => [
                'tax_id'          => $component[0]->getKey(),
                'tax_name'        => $component[0]->name,
                'category'        => $component[0]->category,
                'behavior'        => $component[0]->behavior,
                'rule_version_id' => $this->version($component[0]),
                'base_amount'     => (string) $component[1],
                'dpp_factor'      => '1',
                'dpp_amount'      => (string) $component[1],
                'rate'            => (string) $component[0]->rate,
                'tax_amount'      => (string) $component[2],
                'role_output'     => 'tax_output',
                'role_input'      => 'tax_input',
                'is_creditable'   => true,
                'warnings'        => [],
            ], $components),
            'total_additive'    => '0',
            'total_withholding' => '0',
            'explanation'       => [],
            'warnings'          => [],
        ];
    }

    /**
     * @param  list<array{0: Account, 1: string, 2: float|int, 3?: ?string, 4?: bool}>  $lines
     */
    private function postLines(PurchaseInvoice|SalesInvoice $source, string $date, array $lines): Journal {
        $party = $source instanceof SalesInvoice ? [Customer::class, $this->customerId] : [Supplier::class, $this->supplierId];

        return app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse(\strlen($date) === 10 ? "{$date} 08:00:00" : $date, 'UTC'),
            array_map(fn (array $line): JournalLineDraft => new JournalLineDraft(
                $line[0]->id,
                debit: $line[1] === 'D' ? $line[2] : 0,
                credit: $line[1] === 'C' ? $line[2] : 0,
                partyType: ($line[4] ?? false) ? $party[0] : null,
                partyId: ($line[4] ?? false) ? $party[1] : null,
                taxRuleVersionId: $line[3] ?? null,
            ), $lines),
            source: $source,
            branchId: $source->branch_id,
        ));
    }

    private function tax(string $name, float $rate, string $category, string $behavior = Tax::BEHAVIOR_ADDITIVE): Tax {
        $tax = Tax::query()->create(['name' => $name, 'rate' => $rate, 'category' => $category, 'behavior' => $behavior]);
        app(TaxRuleVersionService::class)->createInitialVersion($tax);

        return $tax->fresh();
    }

    private function version(Tax $tax): string {
        return (string) TaxRuleVersion::query()->where('tax_id', $tax->getKey())->value('id');
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<class-string>|array<int|class-string, mixed>  $grants
     * @return array<string, mixed>
     */
    private function summary(array $query = [], array $grants = self::GRANTS, $current = null, ?array $branches = null): array {
        $query += ['month' => '2026-12', 'branch_id' => ''];

        return $this->actingWithAccess($grants, $current, $branches)->reportProps('reports.taxSummary', $query);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function check(array $props, string $key): array {
        return collect($props['checks'])->firstWhere('key', $key);
    }
}
