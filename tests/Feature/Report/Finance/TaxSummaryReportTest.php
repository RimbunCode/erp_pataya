<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Helpdesk\Ticket;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\Supplier;
use App\Models\Report\LedgerLineRow;
use App\Models\Sales\Customer;
use App\Models\User\Role;
use App\Services\Core\PermissionChecker;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use App\Services\Finances\TaxInvoice\SalesInvoiceTaxInvoiceService;
use App\Services\Report\Finance\TaxSummaryBuilder;
use App\Services\Report\Finance\TaxSummaryFilter;
use App\Services\Report\Finance\TaxSummaryReport;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 8.1-8.2 (Requirement 8, 9, dan 11): Rekap Pajak. Jumlah dari baris jurnal berversi pajak, DPP dan
 * pajak dokumen dari `tax_breakdown`, rekonsiliasi Faktur Pajak, faktur tidak terpisah, retur, pembalikan, valas, batas
 * bulan, izin, dan pembatasan cabang (P-10). Hari uji 1 Desember 2026, zona perusahaan UTC kecuali disebut lain.
 */
class TaxSummaryReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [GeneralLedger::class, SalesInvoice::class, PurchaseInvoice::class];

    private Account $taxOutput;
    private Account $taxInput;
    private Account $withholdingReceivable;
    private Account $expense;
    private Tax $ppn;
    private Tax $pph;
    private Tax $unclassified;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();

        $this->taxOutput             = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit');
        $this->taxInput              = $this->makeAccount('1300', 'PPN Masukan', 'asset', 'debit');
        $this->withholdingReceivable = $this->makeAccount('1310', 'PPh Dibayar Dimuka', 'asset', 'debit');
        $this->expense               = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');

        $this->ppn          = $this->tax('PPN 12', 12, Tax::CATEGORY_PPN_STANDARD);
        $this->pph          = $this->tax('PPh 23', 2, Tax::CATEGORY_PPH_23, Tax::BEHAVIOR_WITHHOLDING);
        $this->unclassified = $this->tax('Pajak lama', 11, Tax::CATEGORY_UNCLASSIFIED);
    }

    // ---------------------------------------------------------------- bagian ledger, DPP, dan pajak dokumen

    public function test_output_and_input_vat_are_summed_per_tax_and_version_from_the_journals(): void {
        $this->salesInvoice('2026-12-01', 1_200_000);
        $this->salesInvoice('2026-12-01', 2_400_000);
        $this->purchaseInvoice('2026-12-01', 600_000);

        $props = $this->summary();

        $this->assertSame(['ppn_output', 'ppn_input', 'ppn_balance'], array_column($props['kpi'], 'key'));
        $this->assertSame(['396000.0000', '66000.0000', '330000.0000'], array_column($props['kpi'], 'value'));
        $this->assertSame(['sales', 'purchase'], array_column($props['sections'], 'side'));
        $sales = $props['sections'][0]['rows'];
        $this->assertCount(1, $sales);
        $this->assertSame(['PPN 12', 1, '12', '396000.0000', '3300000.0000', '396000.0000', '0.0000'], [$sales[0]['tax'], $sales[0]['version'], $sales[0]['rate'], $sales[0]['ledger'], $sales[0]['dpp'], $sales[0]['document'], $sales[0]['difference']]);
        $this->assertSame('66000.0000', $props['sections'][1]['rows'][0]['ledger']);
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status']);
    }

    public function test_ppn_and_withholding_tax_in_the_same_invoice_stay_separate_rows(): void {
        $invoice = $this->salesDocument('2026-12-02', [[$this->ppn, 1_100_000, 132_000], [$this->pph, 1_200_000, 24_000]]);
        $this->postLines($invoice, '2026-12-02', [
            [$this->receivable, 'D', 1_308_000, null, true],
            [$this->withholdingReceivable, 'D', 24_000, $this->version($this->pph)],
            [$this->sales, 'C', 1_200_000],
            [$this->taxOutput, 'C', 132_000, $this->version($this->ppn)],
        ]);

        $props = $this->summary();

        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame(['PPN 12', 'PPh 23'], array_keys($rows->all()), 'PPN lebih dulu dari pajak lain.');
        $this->assertSame('132000.0000', $rows['PPN 12']['ledger']);
        $this->assertSame('24000.0000', $rows['PPh 23']['ledger'], 'Pajak potong atas penjualan bersisi debit.');
        $this->assertSame('1200000.0000', $rows['PPh 23']['dpp']);
        $this->assertSame('132000.0000', $props['kpi'][0]['value'], 'KPI hanya PPN.');
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status']);
    }

    public function test_a_component_that_is_not_split_in_the_journal_is_shown_and_explained(): void {
        $invoice = $this->salesDocument('2026-12-02', [[$this->ppn, 1_100_000, 132_000], [$this->unclassified, 500_000, 55_000]]);
        $this->postLines($invoice, '2026-12-02', [
            [$this->receivable, 'D', 1_787_000, null, true],
            [$this->sales, 'C', 1_655_000],
            [$this->taxOutput, 'C', 132_000, $this->version($this->ppn)],
        ]);

        $rows = collect($this->summary()['sections'][0]['rows'])->keyBy('tax');

        $this->assertSame('0.0000', $rows['Pajak lama']['ledger']);
        $this->assertSame('55000.0000', $rows['Pajak lama']['document']);
        $this->assertSame('-55000.0000', $rows['Pajak lama']['difference']);
        $this->assertSame(['unsplit' => '-55000.0000'], array_column($rows['Pajak lama']['explained'], 'amount', 'key'), 'Selisih terjelaskan seluruhnya, tanpa sisa.');
        $this->assertSame('0.0000', $rows['PPN 12']['difference']);
    }

    public function test_an_invoice_without_a_tax_breakdown_is_explained_not_failed(): void {
        $invoice = $this->salesDocument('2026-12-02', null);
        $this->separatedJournal($invoice, '2026-12-02', 1_200_000, 132_000, $this->ppn);

        $props = $this->summary();

        $row = $props['sections'][0]['rows'][0];
        $this->assertSame('132000.0000', $row['ledger']);
        $this->assertSame('0.0000', $row['document']);
        $this->assertSame(['no_breakdown'], array_column($row['explained'], 'key'));
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status']);
        $this->assertContains('tax_summary_no_breakdown', array_column($props['notices'], 'key'));
    }

    public function test_a_difference_between_the_journal_and_the_document_is_never_hidden(): void {
        $invoice = $this->salesDocument('2026-12-02', [[$this->ppn, 1_100_000, 132_000]]);
        $this->separatedJournal($invoice, '2026-12-02', 1_200_000, 132_500, $this->ppn);

        $props = $this->summary();

        $row = $props['sections'][0]['rows'][0];
        $this->assertSame('500.0000', $row['difference']);
        $this->assertSame(['unexplained'], array_column($row['explained'], 'key'));
        $check = $this->check($props, 'tax_breakdown');
        $this->assertSame('failed', $check['status']);
        $this->assertStringContainsString('500,00', $check['detail']);
    }

    public function test_offsetting_differences_still_fail_the_check_and_report_the_absolute_total(): void {
        foreach ([132_500, 131_500] as $booked) {
            $invoice = $this->salesDocument('2026-12-02', [[$this->ppn, 1_100_000, 132_000]]);
            $this->separatedJournal($invoice, '2026-12-02', 1_200_000, $booked, $this->ppn);
        }

        $props = $this->summary();

        $this->assertSame('0.0000', $props['sections'][0]['rows'][0]['difference'], 'Selisih bersih saling meniadakan.');
        $check = $this->check($props, 'tax_breakdown');
        $this->assertSame('failed', $check['status'], 'Tetapi dua pasangan berbeda lebih dari satu satuan terkecil.');
        $this->assertStringContainsString('2 pasangan', $check['detail']);
        $this->assertStringContainsString('1.000,00', $check['detail'], 'Jumlah selisih mutlak: 500 + 500.');
    }

    public function test_a_clean_period_passes_both_document_checks(): void {
        $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-1');

        $props = $this->summary();

        $this->assertSame(['ok', 'ok', 'ok'], array_column($props['checks'], 'status'));
        $this->assertSame(['132000.0000', '132000.0000'], [$this->check($props, 'tax_breakdown')['expected'], $this->check($props, 'tax_breakdown')['actual']]);
    }

    public function test_journal_lines_without_a_journal_are_not_hidden_from_the_faktur_block(): void {
        $invoice = $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-1');
        // Baris pajak sebelum backfill: tanpa `journal_id`, masih terbaca view lewat dokumen rujukannya. Kolom itu kini NOT NULL
        // di skema asli, jadi keadaan ini hanya dapat muncul pada data lama; sebabnya tetap disediakan agar angka tidak berbeda diam-diam.
        $this->allowLegacyLedgerRows();
        DB::table('general_ledgers')->where('account_id', $this->taxOutput->id)->where('referenceable_id', $invoice->id)->update(['journal_id' => null]);

        $props = $this->summary();

        $this->assertSame('132000.0000', $props['kpi'][0]['value'], 'Ledger tetap memuat baris itu.');
        $faktur = $props['faktur'];
        $this->assertSame('132000.0000', $faktur['ledger']);
        $this->assertSame('0.0000', $faktur['difference']);
        $this->assertSame(['not_split' => '132000.0000', 'other' => '-132000.0000'], array_column($faktur['components'], 'amount', 'key'), 'Sebab tersendiri, jumlahnya tetap sama dengan selisih.');
        $this->assertSame(['unexplained'], array_column($props['sections'][0]['rows'][0]['explained'], 'key'), 'Baris tanpa jurnal tidak ikut pencocokan dokumen, selisihnya tampil.');
    }

    public function test_a_sales_return_subtracts_from_output_vat_and_matches_its_own_breakdown(): void {
        $original = $this->salesInvoice('2026-12-01', 1_200_000);
        $return   = $this->salesDocument('2026-12-03', [[$this->ppn, 550_000, 66_000]], ['return_against_id' => $original->id]);
        $this->separatedJournal($return, '2026-12-03', 600_000, 66_000, $this->ppn, return: true);

        $props = $this->summary();

        $this->assertSame('66000.0000', $props['kpi'][0]['value'], '132.000 dikurangi retur 66.000.');
        $row = $props['sections'][0]['rows'][0];
        $this->assertSame(['66000.0000', '550000.0000', '66000.0000', '0.0000'], [$row['ledger'], $row['dpp'], $row['document'], $row['difference']]);
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status']);
    }

    public function test_a_cancelled_invoice_drops_out_of_every_block(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-1');
        $cancelled = $this->salesInvoice('2026-12-01', 2_400_000, faktur: 'F-2');
        // Pembatalan: jurnal `voided` dan barisnya di-soft-delete, status dokumen `canceled`.
        DB::table('journals')->where('source_id', $cancelled->id)->update(['status' => 'voided']);
        DB::table('general_ledgers')->where('referenceable_id', $cancelled->id)->update(['deleted_at' => now()]);
        DB::table('sales_invoices')->where('id', $cancelled->id)->update(['status' => json_encode(['canceled'])]);

        $props = $this->summary();

        $this->assertSame('132000.0000', $props['kpi'][0]['value']);
        $this->assertSame('132000.0000', $props['sections'][0]['rows'][0]['document']);
        $this->assertSame('132000.0000', $props['faktur']['faktur']);
        $this->assertSame('0.0000', $props['faktur']['difference']);
        $this->assertSame(0, $props['unsplit']['sales']['count']);
    }

    public function test_a_reversal_in_another_month_is_netted_with_its_own_document_side(): void {
        $invoice = $this->salesInvoice('2026-11-10', 1_200_000);
        $journal = Journal::query()->where('source_id', $invoice->id)->firstOrFail();
        app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'), 'salah input');

        $november = $this->summary(['month' => '2026-11']);
        $december = $this->summary(['month' => '2026-12']);

        $this->assertSame('132000.0000', $november['kpi'][0]['value']);
        $this->assertSame('0.0000', $november['sections'][0]['rows'][0]['difference']);
        $this->assertSame('-132000.0000', $december['kpi'][0]['value']);
        $this->assertSame('-132000.0000', $december['sections'][0]['rows'][0]['document'], 'Jurnal pembalik membalik sisi dokumen juga.');
        $this->assertSame('0.0000', $december['sections'][0]['rows'][0]['difference']);
        $this->assertSame('ok', $this->check($december, 'tax_breakdown')['status']);
    }

    public function test_a_foreign_currency_invoice_is_converted_with_its_stored_rate_per_group(): void {
        $this->makeRate('USD', 'IDR', '15123.45', '2026-12-01');
        $invoice = $this->salesDocument('2026-12-02', [[$this->ppn, 91.67, 11.00]], ['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15123.45]);
        // 11.00 USD x 15.123,45 = 166.357,95 dalam mata uang dasar.
        $this->postLines($invoice, '2026-12-02', [
            [$this->receivable, 'D', 1_164_500.65, null, true],
            [$this->sales, 'C', 998_142.70],
            [$this->taxOutput, 'C', 166_357.95, $this->version($this->ppn)],
        ]);

        $props = $this->summary();

        $row = $props['sections'][0]['rows'][0];
        $this->assertSame('166357.9500', $row['ledger']);
        $this->assertSame('166357.9500', $row['document']);
        $this->assertSame('1386366.6600', $row['dpp'], '91,67 USD x 15.123,45 = 1.386.366,6615 dibulatkan ke satuan terkecil.');
        $this->assertSame('0.0000', $row['difference']);
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status']);
    }

    // ---------------------------------------------------------------- toleransi pembulatan valas (U-5-43)

    public function test_a_one_minor_unit_remainder_on_the_last_withholding_tax_of_a_foreign_invoice_is_rounding(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        // USD 6,67 + 152,03 = 158,70 x 15.123,45: jurnal 100.873,41 + 2.299.218,11 (sisa pembulatan pada pajak terakhir), dokumen 2.299.218,10.
        $this->mixedInvoice([[$this->pph, 6.67, 100_873.41], [$pph42, 152.03, 2_299_218.11]], foreign: true);

        $props = $this->summary();

        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('0.0100', $rows['PPh 4(2)']['difference'], 'Selisih tetap ditampilkan.');
        $this->assertSame(['rounding' => '0.0100'], array_column($rows['PPh 4(2)']['explained'], 'amount', 'key'));
        $this->assertSame('0.0000', $rows['PPh 23']['difference']);
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status'], json_encode($props['checks']));
    }

    public function test_a_foreign_remainder_larger_than_the_allowance_still_fails(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        $this->mixedInvoice([[$this->pph, 6.67, 100_873.41], [$pph42, 152.03, 2_299_218.12]], foreign: true);

        $props = $this->summary();

        $check = $this->check($props, 'tax_breakdown');
        $this->assertSame('failed', $check['status'], 'Dua pajak potong: jatah hanya 0,01.');
        $this->assertStringContainsString('1 pasangan', $check['detail']);
        $this->assertStringContainsString('0,02', $check['detail']);
        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame(['unexplained'], array_column($rows['PPh 4(2)']['explained'], 'key'), 'Selisih di luar jatah tidak disebut pembulatan.');
    }

    public function test_one_minor_unit_on_each_of_two_withholding_taxes_exceeds_the_allowance(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        $this->mixedInvoice([[$this->pph, 6.67, 100_873.42], [$pph42, 152.03, 2_299_218.11]], foreign: true);

        $check = $this->check($this->summary(), 'tax_breakdown');

        $this->assertSame('failed', $check['status'], 'Jatah satu jurnal (jumlah pajak potong - 1) x 0,01, bukan per pajak.');
        $this->assertStringContainsString('2 pasangan', $check['detail']);
    }

    public function test_a_rupiah_invoice_gets_no_rounding_allowance(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        $this->mixedInvoice([[$this->pph, 100_873.41, 100_873.41], [$pph42, 2_299_218.10, 2_299_218.11]], foreign: false);

        $props = $this->summary();

        $this->assertSame('failed', $this->check($props, 'tax_breakdown')['status']);
        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame(['unexplained'], array_column($rows['PPh 4(2)']['explained'], 'key'));
    }

    public function test_a_foreign_difference_on_vat_is_never_rounding_even_beside_a_tolerated_withholding_remainder(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        // PPN 11,00 USD x 15.123,45 = 166.357,95 menurut dokumen; jurnal 166.357,96.
        $this->mixedInvoice([[$this->ppn, 11.00, 166_357.96], [$this->pph, 6.67, 100_873.41], [$pph42, 152.03, 2_299_218.11]], foreign: true);

        $props = $this->summary();

        $check = $this->check($props, 'tax_breakdown');
        $this->assertSame('failed', $check['status']);
        $this->assertStringContainsString('1 pasangan', $check['detail'], 'Hanya PPN; sisa pembulatan pajak potong tidak dihitung.');
        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame(['rounding'], array_column($rows['PPh 4(2)']['explained'], 'key'));
        $this->assertSame(['unexplained'], array_column($rows['PPN 12']['explained'], 'key'));
    }

    public function test_a_withholding_tax_with_a_zero_amount_does_not_count_towards_the_allowance(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        // Komponen PPh 4(2) bernilai nol ada pada rincian tetapi tidak membentuk potongan di jurnal: yang berlaku satu pajak potong, jatah nol.
        $this->mixedInvoice([[$this->pph, 6.67, 100_873.42], [$pph42, 0.0, null]], foreign: true);

        $check = $this->check($this->summary(), 'tax_breakdown');

        $this->assertSame('failed', $check['status']);
        $this->assertStringContainsString('1 pasangan', $check['detail']);
    }

    public function test_a_foreign_sales_return_with_two_withholding_taxes_gets_the_same_allowance_with_a_negative_sign(): void {
        $pph42    = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        $original = $this->salesInvoice('2026-12-01', 1_200_000);
        $this->mixedInvoice([[$this->pph, 6.67, 100_873.41], [$pph42, 152.03, 2_299_218.11]], foreign: true, returnOf: $original);

        $props = $this->summary();

        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('-2299218.1000', $rows['PPh 4(2)']['document']);
        $this->assertSame('-0.0100', $rows['PPh 4(2)']['difference']);
        $this->assertSame(['rounding' => '-0.0100'], array_column($rows['PPh 4(2)']['explained'], 'amount', 'key'));
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status'], json_encode($props['checks']));
    }

    public function test_the_reversal_journal_of_a_foreign_invoice_gets_its_own_mirrored_allowance(): void {
        $pph42   = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        $invoice = $this->mixedInvoice([[$this->pph, 6.67, 100_873.41], [$pph42, 152.03, 2_299_218.11]], foreign: true);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));

        $props = $this->summary();

        $rows = collect($props['sections'][0]['rows'])->keyBy('tax');
        $this->assertSame('0.0000', $rows['PPh 4(2)']['difference'], 'Selisih jurnal asal +0,01 dan jurnal pembalik -0,01 saling meniadakan.');
        $this->assertSame('ok', $this->check($props, 'tax_breakdown')['status'], json_encode($props['checks']));
    }

    public function test_the_allowance_grows_by_one_minor_unit_per_extra_withholding_tax(): void {
        $pph42 = $this->tax('PPh 4(2)', 10, Tax::CATEGORY_PPH_4_2, Tax::BEHAVIOR_WITHHOLDING);
        $pph22 = $this->tax('PPh 22', 1.5, Tax::CATEGORY_PPH_22, Tax::BEHAVIOR_WITHHOLDING);
        // 10, 20, 30 USD x 15.123,45 = 151.234,50; 302.469,00; 453.703,50.
        $this->mixedInvoice([[$this->pph, 10.00, 151_234.50], [$pph42, 20.00, 302_469.00], [$pph22, 30.00, 453_703.52]], foreign: true);
        $this->assertSame('ok', $this->check($this->summary(), 'tax_breakdown')['status'], 'Tiga pajak potong: jatah 0,02.');

        DB::table('general_ledgers')->where('account_id', $this->withholdingReceivable->id)->where('debit', 453_703.52)->update(['debit' => 453_703.53]);
        DB::table('general_ledgers')->where('account_id', $this->receivable->id)->update(['debit' => DB::raw('debit - 0.01')]);

        $this->assertSame('failed', $this->check($this->summary(), 'tax_breakdown')['status'], '0,03 melebihi jatah.');
    }

    // ---------------------------------------------------------------- masa pajak

    public function test_the_tax_month_follows_the_company_timezone(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        // 2026-11-30 16:59 UTC = 23:59 Jakarta (November); 17:00 UTC = 00:00 1 Desember (Desember).
        $this->salesInvoice('2026-11-30 16:59:00', 1_200_000);
        $this->salesInvoice('2026-11-30 17:00:00', 2_400_000);
        $this->salesInvoice('2026-12-31 16:59:00', 3_600_000);

        $this->assertSame('132000.0000', $this->summary(['month' => '2026-11'])['kpi'][0]['value']);
        $this->assertSame('660000.0000', $this->summary(['month' => '2026-12'])['kpi'][0]['value'], '264.000 + 396.000, sampai 31 Desember 23:59 Jakarta.');
    }

    public function test_an_empty_month_shows_zeros_and_no_rows(): void {
        $props = $this->summary(['month' => '2026-02']);

        $this->assertSame(0, $props['total']);
        $this->assertSame([], $props['sections']);
        $this->assertSame(['0.0000', '0.0000', '0.0000'], array_column($props['kpi'], 'value'));
        $this->assertSame(['ok', 'ok', 'ok'], array_column($props['checks'], 'status'));
        $this->assertSame('0.0000', $props['faktur']['faktur']);
        $this->assertSame(0, $props['unsplit']['purchase']['count']);
    }

    public function test_the_default_month_is_the_current_month_and_a_past_month_is_flagged(): void {
        $this->salesInvoice('2026-11-10', 1_200_000);
        $this->salesInvoice('2026-12-01', 2_400_000);

        $current = $this->summary(['month' => '']);
        $past    = $this->summary(['month' => '2026-11']);

        $this->assertSame('2026-12', $current['month']);
        $this->assertSame('264000.0000', $current['kpi'][0]['value']);
        $this->assertNotContains('tax_summary_current_state', array_column($current['notices'], 'key'));
        $this->assertContains('tax_summary_current_state', array_column($past['notices'], 'key'));
        $this->assertContains('tax_summary_scope', array_column($past['notices'], 'key'));
    }

    // ---------------------------------------------------------------- rekonsiliasi Faktur Pajak dan faktur tidak terpisah

    public function test_tax_invoice_reconciliation_explains_every_cause_of_the_difference(): void {
        // Sama: Faktur Pajak dan jurnal pada masa yang sama.
        $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-OK');
        // Belum diterbitkan: PPN sudah dijurnal, tanpa Faktur Pajak.
        $this->salesInvoice('2026-12-03', 2_400_000);
        // Tidak dipisah (pra-cutover): Faktur Pajak ada, jurnal tanpa baris pajak.
        $embedded = $this->salesDocument('2026-12-04', [[$this->ppn, 1_100_000, 132_000]], ['tax_invoice_serial_number' => 'F-EMB', 'tax_invoice_ppn_amount' => 132_000, 'tax_invoice_dpp_amount' => 1_100_000]);
        $this->postLines($embedded, '2026-12-04', [[$this->receivable, 'D', 1_332_000, null, true], [$this->sales, 'C', 1_332_000]]);
        // Beda masa: faktur bertanggal Desember, jurnal Januari (belum ada di bulan ini).
        $late = $this->salesDocument('2026-12-05', [[$this->ppn, 2_200_000, 264_000]], ['tax_invoice_serial_number' => 'F-LATE', 'tax_invoice_ppn_amount' => 264_000, 'tax_invoice_dpp_amount' => 2_200_000]);
        $this->separatedJournal($late, '2027-01-05', 2_400_000, 264_000, $this->ppn);
        // Jumlah berbeda pada faktur yang sama.
        $this->salesInvoice('2026-12-06', 1_200_000, faktur: 'F-DIFF', fakturAmount: 130_000);
        // Faktur bertanggal November, dijurnal Desember: Faktur Pajak ada di masa lain.
        $this->salesInvoice('2026-12-07', 600_000, faktur: 'F-NOV', invoiceDate: '2026-11-28');

        $props  = $this->summary();
        $faktur = $props['faktur'];

        $this->assertSame('658000.0000', $faktur['faktur']);
        $this->assertSame('594000.0000', $faktur['ledger']);
        $this->assertSame($props['kpi'][0]['value'], $faktur['ledger'], 'Sama dengan PPN keluaran pada ringkasan.');
        $this->assertSame('failed', $this->check($props, 'tax_faktur')['status'], 'Faktur dengan jumlah berbeda menggagalkan pemeriksaan; tiga sebab lain tidak.');
        $this->assertNull($this->check($props, 'tax_faktur')['expected'], 'Selisih antarfaktur dapat saling meniadakan, jadi angka tidak dikirim.');
        $this->assertStringContainsString('1 faktur', $this->check($props, 'tax_faktur')['detail'] ?? '');
        $this->assertSame('64000.0000', $faktur['difference']);
        $this->assertSame(['not_issued' => '-264000.0000', 'not_split' => '132000.0000', 'timing' => '198000.0000', 'amount' => '-2000.0000'], array_column($faktur['components'], 'amount', 'key'));
        $this->assertSame('64000.0000', (string) array_reduce($faktur['components'], fn ($sum, $part) => BigDecimal::of($sum)->plus($part['amount']), '0'), 'Jumlah sebab = selisih.');
        $this->assertSame(4, $faktur['documents'], 'Faktur bertanggal Desember yang sudah punya Faktur Pajak.');
    }

    /**
     * Spek finance-tax-invoice-issue, Requirement 7.2 (Task 4.2): Rekap membaca kolom `tax_invoice_*` faktur, yang kini diisi
     * aksi "Catat Faktur Pajak". Faktur Pajak aktif dihitung terbit.
     */
    public function test_a_tax_invoice_recorded_through_the_action_counts_as_issued(): void {
        $invoice = $this->salesInvoice('2026-12-01', 1_200_000);
        $this->actingAs($this->user);
        app(SalesInvoiceTaxInvoiceService::class)->record($invoice, '01', '010.000-26.00000001', '2026-12-01');

        $faktur = $this->summary()['faktur'];

        $this->assertTrue(BigDecimal::of($faktur['faktur'])->isEqualTo('132000'), 'PPN Faktur Pajak dihitung.');
        $this->assertTrue(BigDecimal::of($faktur['difference'])->isEqualTo('0'));
        $this->assertSame([], $faktur['components'], 'Tidak ada sebab selisih: Faktur Pajak sudah terbit.');
        $this->assertSame(1, $faktur['documents']);
    }

    public function test_a_tax_invoice_marked_canceled_goes_back_to_not_issued(): void {
        $invoice = $this->salesInvoice('2026-12-01', 1_200_000);
        $this->actingAs($this->user);
        $service = app(SalesInvoiceTaxInvoiceService::class);
        $service->record($invoice, '01', '010.000-26.00000001', '2026-12-01');
        $service->markCanceled($invoice->fresh(), 'Dibatalkan di Coretax');

        $faktur = $this->summary()['faktur'];

        $this->assertTrue(BigDecimal::of($faktur['faktur'])->isEqualTo('0'));
        $this->assertSame(['not_issued' => '-132000.0000'], array_column($faktur['components'], 'amount', 'key'), 'Dihitung "belum diterbitkan" lagi.');
        $this->assertSame(0, $faktur['documents']);
    }

    public function test_a_replacement_stays_in_the_month_of_the_invoice_date_not_the_tax_invoice_date(): void {
        // Faktur bertanggal 20 November, dijurnal 1 Desember; Faktur Pajak pengganti bertanggal 1 Desember.
        $invoice = $this->salesInvoice('2026-12-01', 1_200_000, invoiceDate: '2026-11-20');
        $this->actingAs($this->user);
        $service = app(SalesInvoiceTaxInvoiceService::class);
        $service->record($invoice, '01', '010.000-26.00000001', '2026-11-25');
        $service->recordReplacement($invoice->fresh(), '01', '010.000-26.00000002', '2026-12-01', 'Koreksi');

        $november = $this->summary(['month' => '2026-11'])['faktur'];
        $december = $this->summary(['month' => '2026-12'])['faktur'];

        $this->assertTrue(BigDecimal::of($november['faktur'])->isEqualTo('132000'), 'Masa pajak mengikuti tanggal faktur (November).');
        $this->assertSame(1, $november['documents']);
        $this->assertTrue(BigDecimal::of($december['faktur'])->isEqualTo('0'), 'Tanggal Faktur Pajak pengganti tidak memindahkan masa.');
        $this->assertSame(0, $december['documents']);
    }

    public function test_the_not_issued_hint_exists_in_both_languages_and_the_cause_label_is_unchanged(): void {
        foreach (['id', 'en'] as $locale) {
            $hint = trans('report.finance.tax_summary.faktur.not_issued_hint', [], $locale);
            $this->assertNotSame('report.finance.tax_summary.faktur.not_issued_hint', $hint, "Kunci petunjuk hilang di {$locale}.");
            $this->assertStringContainsString('Coretax', $hint);
        }
        $this->assertSame('Faktur Pajak belum diterbitkan untuk faktur yang pajaknya sudah dijurnal', trans('report.finance.tax_summary.faktur.cause.not_issued', [], 'id'));
        $this->assertSame('Tax Invoice not yet issued for invoices whose tax is already journalized', trans('report.finance.tax_summary.faktur.cause.not_issued', [], 'en'));
    }

    public function test_the_faktur_block_names_a_return_as_its_own_cause(): void {
        $original = $this->salesInvoice('2026-12-01', 1_200_000);
        $return   = $this->salesDocument('2026-12-03', [[$this->ppn, 550_000, 66_000]], ['return_against_id' => $original->id]);
        $this->separatedJournal($return, '2026-12-03', 600_000, 66_000, $this->ppn, return: true);

        $faktur = $this->summary()['faktur'];

        $this->assertSame('66000.0000', $faktur['ledger']);
        $this->assertSame('-66000.0000', $faktur['difference']);
        $this->assertSame(['not_issued' => '-132000.0000', 'return' => '66000.0000'], array_column($faktur['components'], 'amount', 'key'), 'Nota Retur bukan "belum diterbitkan" atau "beda masa".');
    }

    public function test_the_faktur_block_names_a_reversal_in_another_month_and_a_same_month_reversal(): void {
        $november = $this->salesInvoice('2026-11-10', 1_200_000);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $november->id)->firstOrFail(), CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        // Diposting lalu dibalik pada bulan yang sama: PPN bersih nol, Faktur Pajak masih tercatat.
        $same = $this->salesInvoice('2026-12-03', 2_400_000, faktur: 'F-SAME');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $same->id)->firstOrFail(), CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));

        $faktur = $this->summary()['faktur'];

        $this->assertSame('-132000.0000', $faktur['ledger'], 'Jurnal pembalik faktur November, ditambah faktur Desember yang bersih nol.');
        $this->assertSame('396000.0000', $faktur['difference']);
        $this->assertSame(['reversal' => '396000.0000'], array_column($faktur['components'], 'amount', 'key'), 'Pembalikan jurnal, bukan "beda masa".');
    }

    /**
     * U-5-44 butir 2 (diputuskan pemilik produk 6 Desember 2026): "pembalikan jurnal" hanya bila pembalikan benar-benar mengubah
     * PPN masa itu. Faktur yang dijurnal 132.000 (3 Des), dibalik (4 Des), dijurnal ulang 132.000 (5 Des) punya PPN bersih 132.000,
     * jadi selisihnya terhadap Faktur Pajak 130.000 adalah "jumlah berbeda" dan pemeriksaan gagal.
     */
    public function test_an_invoice_reversed_and_posted_again_in_the_same_month_is_a_different_amount_not_a_reversal(): void {
        $invoice = $this->salesInvoice('2026-12-03', 1_200_000, faktur: 'F-REPOST', fakturAmount: 130_000);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));
        $this->separatedJournal($invoice, '2026-12-05', 1_200_000, 132_000, $this->ppn);

        $props  = $this->summary();
        $faktur = $props['faktur'];

        $this->assertSame('132000.0000', $faktur['ledger'], '132.000 - 132.000 + 132.000.');
        $this->assertSame('-2000.0000', $faktur['difference']);
        $this->assertSame(['amount' => '-2000.0000'], array_column($faktur['components'], 'amount', 'key'));
        $this->assertSame('failed', $this->check($props, 'tax_faktur')['status']);
        $this->assertStringContainsString('1 faktur', $this->check($props, 'tax_faktur')['detail']);
    }

    public function test_a_reversal_that_changes_the_vat_of_the_month_stays_a_reversal_even_when_posted_again_in_a_later_month(): void {
        $invoice = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-NOV2', invoiceDate: '2026-12-01');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $this->separatedJournal($invoice, '2027-01-05', 1_200_000, 132_000, $this->ppn);

        $faktur = $this->summary()['faktur'];

        $this->assertSame('-132000.0000', $faktur['ledger'], 'Hanya jurnal pembalik jatuh pada Desember.');
        $this->assertSame(['reversal' => '264000.0000'], array_column($faktur['components'], 'amount', 'key'));
    }

    /**
     * N-1b: pada bulan ASAL, jurnal yang sudah dibalik di bulan lain adalah jurnal aktif; pembalikan di bulan berikutnya belum
     * mengubah PPN bulan asal. Faktur Pajak 130.000 bertanggal November, dijurnal 132.000 (10 Nov), dibalik 4 Des, dijurnal ulang
     * 132.000 (5 Des): November berselisih -2.000 "jumlah berbeda" (GAGAL); Desember bersih nol dan tidak punya selisih Faktur Pajak.
     */
    public function test_the_origin_month_of_a_reversed_and_reposted_invoice_shows_a_different_amount_not_a_reversal(): void {
        $invoice = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-ORIGIN', fakturAmount: 130_000);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));
        $this->separatedJournal($invoice, '2026-12-05', 1_200_000, 132_000, $this->ppn);

        $november = $this->summary(['month' => '2026-11']);
        $december = $this->summary(['month' => '2026-12']);

        $this->assertSame('132000.0000', $november['faktur']['ledger'], 'PPN November tetap 132.000.');
        $this->assertSame('-2000.0000', $november['faktur']['difference']);
        $this->assertSame(['amount' => '-2000.0000'], array_column($november['faktur']['components'], 'amount', 'key'));
        $this->assertSame('failed', $this->check($november, 'tax_faktur')['status']);

        $this->assertSame('0.0000', $december['faktur']['ledger'], 'Desember: -132.000 (pembalik) + 132.000 (jurnal ulang).');
        $this->assertSame('0.0000', $december['faktur']['difference']);
        $this->assertSame([], $december['faktur']['components']);
        $this->assertSame('ok', $this->check($december, 'tax_faktur')['status']);
    }

    public function test_the_origin_month_of_an_invoice_reversed_later_without_a_new_journal_is_clean_and_the_reversing_month_is_a_reversal(): void {
        $invoice = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-PURE');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));

        $november = $this->summary(['month' => '2026-11']);
        $december = $this->summary(['month' => '2026-12']);

        $this->assertSame('0.0000', $november['faktur']['difference']);
        $this->assertSame([], $november['faktur']['components'], 'Pembalikan Desember belum mengubah PPN November.');
        $this->assertSame('ok', $this->check($november, 'tax_faktur')['status']);
        $this->assertSame('-132000.0000', $december['faktur']['ledger']);
        $this->assertSame('132000.0000', $december['faktur']['difference']);
        $this->assertSame(['reversal' => '132000.0000'], array_column($december['faktur']['components'], 'amount', 'key'));
    }

    /**
     * Pembalikan beruntun, Faktur Pajak 130.000 dan jurnal 132.000 (hitungan tangan). (A) J1 1 Des, R1 2 Des, J2 3 Des, J2 dibalik
     * 5 Jan: Desember = J1 + R1 (pasangan, bersih nol) + J2 aktif 132.000 sehingga "jumlah berbeda" -2.000 dan `tax_faktur` gagal;
     * Januari hanya R2 -132.000 sehingga `reversal` 132.000 (Faktur Pajak bertanggal Desember tidak ikut Januari).
     */
    public function test_a_chain_of_reversals_across_months_a_second_journal_reversed_in_january(): void {
        $invoice = $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-CHAIN-A', fakturAmount: 130_000);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $second = $this->postLines($invoice, '2026-12-03', [
            [$this->receivable, 'D', 1_332_000, null, true],
            [$this->sales, 'C', 1_200_000],
            [$this->taxOutput, 'C', 132_000, $this->version($this->ppn)],
        ]);
        app(JournalReversalService::class)->reverse($second, CarbonImmutable::parse('2027-01-05 08:00:00', 'UTC'));

        $december = $this->summary(['month' => '2026-12']);
        $january  = $this->summary(['month' => '2027-01']);

        $this->assertSame('132000.0000', $december['faktur']['ledger'], '132.000 - 132.000 + 132.000.');
        $this->assertSame('-2000.0000', $december['faktur']['difference']);
        $this->assertSame(['amount' => '-2000.0000'], array_column($december['faktur']['components'], 'amount', 'key'));
        $this->assertSame('failed', $this->check($december, 'tax_faktur')['status']);

        $this->assertSame('-132000.0000', $january['faktur']['ledger']);
        $this->assertSame(['reversal' => '132000.0000'], array_column($january['faktur']['components'], 'amount', 'key'));
        $this->assertSame('ok', $this->check($january, 'tax_faktur')['status']);
    }

    /**
     * (B) J1 10 Nov, lalu R1 2 Des, J2 3 Des, R2 4 Des: November J1 aktif (pembaliknya di Desember) sehingga "jumlah berbeda"
     * -2.000 dan `tax_faktur` gagal; Desember bersih R1 + J2 + R2 = -132.000 sehingga `reversal` 132.000 dan `tax_faktur` OK.
     */
    public function test_a_chain_of_reversals_across_months_everything_after_the_first_journal_in_december(): void {
        $invoice = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-CHAIN-B', fakturAmount: 130_000);
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail(), CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $second = $this->postLines($invoice, '2026-12-03', [
            [$this->receivable, 'D', 1_332_000, null, true],
            [$this->sales, 'C', 1_200_000],
            [$this->taxOutput, 'C', 132_000, $this->version($this->ppn)],
        ]);
        app(JournalReversalService::class)->reverse($second, CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'));

        $november = $this->summary(['month' => '2026-11']);
        $december = $this->summary(['month' => '2026-12']);

        $this->assertSame('132000.0000', $november['faktur']['ledger']);
        $this->assertSame(['amount' => '-2000.0000'], array_column($november['faktur']['components'], 'amount', 'key'));
        $this->assertSame('failed', $this->check($november, 'tax_faktur')['status']);

        $this->assertSame('-132000.0000', $december['faktur']['ledger'], 'R1 -132.000, J2 +132.000, R2 -132.000.');
        $this->assertSame(['reversal' => '132000.0000'], array_column($december['faktur']['components'], 'amount', 'key'));
        $this->assertSame('ok', $this->check($december, 'tax_faktur')['status']);
    }

    /**
     * Jurnal pembalik tepat di batas bulan menurut zona perusahaan (Asia/Jakarta): 30 November 16:59 UTC = 23:59 November,
     * 17:00 UTC = 00:00 1 Desember.
     */
    public function test_the_reversal_journal_at_the_month_boundary_follows_the_company_timezone(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        $before = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-TZ-BEFORE');
        $after  = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-TZ-AFTER');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $before->id)->firstOrFail(), CarbonImmutable::parse('2026-11-30 16:59:00', 'UTC'));
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $after->id)->firstOrFail(), CarbonImmutable::parse('2026-11-30 17:00:00', 'UTC'));

        $november = $this->summary(['month' => '2026-11']);
        $december = $this->summary(['month' => '2026-12']);

        // November: faktur "before" dibalik dalam bulan yang sama (bersih nol, `reversal` 132.000); faktur "after" masih aktif (selisih nol).
        $this->assertSame('264000.0000', $november['faktur']['faktur']);
        $this->assertSame('132000.0000', $november['faktur']['ledger']);
        $this->assertSame(['reversal' => '132000.0000'], array_column($november['faktur']['components'], 'amount', 'key'));
        // Desember: hanya jurnal pembalik "after" (-132.000), pembalik "before" ada di November.
        $this->assertSame('-132000.0000', $december['faktur']['ledger']);
        $this->assertSame(['reversal' => '132000.0000'], array_column($december['faktur']['components'], 'amount', 'key'));
    }

    public function test_the_faktur_block_does_not_call_an_unposted_invoice_pre_cutover(): void {
        $this->salesDocument('2026-12-02', [[$this->ppn, 1_100_000, 132_000]], ['tax_invoice_serial_number' => 'F-WAIT', 'tax_invoice_ppn_amount' => 132_000, 'tax_invoice_dpp_amount' => 1_100_000]);

        $faktur = $this->summary()['faktur'];

        $this->assertSame(['not_posted' => '132000.0000'], array_column($faktur['components'], 'amount', 'key'));
        $this->assertSame('132000.0000', $faktur['difference']);
    }

    public function test_the_unsplit_block_counts_invoices_with_an_active_journal_and_no_additive_tax_line(): void {
        $this->embeddedInvoice('2026-12-02', 132_000);

        $props = $this->summary();

        $this->assertSame(['count' => 1, 'returns' => 0, 'amount' => '132000.0000', 'cutover' => null], $props['unsplit']['sales']);
    }

    public function test_the_unsplit_block_keeps_separated_cancelled_unposted_and_other_month_invoices_out_and_nets_returns(): void {
        $pre = $this->embeddedInvoice('2026-12-02', 132_000);
        // Dipisah di jurnal: tidak masuk blok ini.
        $this->itemsWithTax($this->salesInvoice('2026-12-02', 1_200_000), 132_000);
        // Campuran: PPN dipisah, pajak lain tertanam; ada baris pajak penambah, jadi bukan "tidak terpisah".
        $mixed = $this->salesDocument('2026-12-02', [[$this->ppn, 1_100_000, 132_000], [$this->unclassified, 500_000, 55_000]]);
        $this->itemsWithTax($mixed, 187_000);
        $this->postLines($mixed, '2026-12-02', [[$this->receivable, 'D', 1_787_000, null, true], [$this->sales, 'C', 1_655_000], [$this->taxOutput, 'C', 132_000, $this->version($this->ppn)]]);
        // Belum diposting (draf atau antrean): urusan banner posting lag, bukan blok ini.
        $this->itemsWithTax($this->salesDocument('2026-12-03', null), 50_000);
        // Dibatalkan.
        $cancelled = $this->embeddedInvoice('2026-12-03', 77_000);
        DB::table('journals')->where('source_id', $cancelled->id)->update(['status' => 'voided']);
        DB::table('sales_invoices')->where('id', $cancelled->id)->update(['status' => json_encode(['canceled'])]);
        // Bulan lain.
        $this->embeddedInvoice('2026-11-30', 99_000);
        // Retur atas faktur pra-cutover tetap tertanam dan bernilai negatif.
        $return = $this->salesDocument('2026-12-04', null, ['return_against_id' => $pre->id]);
        $this->itemsWithTax($return, 44_000);
        $this->postLines($return, '2026-12-04', [[$this->receivable, 'C', 484_000, null, true], [$this->sales, 'D', 484_000]]);

        $unsplit = $this->summary()['unsplit']['sales'];

        $this->assertSame(['count' => 2, 'returns' => 1, 'amount' => '88000.0000'], array_intersect_key($unsplit, array_flip(['count', 'returns', 'amount'])));
    }

    public function test_the_unsplit_block_for_purchases_and_the_cutover_date(): void {
        app(SettingsService::class)->updateInternal(FinanceSetting::class, ['tax_split_from' => ['sales_invoice' => '2026-11-01', 'purchase_invoice' => null]]);
        $bill = $this->purchaseDocument('2026-12-02', [[$this->ppn, 550_000, 66_000]]);
        $item = PurchaseInvoiceItem::create(['purchase_invoice_id' => $bill->id, 'item_id' => ItemVariant::factory()->create(['is_stock_item' => false])->id, 'quantity' => 1, 'rate' => 600_000]);
        DB::table('purchase_invoice_items')->where('id', $item->id)->update(['tax_amount' => 66_000]);
        $this->postLines($bill, '2026-12-02', [[$this->expense, 'D', 666_000], [$this->payable, 'C', 666_000, null, true]]);

        $unsplit = $this->summary()['unsplit'];

        $this->assertSame(['count' => 1, 'returns' => 0, 'amount' => '66000.0000', 'cutover' => null], $unsplit['purchase']);
        $this->assertSame('2026-11-01', $unsplit['sales']['cutover']);
    }

    // ---------------------------------------------------------------- izin

    public function test_the_page_needs_the_general_ledger_permission(): void {
        $this->actingWithAccess([SalesInvoice::class, PurchaseInvoice::class])->get(route('reports.taxSummary'))->assertForbidden();
        $this->actingWithAccess([GeneralLedger::class => [true]])->get(route('reports.taxSummary'))->assertForbidden();
        $this->actingWithAccess([GeneralLedger::class])->get(route('reports.taxSummary'))->assertOk();
    }

    public function test_a_user_with_only_the_ledger_permission_receives_no_document_data(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-1');
        $this->purchaseInvoice('2026-12-01', 600_000);

        $props = $this->summary([], [GeneralLedger::class]);

        $this->assertSame(['sales' => false, 'purchase' => false], $props['documentAccess']);
        $this->assertNull($props['faktur']);
        $this->assertSame(['sales' => null, 'purchase' => null], $props['unsplit']);
        foreach ($props['sections'] as $section) {
            foreach ($section['rows'] as $row) {
                $this->assertNull($row['dpp']);
                $this->assertNull($row['document']);
                $this->assertNull($row['difference']);
                $this->assertSame([], $row['explained']);
            }
        }
        $this->assertSame('132000.0000', $props['kpi'][0]['value'], 'Angka jurnal tetap tampil.');
        $this->assertSame(['skipped', 'skipped'], array_column($props['checks'], 'status'));
        $this->assertContains('tax_summary_documents_sales', array_column($props['notices'], 'key'));
        $this->assertStringNotContainsString('1100000', json_encode($props), 'DPP tidak ikut terkirim.');
    }

    public function test_creator_only_invoice_permission_does_not_open_the_document_parts(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-1');
        $this->purchaseInvoice('2026-12-01', 600_000);
        $grants = [GeneralLedger::class, SalesInvoice::class => [true], PurchaseInvoice::class => [true]];

        $props = $this->summary([], $grants);

        $this->assertSame(['sales' => false, 'purchase' => false], $props['documentAccess']);
        $this->assertNull($props['faktur']);
        $this->assertSame(['sales' => null, 'purchase' => null], $props['unsplit']);
        $this->assertStringNotContainsString('1100000', json_encode($props));
        $this->assertSame('132000.0000', $props['kpi'][0]['value']);

        $csv = $this->actingWithAccess($grants)->downloadCsv('tax_summary', ['month' => '2026-12', 'branch_id' => '']);
        $this->assertStringNotContainsString('1100000', $csv);
        $this->assertNotContains('DPP', collect($this->csvRows($csv))->first(fn (array $row) => ($row[0] ?? null) === 'Bagian'));
        $this->actingWithAccess($grants)->get(route('reports.export', ['report' => 'tax_summary', 'format' => 'pdf', 'month' => '2026-12']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->actingWithAccess($grants)->post(route('reports.issues.store'), ['report' => 'tax_summary', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'tax_breakdown', 'url' => 'http://localhost/reports/tax-summary'], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_the_invoice_date_boundaries_follow_the_company_timezone(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        // Tanggal faktur (UTC): 16:59:59 UTC = 23:59:59 Jakarta; 17:00:00 UTC = 00:00:00 hari berikutnya di Jakarta.
        foreach ([['2026-11-30 16:59:59', 100_000], ['2026-11-30 17:00:00', 200_000], ['2026-12-31 16:59:59', 400_000], ['2026-12-31 17:00:00', 800_000]] as $i => [$date, $ppn]) {
            $this->salesDocument($date, [[$this->ppn, 1, $ppn]], ['tax_invoice_serial_number' => "F-TZ{$i}", 'tax_invoice_ppn_amount' => $ppn, 'tax_invoice_dpp_amount' => 1]);
        }
        $this->embeddedInvoice('2026-11-30 16:59:59', 11_000);
        $this->embeddedInvoice('2026-11-30 17:00:00', 22_000);
        $this->embeddedInvoice('2026-12-31 16:59:59', 44_000);
        $this->embeddedInvoice('2026-12-31 17:00:00', 88_000);

        $november = $this->summary(['month' => '2026-11']);
        $december = $this->summary(['month' => '2026-12']);

        $this->assertSame('100000.0000', $november['faktur']['faktur'], '30 November 23:59:59 Jakarta.');
        $this->assertSame('600000.0000', $december['faktur']['faktur'], '1 Desember 00:00:00 sampai 31 Desember 23:59:59 Jakarta.');
        $this->assertSame('11000.0000', $november['unsplit']['sales']['amount']);
        $this->assertSame('66000.0000', $december['unsplit']['sales']['amount']);
    }

    public function test_each_side_needs_its_own_invoice_permission(): void {
        $this->salesInvoice('2026-12-01', 1_200_000);
        $this->purchaseInvoice('2026-12-01', 600_000);

        $salesOnly = $this->summary([], [GeneralLedger::class, SalesInvoice::class]);

        $this->assertSame(['sales' => true, 'purchase' => false], $salesOnly['documentAccess']);
        $this->assertNotNull($salesOnly['sections'][0]['rows'][0]['dpp']);
        $this->assertNull($salesOnly['sections'][1]['rows'][0]['dpp']);
        $this->assertNull($salesOnly['unsplit']['purchase']);
        $this->assertNotNull($salesOnly['unsplit']['sales']);
    }

    // ---------------------------------------------------------------- cabang (P-10)

    /** Bagian jurnal menurut cabang baris jurnal (U-G1b-14); jurnal faktur membawa cabang fakturnya, jadi hasilnya sama dengan cabang faktur. */
    public function test_p10_the_branch_follows_the_journal_lines_and_a_restricted_user_never_sees_another_branch(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, branch: $this->north);
        $this->salesInvoice('2026-12-01', 2_400_000, branch: $this->south);
        $this->salesInvoice('2026-12-01', 3_600_000, branch: null);

        $all   = $this->summary(['branch_id' => '']);
        $north = $this->summary(['branch_id' => ''], self::GRANTS, $this->north, [$this->north]);
        $south = $this->summary(['branch_id' => $this->south->id]);

        $this->assertSame('792000.0000', $all['kpi'][0]['value']);
        $this->assertSame('132000.0000', $north['kpi'][0]['value'], 'Pengguna cabang Utara hanya melihat dokumen Utara.');
        $this->assertSame('264000.0000', $south['kpi'][0]['value']);
        $this->assertContains('tax_summary_branch', array_column($north['notices'], 'key'));
        $this->assertNotContains('tax_summary_branch', array_column($all['notices'], 'key'));
        $this->assertNotNull($north['faktur']);
        $this->assertSame('132000.0000', $north['sections'][0]['rows'][0]['document']);
        $this->assertNotContains('branch_id', array_column($north['filterFields'], 'key'), 'Pengguna terbatas satu cabang tidak diberi pilihan cabang.');
        $this->assertContains('branch_id', array_column($all['filterFields'], 'key'));
    }

    public function test_p10_the_faktur_and_unsplit_blocks_follow_the_same_document_branch(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-N', branch: $this->north);
        $this->salesInvoice('2026-12-01', 2_400_000, faktur: 'F-S', branch: $this->south);
        $this->embeddedInvoice('2026-12-02', 132_000, $this->north);
        $this->embeddedInvoice('2026-12-02', 44_000, $this->south);

        $north = $this->summary(['branch_id' => ''], self::GRANTS, $this->north, [$this->north]);

        $this->assertSame(['132000.0000', '132000.0000'], [$north['faktur']['faktur'], $north['faktur']['ledger']]);
        $this->assertSame(['count' => 1, 'amount' => '132000.0000'], array_intersect_key($north['unsplit']['sales'], array_flip(['count', 'amount'])));
    }

    /**
     * U-G1b-14 (menggantikan U-5-39): bagian jurnal memakai cabang BARIS jurnal, bagian faktur memakai cabang FAKTUR. Jurnal
     * faktur lama yang belum bercabang (sebelum backfill) tidak masuk bagian jurnal laporan cabang, tetapi fakturnya tetap
     * masuk bagian faktur cabangnya; laporan semua cabang memuat keduanya.
     */
    public function test_the_journal_section_follows_the_journal_branch_and_the_invoice_section_follows_the_invoice_branch(): void {
        $assigned   = $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-A', branch: $this->north);
        $unassigned = $this->salesInvoice('2026-12-02', 2_400_000, faktur: 'F-B', branch: $this->north);
        DB::table('journals')->where('source_id', $unassigned->id)->update(['branch_id' => null]);
        DB::table('general_ledgers')->whereIn('journal_id', DB::table('journals')->where('source_id', $unassigned->id)->pluck('id'))->update(['branch_id' => null]);
        // Jurnal bercabang selatan atas faktur bercabang utara: bagian jurnal ikut jurnal, bagian faktur ikut faktur.
        $moved = $this->salesInvoice('2026-12-03', 3_600_000, faktur: 'F-C', branch: $this->north);
        DB::table('journals')->where('source_id', $moved->id)->update(['branch_id' => $this->south->id]);
        DB::table('general_ledgers')->whereIn('journal_id', DB::table('journals')->where('source_id', $moved->id)->pluck('id'))->update(['branch_id' => $this->south->id]);

        $all   = $this->summary(['branch_id' => '']);
        $north = $this->summary(['branch_id' => $this->north->id]);
        $south = $this->summary(['branch_id' => $this->south->id]);

        $this->assertSame('792000.0000', $all['kpi'][0]['value']);
        $this->assertSame('132000.0000', $north['kpi'][0]['value'], 'Hanya jurnal bercabang Utara: faktur A.');
        $this->assertSame('396000.0000', $south['kpi'][0]['value'], 'Jurnal faktur C bercabang Selatan.');
        // Bagian faktur: ketiga Faktur Pajak bercabang Utara.
        $this->assertSame('792000.0000', $north['faktur']['faktur']);
        $this->assertSame('0.0000', $south['faktur']['faktur']);
    }

    /**
     * Populasi bagian faktur menurut cabang FAKTUR walau jurnalnya tanpa cabang atau bercabang lain (U-G1b-14): faktur Utara
     * tanpa nomor seri yang jurnalnya tanpa cabang tetap terbaca oleh rekonsiliasi cabang Utara, dan selisihnya terhadap PPN
     * bagian jurnal (yang menurut cabang baris) tampil sebagai sebab yang sudah ada (`other`), bukan hilang.
     */
    public function test_the_invoice_section_population_follows_the_invoice_branch_even_when_the_journal_branch_differs(): void {
        $invoice = $this->salesInvoice('2026-12-02', 1_200_000, branch: $this->north);
        DB::table('journals')->where('source_id', $invoice->id)->update(['branch_id' => null]);
        DB::table('general_ledgers')->whereIn('journal_id', DB::table('journals')->where('source_id', $invoice->id)->pluck('id'))->update(['branch_id' => null]);

        $north = $this->summary(['branch_id' => $this->north->id]);

        $this->assertSame('0.0000', $north['kpi'][0]['value'], 'Bagian jurnal menurut cabang baris: jurnal tanpa cabang tidak ikut.');
        $this->assertSame('0.0000', $north['faktur']['ledger'], 'Angka bagian jurnal sama dengan KPI.');
        $other = collect($north['faktur']['components'])->firstWhere('key', 'other');
        $this->assertSame('132000.0000', $other['amount'], 'Selisih terhadap bagian jurnal tampil sebagai sebab yang ada, tidak hilang.');
    }

    /** Jurnal tanpa sumber dokumen ikut cabang barisnya (U-G1b-14); jurnal tanpa cabang hanya masuk laporan semua cabang. */
    public function test_a_line_from_a_source_without_a_document_follows_its_journal_branch(): void {
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'),
            [
                new JournalLineDraft($this->taxInput->id, debit: 50_000, taxRuleVersionId: $this->version($this->ppn)),
                new JournalLineDraft($this->cash->id, credit: 50_000),
            ],
            branchId: $this->north->id,
        ));

        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-12-03 08:00:00', 'UTC'),
            [
                new JournalLineDraft($this->taxInput->id, debit: 7_000, taxRuleVersionId: $this->version($this->ppn)),
                new JournalLineDraft($this->cash->id, credit: 7_000),
            ],
        ));

        $all   = $this->summary();
        $north = $this->summary(['branch_id' => $this->north->id]);
        $south = $this->summary(['branch_id' => $this->south->id]);

        $this->assertSame(['other'], array_column($all['sections'], 'side'));
        $this->assertSame('57000.0000', $all['sections'][0]['rows'][0]['ledger']);
        $this->assertSame('50000.0000', $north['sections'][0]['rows'][0]['ledger'], 'Cabang menurut baris jurnal.');
        $this->assertSame([], $south['sections'], 'Jurnal tanpa cabang hanya masuk laporan semua cabang.');
        $this->assertSame('0.0000', $all['kpi'][0]['value'], 'Sumber lain tidak masuk PPN keluaran maupun masukan.');
    }

    public function test_a_branch_the_user_does_not_belong_to_is_forbidden(): void {
        $this->actingWithAccess(self::GRANTS, $this->south, [$this->north])->get(route('reports.taxSummary'))->assertForbidden();
        $this->actingWithAccess(self::GRANTS, null, [])->get(route('reports.taxSummary'))->assertForbidden();
    }

    // ---------------------------------------------------------------- filter

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidFilters(): array {
        return [
            'bulan salah'     => [['month' => '2026-13'], 'month'],
            'bulan bukan Y-m' => [['month' => '2026-12-01'], 'month'],
            'bulan teks'      => [['month' => 'desember'], 'month'],
            'bulan array'     => [['month' => ['2026-12']], 'month'],
            'mata uang asing' => [['currency' => 'USD'], 'currency'],
            'cabang array'    => [['branch_id' => ['x']], 'branch_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('invalidFilters')]
    public function test_an_invalid_filter_is_rejected_and_not_remembered(array $query, string $field): void {
        $this->actingWithAccess(self::GRANTS)->get(route('reports.taxSummary', $query))->assertSessionHasErrors($field);
        $this->actingWithAccess(self::GRANTS)->get(route('reports.taxSummary'))->assertOk();
    }

    public function test_the_filter_covers_exactly_one_calendar_month_of_tax_lines(): void {
        $leap = TaxSummaryFilter::fromValues(['month' => '2028-02']);
        $this->assertSame(['2028-02-01', '2028-02-29'], [$leap->firstDay(), $leap->lastDay()]);
        $this->assertSame(['Masa pajak' => '2028-02'], $leap->toSummary());
        $this->assertSame([], $leap->defaults());
        $this->assertSame(['month' => '2026-12'], TaxSummaryFilter::fromValues([])->defaults());

        $this->salesInvoice('2026-11-30 16:59:00', 1_200_000);
        $this->salesInvoice('2026-12-01 00:00:00', 2_400_000);
        $this->salesInvoice('2026-12-31 23:59:59', 3_600_000);
        $this->salesInvoice('2027-01-01 00:00:00', 1_200_000);
        $query = TaxSummaryFilter::fromValues(['month' => '2026-12'])->applyTo(LedgerLineRow::query());

        $this->assertSame(2, $query->where('account_id', $this->taxOutput->id)->count(), 'Batas bawah termasuk, batas atas (1 Januari) tidak.');
    }

    public function test_a_fiscal_period_or_date_range_is_not_a_tax_period_filter(): void {
        $this->salesInvoice('2026-12-01', 1_200_000);

        $props = $this->summary(['fiscal_period_id' => 'x', 'date_from' => '2026-01-01', 'date_to' => '2026-01-31']);

        $this->assertSame('2026-12', $props['month']);
        $this->assertSame('132000.0000', $props['kpi'][0]['value']);
    }

    // ---------------------------------------------------------------- ekspor

    public function test_the_csv_export_keeps_whole_numbers_and_neutralises_formula_names(): void {
        $this->ppn->forceFill(['name' => '=HYPERLINK("x")'])->save();
        $this->salesInvoice('2026-12-01', 1_200_000);

        $csv = $this->actingWithAccess(self::GRANTS)->downloadCsv('tax_summary', ['month' => '2026-12', 'branch_id' => '']);

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('132000.00', $csv);
        $this->assertStringContainsString('1100000.00', $csv);
        $this->assertStringContainsString('Rekap Pajak', $csv);
        $this->assertStringContainsString('bukan pengganti SPT', $csv);
    }

    public function test_the_export_without_invoice_permission_has_no_document_columns(): void {
        $this->salesInvoice('2026-12-01', 1_200_000);

        $csv = $this->actingWithAccess([GeneralLedger::class])->downloadCsv('tax_summary', ['month' => '2026-12', 'branch_id' => '']);

        $this->assertStringContainsString('132000.00', $csv);
        $this->assertStringNotContainsString('1100000', $csv);
        $header = collect($this->csvRows($csv))->first(fn (array $row) => ($row[0] ?? null) === 'Bagian');
        $this->assertNotContains('DPP', $header);
        $this->assertNotContains('Pajak menurut Dokumen', $header);

        $this->actingWithAccess([GeneralLedger::class])->get(route('reports.export', ['report' => 'tax_summary', 'format' => 'pdf', 'month' => '2026-12']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_the_export_needs_the_same_permission_as_the_page(): void {
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.export', ['report' => 'tax_summary', 'format' => 'csv']))->assertForbidden();
    }

    public function test_a_failed_document_check_can_be_reported_only_with_the_permission_of_the_documents(): void {
        FormatingSeries::firstOrCreate(['model' => Ticket::class], ['name' => 'Ticket', 'format' => '#@[yy]/@[iiii]', 'logs' => ['iy' => []]]);
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        Notification::fake();
        $payload = fn (string $check) => ['report' => 'tax_summary', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => $check, 'url' => 'http://localhost/reports/tax-summary'];
        $post    = fn (array $grants, string $check) => $this->actingWithAccess($grants)->post(route('reports.issues.store'), $payload($check), ['Accept' => 'application/json']);

        $post([GeneralLedger::class], 'tax_breakdown')->assertForbidden();
        $post([GeneralLedger::class, PurchaseInvoice::class], 'tax_faktur')->assertForbidden();
        $post([GeneralLedger::class, PurchaseInvoice::class], 'tax_breakdown')->assertCreated();
        $post([GeneralLedger::class, SalesInvoice::class], 'tax_faktur')->assertCreated();
        $post([SalesInvoice::class], 'tax_faktur')->assertForbidden();
    }

    // ---------------------------------------------------------------- kinerja

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_documents(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-A1');
        $this->purchaseInvoice('2026-12-01', 600_000);
        [$few] = $this->queryCount();

        for ($i = 0; $i < 12; $i++) {
            $this->salesInvoice('2026-12-02', 1_200_000, faktur: "F-B{$i}");
            $this->purchaseInvoice('2026-12-02', 600_000);
        }
        [$many] = $this->queryCount();

        $this->assertSame($few, $many);
    }

    public function test_the_number_of_queries_grows_per_chunk_and_not_per_document_across_the_chunk_boundary(): void {
        $this->salesInvoice('2026-12-01', 1_200_000, faktur: 'F-C0');
        $this->purchaseInvoice('2026-12-01', 600_000);
        [$small] = $this->queryCount(100);

        for ($i = 1; $i < 12; $i++) {
            $this->salesInvoice('2026-12-02', 1_200_000, faktur: "F-C{$i}");
            $this->purchaseInvoice('2026-12-02', 600_000);
        }
        // 12 faktur penjualan + 12 faktur pembelian: satu potongan pada ukuran 100, beberapa potongan pada ukuran 5.
        [$oneChunk, $whole] = $this->queryCount(100);
        [$fiveSized, $cut]  = $this->queryCount(5);

        $this->assertSame($small, $oneChunk, 'Satu potongan: jumlah query tetap walau dokumen bertambah.');
        $this->assertGreaterThan($oneChunk, $fiveSized);
        // Terukur 6 Desember 2026: 35 query untuk satu potongan (2 maupun 24 dokumen), 73 query untuk potongan berukuran 5
        // (sekitar 5 potongan jurnal, 3 potongan faktur per sisi): kira-kira 8 query per potongan, tidak bergantung pada jumlah dokumen.
        $this->assertLessThanOrEqual($oneChunk + 5 * 10, $fiveSized, "satu potongan {$oneChunk} query, potongan berukuran 5 {$fiveSized} query");
        foreach (['sections', 'faktur', 'unsplit', 'checks'] as $part) {
            $this->assertEquals($whole[$part], $cut[$part], "Bagian {$part} harus sama pada ukuran potongan 5 dan 100.");
        }
    }

    public function test_a_soft_deleted_invoice_with_a_ppn_line_stays_out_of_the_faktur_reconciliation(): void {
        // Perilaku sebelum optimasi (Task 9.1): populasi rekonsiliasi hanya faktur yang belum dihapus (`deleted_at` null),
        // baik yang masuk lewat nomor seri Faktur Pajak maupun yang masuk lewat baris PPN jurnalnya.
        $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-OK');
        $withSerial = $this->salesInvoice('2026-12-03', 2_400_000, faktur: 'F-DEL');
        $booked     = $this->salesInvoice('2026-12-04', 600_000);
        DB::table('sales_invoices')->whereIn('id', [$withSerial->id, $booked->id])->update(['deleted_at' => now()]);

        $faktur = $this->summary()['faktur'];

        $this->assertSame('132000.0000', $faktur['faktur'], 'Hanya faktur yang belum dihapus.');
        $this->assertSame('462000.0000', $faktur['ledger'], 'PPN keluaran bagian jurnal tetap memuat jurnal faktur yang dihapus.');
        $this->assertSame(1, $faktur['documents']);
        $this->assertSame('-330000.0000', $faktur['difference']);
        $this->assertSame(['other' => '-330000.0000'], array_column($faktur['components'], 'amount', 'key'), 'Selisihnya tampil sebagai faktur yang tidak lagi ada, bukan sebagai sebab faktur lain.');
    }

    public function test_the_report_does_not_depend_on_the_chunk_size_with_every_kind_of_difference_present(): void {
        $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-OK');
        $this->salesInvoice('2026-12-03', 2_400_000);
        $this->salesInvoice('2026-12-04', 1_200_000, faktur: 'F-DIFF', fakturAmount: 130_000);
        $this->salesInvoice('2026-12-05', 600_000, faktur: 'F-NOV', invoiceDate: '2026-11-28');
        $this->embeddedInvoice('2026-12-06', 132_000);
        $this->purchaseInvoice('2026-12-02', 600_000);
        $wrong = $this->salesDocument('2026-12-07', [[$this->ppn, 1_100_000, 132_000]]);
        $this->separatedJournal($wrong, '2026-12-07', 1_200_000, 132_500, $this->ppn);
        $reversed = $this->salesInvoice('2026-12-08', 1_200_000, faktur: 'F-REV');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $reversed->id)->firstOrFail(), CarbonImmutable::parse('2026-12-09 08:00:00', 'UTC'));
        for ($i = 0; $i < 6; $i++) {
            $this->salesInvoice('2026-12-10', 1_200_000, faktur: "F-X{$i}");
        }

        [, $whole] = $this->queryCount(100);
        [, $cut]   = $this->queryCount(3);

        $this->assertNotEmpty($whole['faktur']['components']);
        $this->assertSame('failed', $this->check($whole, 'tax_breakdown')['status'], 'Data uji memang memuat perbedaan.');
        foreach (['sections', 'faktur', 'unsplit', 'checks'] as $part) {
            $this->assertEquals($whole[$part], $cut[$part], "Bagian {$part} harus sama pada ukuran potongan 3 dan 100.");
        }
    }

    /**
     * Task 9.2: id faktur penjualan bermuatan PPN dibaca `groups()` dari baris pajak yang sama dengan `documentPass`, tidak lagi
     * lewat query tersendiri di `faktur()`. Acuannya `faktur()` tanpa id itu, yang masih membaca sendiri (jalur lama): hasilnya
     * harus identik pada populasi campuran (nomor seri tanpa jurnal, jurnal tanpa nomor seri, faktur masa lain, pembalikan,
     * pembelian, faktur dihapus lunak, cabang lain).
     */
    public function test_the_faktur_sources_read_with_the_tax_lines_give_the_same_reconciliation_as_the_stand_alone_read(): void {
        $this->salesInvoice('2026-12-02', 1_200_000, faktur: 'F-OK');
        $this->salesInvoice('2026-12-03', 2_400_000);
        $this->embeddedInvoice('2026-12-06', 132_000);
        $this->salesDocument('2026-12-04', [[$this->ppn, 1_100_000, 132_000]], ['tax_invoice_serial_number' => 'F-WAIT', 'tax_invoice_ppn_amount' => 132_000, 'tax_invoice_dpp_amount' => 1_100_000]);
        $late = $this->salesDocument('2026-12-05', [[$this->ppn, 2_200_000, 264_000]], ['tax_invoice_serial_number' => 'F-LATE', 'tax_invoice_ppn_amount' => 264_000, 'tax_invoice_dpp_amount' => 2_200_000]);
        $this->separatedJournal($late, '2027-01-05', 2_400_000, 264_000, $this->ppn);
        $this->salesInvoice('2026-12-07', 600_000, faktur: 'F-NOV', invoiceDate: '2026-11-28');
        $this->salesInvoice('2026-12-08', 1_200_000, faktur: 'F-DIFF', fakturAmount: 130_000);
        $this->salesInvoice('2026-12-09', 1_200_000, faktur: 'F-NORTH', branch: $this->north);
        $this->salesInvoice('2026-12-09', 2_400_000, branch: $this->south);
        $this->purchaseInvoice('2026-12-02', 600_000);
        $november = $this->salesInvoice('2026-11-10', 1_200_000, faktur: 'F-REV');
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $november->id)->firstOrFail(), CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $deleted = $this->salesInvoice('2026-12-04', 600_000);
        DB::table('sales_invoices')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        // Faktur cabang Utara yang jurnalnya tanpa cabang: populasi faktur menurut cabang FAKTUR, bukan cabang baris jurnal.
        $unassigned = $this->salesInvoice('2026-12-10', 1_200_000, branch: $this->north);
        $journalIds = DB::table('journals')->where('source_id', $unassigned->id)->pluck('id')->all();
        DB::table('journals')->whereIn('id', $journalIds)->update(['branch_id' => null]);
        DB::table('general_ledgers')->whereIn('journal_id', $journalIds)->update(['branch_id' => null]);

        $builder = app(TaxSummaryBuilder::class);
        foreach ([['month' => '2026-12'], ['month' => '2026-11'], ['month' => '2027-01'], ['month' => '2026-12', 'branch_id' => $this->north->id], ['month' => '2026-12', 'branch_id' => $this->south->id], ['month' => '2026-11', 'branch_id' => $this->north->id]] as $values) {
            $filter  = TaxSummaryFilter::fromValues($values);
            $groups  = $builder->groups($filter, ['sales' => true, 'purchase' => true]);
            $sources = $groups['fakturSources'];

            $this->assertIsArray($sources);
            $this->assertSame($sources, array_values(array_unique($sources)), 'Tanpa duplikat.');
            $this->assertEquals($builder->faktur($filter), $builder->faktur($filter, $sources), 'Bulan dan cabang: ' . json_encode($values));
        }

        // Id yang dibaca hanya faktur penjualan bermuatan PPN penambah pada masa itu (bukan pembelian, bukan masa lain).
        $december = $builder->groups(TaxSummaryFilter::fromValues(['month' => '2026-12']), ['sales' => true, 'purchase' => true])['fakturSources'];
        $this->assertContains($november->id, $december, 'Jurnal pembalik faktur November jatuh pada Desember.');
        $this->assertNotContains(SalesInvoice::query()->where('tax_invoice_serial_number', 'F-WAIT')->value('id'), $december, 'Belum dijurnal.');
        $this->assertNotContains($late->id, $december, 'Jurnalnya Januari.');
        $this->assertSame([], array_intersect($december, DB::table('purchase_invoices')->pluck('id')->all()));
        // Dengan filter cabang, id faktur dibaca tanpa filter cabang baris (rencana cepat yang sama): jurnal tanpa cabang ikut,
        // dan populasi faktur disaring menurut cabang faktur oleh `faktur()`.
        $north = $builder->groups(TaxSummaryFilter::fromValues(['month' => '2026-12', 'branch_id' => $this->north->id]), ['sales' => true, 'purchase' => true])['fakturSources'];
        $this->assertSame(collect($december)->sort()->values()->all(), collect($north)->sort()->values()->all());
        $this->assertContains($unassigned->id, $north);

        // Tanpa izin dokumen penjualan, id tidak dibaca untuk rekonsiliasi; tanpa izin dokumen sama sekali, tidak ada bagian dokumen.
        $this->assertNull($builder->groups(TaxSummaryFilter::fromValues(['month' => '2026-12']), ['sales' => false, 'purchase' => false])['fakturSources']);
        $purchaseOnly = $builder->groups(TaxSummaryFilter::fromValues(['month' => '2026-12']), ['sales' => false, 'purchase' => true])['fakturSources'];
        $this->assertNull($purchaseOnly, 'Hanya sisi penjualan yang menjadi bahan rekonsiliasi Faktur Pajak; tanpa sisi itu daftarnya null, bukan [].');
        // `[]` berarti "tidak ada faktur ber-PPN pada masa itu" dan dipercaya apa adanya: faktur tanpa nomor seri yang hanya
        // terjangkau lewat himpunan jurnal (mis. 2026-12-03) terbuang, jadi hasilnya berbeda dari pembacaan mandiri (`null`).
        // Karena itu `groups()` mengembalikan null, bukan `[]`, bila sisi penjualan tidak dibaca.
        $filter = TaxSummaryFilter::fromValues(['month' => '2026-12']);
        $stand  = $builder->faktur($filter);
        $this->assertNotEquals($stand, $builder->faktur($filter, []), 'Himpunan jurnal memuat faktur yang tidak terjangkau lewat nomor seri.');
        $this->assertEquals($stand, $builder->faktur($filter, null));
    }

    // ---------------------------------------------------------------- pembantu

    /**
     * @return array{0: int, 1: array<string, mixed>} jumlah query dan isi laporan
     */
    private function queryCount(int $chunk = 500): array {
        $filter = TaxSummaryFilter::fromValues(['month' => '2026-12']);
        $this->app->instance(TaxSummaryBuilder::class, new TaxSummaryBuilder(app(FiscalPeriodService::class), app(JournalService::class), $chunk));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $props = $this->app->make(TaxSummaryReport::class)->build($filter, $this->permissions());
        $count = \count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$count, $props];
    }

    private function permissions(): PermissionChecker {
        $permissions = [];
        foreach (self::GRANTS as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]];
        }

        return new PermissionChecker($permissions);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<class-string>  $grants
     * @param  list<Branch>|null  $branches
     * @return array<string, mixed>
     */
    private function summary(array $query = [], array $grants = self::GRANTS, ?Branch $current = null, ?array $branches = null): array {
        // Filter tersimpan di sesi: setiap pemanggilan menyatakan seluruhnya.
        $query += ['month' => '2026-12', 'branch_id' => ''];

        $props = $this->actingWithAccess($grants, $current, $branches)->reportProps('reports.taxSummary', $query);

        // Pada setiap baris, jumlah rincian selisih sama dengan selisihnya (tanda menurut pengaruh pada selisih).
        foreach ($props['sections'] as $section) {
            foreach ($section['rows'] as $row) {
                if ($row['difference'] !== null) {
                    $sum = array_reduce($row['explained'], fn ($total, $part) => BigDecimal::of($total)->plus($part['amount']), BigDecimal::zero());
                    $this->assertTrue(BigDecimal::of($row['difference'])->isEqualTo($sum), "{$row['tax']}: rincian {$sum} bukan selisih {$row['difference']}");
                }
            }
        }

        return $props;
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function check(array $props, string $key): array {
        return collect($props['checks'])->firstWhere('key', $key);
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
     * Faktur penjualan dengan rincian pajak komponen `[pajak, DPP, jumlah pajak]` (mata uang dokumen).
     *
     * @param  list<array{0: Tax, 1: float|int, 2: float|int}>|null  $components  null = tanpa rincian pajak
     * @param  array<string, mixed>  $extra  kolom dokumen
     */
    private function salesDocument(string $date, ?array $components, array $extra = []): SalesInvoice {
        $invoice = $this->makeUnpaidSalesInvoice(1_000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update([
            'customer_id'   => $this->customerId,
            'date'          => strlen($date) === 10 ? "{$date} 08:00:00" : $date,
            'branch_id'     => $this->branch->id,
            'tax_breakdown' => $components === null ? null : json_encode($this->breakdown($components)),
            ...$extra,
        ]);

        return $invoice->fresh();
    }

    private function purchaseDocument(string $date, ?array $components, array $extra = []): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice(1_000);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update([
            'supplier_id'   => $this->supplierId,
            'date'          => strlen($date) === 10 ? "{$date} 08:00:00" : $date,
            'branch_id'     => $this->branch->id,
            'tax_breakdown' => $components === null ? null : json_encode($this->breakdown($components)),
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
     * Faktur penjualan berpajak terpisah beserta jurnalnya. DPP = jumlah bersih x 11/12.
     *
     * @param  string|null  $faktur  nomor seri Faktur Pajak; null = belum diterbitkan
     */
    private function salesInvoice(string $journalDate, float $net, ?string $faktur = null, ?float $fakturAmount = null, ?string $invoiceDate = null, ?Branch $branch = null): SalesInvoice {
        $tax     = round($net * 11 / 12 * 0.12, 2);
        $dpp     = round($net * 11 / 12, 2);
        $invoice = $this->salesDocument($invoiceDate ?? $journalDate, [[$this->ppn, $dpp, $tax]], array_filter([
            'branch_id'                 => ($branch ?? $this->branch)->id,
            'tax_invoice_serial_number' => $faktur,
            'tax_invoice_ppn_amount'    => $faktur === null ? null : ($fakturAmount ?? $tax),
            'tax_invoice_dpp_amount'    => $faktur === null ? null : $dpp,
        ], fn ($value) => $value !== null));
        $this->separatedJournal($invoice, $journalDate, $net, $tax, $this->ppn);

        return $invoice->fresh();
    }

    private function purchaseInvoice(string $journalDate, float $net, ?Branch $branch = null): PurchaseInvoice {
        $tax     = round($net * 11 / 12 * 0.12, 2);
        $invoice = $this->purchaseDocument($journalDate, [[$this->ppn, round($net * 11 / 12, 2), $tax]], ['branch_id' => ($branch ?? $this->branch)->id]);
        $this->postLines($invoice, $journalDate, [
            [$this->expense, 'D', $net],
            [$this->taxInput, 'D', $tax, $this->version($this->ppn)],
            [$this->payable, 'C', $net + $tax, null, true],
        ]);

        return $invoice->fresh();
    }

    /**
     * Faktur penjualan dengan beberapa pajak (PPN dan/atau pajak potong) beserta jurnalnya: `[pajak, jumlah menurut dokumen,
     * jumlah di jurnal]`; jumlah jurnal null = komponen hanya ada pada rincian dokumen (tanpa baris jurnal). Faktur valas
     * memakai USD pada kurs 15.123,45 (jumlah dokumen dalam USD, jumlah jurnal dalam rupiah). Retur menjurnal sisi sebaliknya.
     *
     * @param  list<array{0: Tax, 1: float, 2: ?float}>  $parts
     */
    private function mixedInvoice(array $parts, bool $foreign, ?SalesInvoice $returnOf = null): SalesInvoice {
        $extra   = $foreign ? ['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15123.45] : [];
        $invoice = $this->salesDocument('2026-12-02', array_map(fn (array $part): array => [$part[0], $part[1] * 10, $part[1]], $parts), $extra + ($returnOf === null ? [] : ['return_against_id' => $returnOf->id]));

        $debit      = $returnOf === null ? 'D' : 'C';
        $credit     = $returnOf === null ? 'C' : 'D';
        $sales      = 10_000_000.0;
        $receivable = $sales;
        $lines      = [[$this->sales, $credit, $sales]];
        foreach ($parts as $part) {
            if ($part[2] === null) {
                continue;
            }
            if ($part[0]->behavior === Tax::BEHAVIOR_WITHHOLDING) {
                $lines[] = [$this->withholdingReceivable, $debit, $part[2], $this->version($part[0])];
                $receivable -= $part[2];

                continue;
            }
            $lines[] = [$this->taxOutput, $credit, $part[2], $this->version($part[0])];
            $receivable += $part[2];
        }
        array_unshift($lines, [$this->receivable, $debit, round($receivable, 2), null, true]);
        $this->postLines($invoice, '2026-12-02', $lines);

        return $invoice->fresh();
    }

    /**
     * Jurnal faktur penjualan dengan baris pajak terpisah (sisi dibalik untuk retur).
     */
    private function separatedJournal(SalesInvoice $invoice, string $date, float $net, float $tax, Tax $taxModel, bool $return = false): void {
        $side = $return ? ['C', 'D'] : ['D', 'C'];
        $this->postLines($invoice, $date, [
            [$this->receivable, $side[0], $net + $tax, null, true],
            [$this->sales, $side[1], $net],
            [$this->taxOutput, $side[1], $tax, $this->version($taxModel)],
        ]);
    }

    /**
     * @param  list<array{0: Account, 1: string, 2: float|int, 3?: ?string, 4?: bool}>  $lines  akun, sisi (D/C), jumlah, versi pajak, pihak
     */
    private function postLines(Model $source, string $date, array $lines): Journal {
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
            // Jurnal otomatis membawa cabang dokumennya (G1b, 10 Desember 2026).
            branchId: $source->branch_id,
        ));
    }

    /**
     * Faktur pra-cutover: jurnal dua baris tanpa baris pajak, pajak hanya pada item dokumen.
     */
    private function embeddedInvoice(string $date, float $tax, ?Branch $branch = null): SalesInvoice {
        $invoice = $this->salesDocument($date, [[$this->ppn, $tax * 100 / 12, $tax]], ['branch_id' => ($branch ?? $this->branch)->id]);
        $this->itemsWithTax($invoice, $tax);
        $this->postLines($invoice, $date, [[$this->receivable, 'D', 1_000_000 + $tax, null, true], [$this->sales, 'C', 1_000_000 + $tax]]);

        return $invoice->fresh();
    }

    /**
     * Item faktur penjualan dengan pajak tersimpan (untuk blok "tidak terpisah", yang membaca `tax_amount` item).
     */
    private function itemsWithTax(SalesInvoice $invoice, float $tax): void {
        SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'quantity' => 1, 'price' => 1_000_000]);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $invoice->id)->update(['tax_amount' => $tax]);
    }
}
