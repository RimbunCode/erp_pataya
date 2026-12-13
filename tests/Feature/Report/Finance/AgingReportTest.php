<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Helpdesk\Ticket;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\User\Role;
use App\Services\Core\Approval\ApprovalService;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Report\Finance\AgingBuckets;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 7.1-7.3 (Requirement 7, 9, dan 11): umur piutang/utang. P-6 (total umur = akun kontrol), batas
 * kelompok per hari, jatuh tempo dari termin, tanggal lampau, valas, uang muka dan kredit retur, izin, dan P-10
 * (pembatasan cabang).
 */
class AgingReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class, GeneralLedger::class];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();
    }

    public function test_p6_the_aging_total_equals_the_receivable_control_account(): void {
        $invoice = $this->invoice(1000, '2026-10-01', [['2026-10-15', 1000]]);
        $this->receive($invoice, 400, '2026-11-10');
        $this->invoice(500, '2026-11-25', [['2026-12-20', 500]]);
        $this->advance(150, '2026-11-20');
        $this->invoice(80, '2026-11-22', returnAgainst: $invoice);
        // Utang tidak boleh ikut ke sisi piutang.
        $this->bill(700, '2026-11-01');

        $props = $this->aging();

        $this->assertSame(
            ['not_due' => '500.0000', 'bucket_1' => '0.0000', 'bucket_2' => '600.0000', 'bucket_3' => '0.0000', 'bucket_over' => '0.0000', 'advance' => '150.0000', 'credit' => '80.0000', 'revaluation' => '0.0000', 'total' => '870.0000'],
            $props['totals'],
        );
        $this->assertSame(['gl' => '870.0000', 'aging' => '870.0000', 'difference' => '0.0000', 'components' => []], $props['reconciliation']);
        $this->assertSame('ok', $props['checks'][0]['status']);
        $this->assertSame('aging_control', $props['checks'][0]['key']);
        $this->assertSame(['Andalas'], array_column($props['rows'], 'name'));
        $this->assertStringContainsString('customer-statement', $props['rows'][0]['url']);
        $this->assertStringContainsString("party_id={$this->customerId}", $props['rows'][0]['url']);
        $this->assertStringContainsString('date_to=2026-12-01', $props['rows'][0]['url']);

        $payable = $this->aging(route: 'reports.payableAging');
        $this->assertSame('700.0000', $payable['totals']['total']);
        $this->assertSame('700.0000', $payable['reconciliation']['gl']);
        $this->assertSame('ok', $payable['checks'][0]['status']);
        $this->assertSame(['Bahari'], array_column($payable['rows'], 'name'));
    }

    /**
     * @return array<string, array{0: int, 1: string}> hari lewat jatuh tempo, kolom
     */
    public static function boundaries(): array {
        return [
            'sebelum jatuh tempo' => [-1, 'not_due'],
            'hari jatuh tempo'    => [0, 'not_due'],
            'lewat 1'             => [1, 'bucket_1'],
            'lewat 30'            => [30, 'bucket_1'],
            'lewat 31'            => [31, 'bucket_2'],
            'lewat 60'            => [60, 'bucket_2'],
            'lewat 61'            => [61, 'bucket_3'],
            'lewat 90'            => [90, 'bucket_3'],
            'lewat 91'            => [91, 'bucket_over'],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_bucket_boundaries_are_counted_per_day(int $days, string $column): void {
        $due = CarbonImmutable::parse('2026-12-01')->subDays($days)->toDateString();
        $this->invoice(100, '2026-08-01', [[$due, 100]]);

        $totals = $this->aging()['totals'];

        $this->assertSame('100.0000', $totals[$column]);
        $this->assertSame('100.0000', $totals['total']);
    }

    public function test_the_due_date_is_the_company_calendar_day_of_the_term(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        // 30 November 18.00 UTC sudah 1 Desember di Jakarta: pada 1 Desember belum lewat jatuh tempo.
        $this->invoice(100, '2026-11-01', [['2026-11-30 18:00:00', 100]]);

        $this->assertSame('100.0000', $this->aging(['as_of' => '2026-12-01'])['totals']['not_due']);
        $this->assertSame('100.0000', $this->aging(['as_of' => '2026-12-02'])['totals']['bucket_1']);
    }

    public function test_an_invoice_without_terms_falls_due_on_its_date(): void {
        $this->invoice(100, '2026-11-01');

        $this->assertSame('100.0000', $this->aging()['totals']['bucket_1']);
        $this->assertSame('100.0000', $this->aging(['as_of' => '2026-11-01'])['totals']['not_due']);
    }

    /**
     * U-5-29 (Fase 5, Task 13): termin otomatis saat pengajuan jatuh tempo 30 hari sesudah tanggal faktur, bukan sesudah
     * waktu pengajuan; faktur 1 Oktober yang diajukan 1 Desember sudah lewat 31 hari pada 1 Desember. Persetujuan
     * ditiadakan (jurnal faktur sudah dibuat helper), jadi yang diuji hanya jadwal yang dibuat `submit`.
     */
    public function test_an_invoice_submitted_without_terms_ages_from_thirty_days_after_its_own_date(): void {
        $this->mock(ApprovalService::class, fn ($mock) => $mock->shouldReceive('check')->twice()->andReturn(null));
        $past   = $this->invoice(100, '2026-10-01');
        $recent = $this->invoice(40, '2026-11-15');
        // Submit hanya untuk draft (keputusan 13 Desember 2026): fixture helper berstatus terposting, jadi dikembalikan ke draft.
        DB::table('sales_invoices')->whereIn('id', [$past->id, $recent->id])->update(['status' => json_encode([FormStatus::DRAFT->value])]);
        $past   = $past->fresh();
        $recent = $recent->fresh();
        app(SalesInvoiceService::class)->submit($past);
        app(SalesInvoiceService::class)->submit($recent);

        $totals = $this->aging(['as_of' => '2026-12-01'])['totals'];

        $this->assertSame('100.0000', $totals['bucket_2'], '31 hari lewat jatuh tempo 31 Oktober.');
        $this->assertSame('40.0000', $totals['not_due'], 'Jatuh tempo 15 Desember belum lewat.');
        $this->assertSame('0.0000', $totals['bucket_1']);
    }

    public function test_a_bill_submitted_without_terms_ages_from_thirty_days_after_its_own_date(): void {
        $this->mock(ApprovalService::class, fn ($mock) => $mock->shouldReceive('check')->once()->andReturn(null));
        $bill = $this->bill(70, '2026-10-01');
        DB::table('purchase_invoices')->where('id', $bill->id)->update(['status' => json_encode([FormStatus::DRAFT->value])]);
        app(PurchaseInvoiceService::class)->submit($bill->fresh());

        $totals = $this->aging(['as_of' => '2026-12-01'], 'reports.payableAging')['totals'];

        $this->assertSame('70.0000', $totals['bucket_2']);
        $this->assertSame('0.0000', $totals['not_due']);
    }

    public function test_settlements_fill_the_oldest_term_first_also_for_a_past_date(): void {
        $invoice = $this->invoice(900, '2026-08-01', [['2026-08-10', 300], ['2026-10-20', 300], ['2026-12-15', 300]]);
        $payment = $this->receive($invoice, 400, '2026-11-10');

        $today = $this->aging()['totals'];
        $this->assertSame(['0.0000', '200.0000', '300.0000'], [$today['bucket_over'], $today['bucket_2'], $today['not_due']]);

        // Sebelum pembayaran: ketiga termin masih utuh walau kolom termin hari ini sudah terisi.
        $before = $this->aging(['as_of' => '2026-11-09'])['totals'];
        $this->assertSame(['300.0000', '300.0000', '300.0000'], [$before['bucket_over'], $before['bucket_1'], $before['not_due']]);

        app(PaymentAllocationService::class)->reverse($payment->fresh(), CarbonImmutable::parse('2026-11-25', 'UTC'));
        $this->assertSame('500.0000', $this->aging(['as_of' => '2026-11-24'])['totals']['total']);
    }

    public function test_terms_that_do_not_add_up_to_the_invoice_still_total_the_outstanding_amount(): void {
        $this->invoice(100, '2026-11-01', [['2026-10-01', 33.333333], ['2026-11-15', 33.333333], ['2026-12-15', 33.333333]]);
        $this->invoice(50, '2026-11-01', [['2026-10-01', 40], ['2026-12-15', 40]]);

        $totals = $this->aging()['totals'];

        $this->assertSame('150.0000', $totals['total']);
        $this->assertSame('150.0000', $this->aging()['reconciliation']['gl']);
        // Faktur pertama: kurang 0,0001 (sisa pembulatan, U-5-36) masuk termin terakhir. Faktur kedua: kelebihan 30
        // dipangkas dari termin terakhir (belum jatuh tempo tinggal 10, termin Oktober utuh 40).
        $this->assertSame(['73.3333', '33.3333', '43.3334'], [$totals['bucket_3'], $totals['bucket_1'], $totals['not_due']]);
    }

    /**
     * @return array<string, array{0: float, 1: bool}> kekurangan jumlah termin, dan apakah ia masuk termin terakhir
     */
    public static function shortfalls(): array {
        return [
            'seperumpama sen'         => [0.0001, true],
            'setengah sen'            => [0.005, true],
            'tepat di bawah satu sen' => [0.0099, true],
            'tepat satu sen'          => [0.01, false],
            'dua sen'                 => [0.02, false],
        ];
    }

    #[DataProvider('shortfalls')]
    public function test_a_term_shortfall_below_one_cent_joins_the_last_term(float $shortfall, bool $rounding): void {
        // Faktur 1 September (91 hari) dengan termin 50 (20 Oktober, lewat 42 hari) dan 50 dikurangi kekurangan (15 Desember).
        $this->invoice(100, '2026-09-01', [['2026-10-20', 50], ['2026-12-15', 50 - $shortfall]]);

        $totals = $this->aging()['totals'];

        $this->assertSame('100.0000', $totals['total']);
        $this->assertSame('50.0000', $totals['bucket_2']);
        // Sisa pembulatan masuk termin terakhir (belum jatuh tempo); kekurangan sen penuh jatuh tempo pada tanggal faktur.
        $this->assertSame($rounding ? ['0.0000', '50.0000'] : [number_format($shortfall, 4, '.', ''), number_format(50 - $shortfall, 4, '.', '')], [$totals['bucket_over'], $totals['not_due']]);
    }

    #[DataProvider('shortfalls')]
    public function test_a_term_shortfall_is_judged_by_what_is_left_after_a_partial_payment(float $shortfall, bool $rounding): void {
        $invoice = $this->invoice(100, '2026-09-01', [['2026-10-20', 50], ['2026-12-15', 50 - $shortfall]]);
        // Pembayaran 60: termin pertama lunas dan 10 dari termin kedua; kekurangan tidak tersentuh.
        $this->receive($invoice, 60, '2026-11-05');

        $totals = $this->aging()['totals'];

        $this->assertSame('40.0000', $totals['total']);
        $this->assertSame($rounding ? ['0.0000', '40.0000'] : [number_format($shortfall, 4, '.', ''), number_format(40 - $shortfall, 4, '.', '')], [$totals['bucket_over'], $totals['not_due']]);

        // Pembayaran 39,99 melunasi semua termin (49,99 atau kurang); yang tersisa 0,01 itu seluruhnya dari sisa pembulatan
        // atau dari kekurangan menurut besarnya.
        $this->receive($invoice->fresh(), 39.99, '2026-11-20');
        $left = $this->aging()['totals'];
        $this->assertSame('0.0100', $left['total']);
        $this->assertSame($rounding ? ['0.0000', '0.0100'] : ['0.0100', '0.0000'], [$left['bucket_over'], $left['not_due']]);
    }

    public function test_excess_terms_are_cut_from_the_last_term_while_partly_paid(): void {
        $invoice = $this->invoice(100, '2026-08-01', [['2026-08-10', 60], ['2026-10-20', 30], ['2026-12-15', 30]]);
        $this->receive($invoice, 70, '2026-11-10');
        $buckets = fn (array $totals): array => [$totals['bucket_over'], $totals['bucket_2'], $totals['bucket_1'], $totals['not_due'], $totals['total']];

        // Termin pertama lunas, termin kedua tersisa 20, termin terakhir 30 dipangkas kelebihan 20.
        $this->assertSame(['0.0000', '20.0000', '0.0000', '10.0000', '30.0000'], $buckets($this->aging()['totals']));

        // Kelebihan melebihi termin terakhir: pemangkasan mundur ke termin sebelumnya.
        $this->terms($invoice, [['2026-08-10', 80], ['2026-10-20', 40], ['2026-12-15', 30]]);
        $this->assertSame(['10.0000', '20.0000', '0.0000', '0.0000', '30.0000'], $buckets($this->aging()['totals']));
    }

    public function test_the_part_without_a_term_falls_due_on_the_invoice_date_while_partly_paid(): void {
        // 100 dengan termin 30 + 50: 20 tidak bertermin, jatuh tempo pada tanggal faktur (1 September, lewat 91 hari).
        $invoice = $this->invoice(100, '2026-09-01', [['2026-10-20', 30], ['2026-12-15', 50]]);
        $this->receive($invoice, 45, '2026-11-05');
        $buckets = fn (array $totals): array => [$totals['bucket_over'], $totals['bucket_3'], $totals['bucket_2'], $totals['not_due'], $totals['total']];

        // Pembayaran mengisi termin tersimpan dulu: termin pertama lunas, termin kedua tersisa 35.
        $this->assertSame(['20.0000', '0.0000', '0.0000', '35.0000', '55.0000'], $buckets($this->aging()['totals']));
        $this->assertSame(['0.0000', '20.0000', '0.0000', '35.0000', '55.0000'], $buckets($this->aging(['as_of' => '2026-11-10'])['totals']));

        // Sesudah semua termin penuh, pembayaran berikutnya baru mengurangi bagian tak bertermin.
        $this->receive($invoice->fresh(), 45, '2026-11-20');
        $this->assertSame(['10.0000', '0.0000', '0.0000', '0.0000', '10.0000'], $buckets($this->aging()['totals']));
    }

    public function test_a_past_date_warns_that_terms_are_read_as_they_are_now(): void {
        $this->assertContains('aging_terms_current', array_column($this->aging(['as_of' => '2026-11-30'])['notices'], 'key'));
        $this->assertNotContains('aging_terms_current', array_column($this->aging()['notices'], 'key'));
        $this->assertNotContains('aging_terms_current', array_column($this->aging(['as_of' => '2026-12-31'])['notices'], 'key'));
        $csv = $this->actingWithAccess(self::GRANTS)->downloadCsv('receivable_aging', ['as_of' => '2026-11-30', 'fiscal_period_id' => '', 'branch_id' => '']);
        $this->assertStringContainsString(__('report.finance.notice.aging_terms_current'), $this->csvText($csv));
    }

    public function test_the_bucket_limits_come_from_the_finance_setting(): void {
        $this->invoice(100, '2026-11-21');
        app(SettingsService::class)->update(FinanceSetting::class, ['aging_buckets' => [7, 14, 21]]);

        $props = $this->aging();

        $this->assertSame('100.0000', $props['totals']['bucket_2']);
        $this->assertSame(
            ['Belum Jatuh Tempo', '1–7 Hari', '8–14 Hari', '15–21 Hari', '> 21 Hari'],
            \array_slice(array_column($props['bucketColumns'], 'label'), 0, 5),
        );
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidBuckets(): array {
        return [
            'dua batas'     => [[30, 60]],
            'tidak naik'    => [[30, 30, 90]],
            'nol'           => [[0, 60, 90]],
            'terlalu besar' => [[30, 60, 3651]],
            'desimal'       => [[30.5, 60, 90]],
            'bukan array'   => ['30,60,90'],
            'berkunci'      => [['a' => 30, 'b' => 60, 'c' => 90]],
        ];
    }

    #[DataProvider('invalidBuckets')]
    public function test_invalid_bucket_limits_are_rejected(mixed $limits): void {
        try {
            app(SettingsService::class)->update(FinanceSetting::class, ['aging_buckets' => $limits]);
            $this->fail('Batas umur tidak sah harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('aging_buckets', $e->errors());
        }

        $this->assertSame(AgingBuckets::DEFAULT, (new AgingBuckets(FinanceSetting::current()->refresh()->aging_buckets ?? AgingBuckets::DEFAULT))->limits);
    }

    public function test_an_empty_stored_setting_uses_the_default_limits(): void {
        app(SettingsService::class)->update(FinanceSetting::class, ['aging_buckets' => null]);
        $this->invoice(100, '2026-10-20');

        $this->assertSame('100.0000', $this->aging()['totals']['bucket_2']);
    }

    public function test_foreign_documents_show_the_original_amount_and_the_base_value(): void {
        $this->invoice(100, '2026-11-01', [['2026-10-01', 40], ['2026-12-20', 60]], ['currency_code' => 'USD', 'exchange_rate' => 15000], baseAmount: 1500000);
        $this->invoice(2000, '2026-11-01');

        $props = $this->aging();

        $this->assertSame('1502000.0000', $props['totals']['total']);
        $this->assertCount(1, $props['currencyTotals']);
        $usd = $props['currencyTotals'][0];
        $this->assertSame('USD', $usd['code']);
        $this->assertSame(['40.0000', '60.0000', '100.0000'], [$usd['original']['bucket_3'], $usd['original']['not_due'], $usd['original']['total']]);
        $this->assertSame(['600000.0000', '900000.0000', '1500000.0000'], [$usd['base']['bucket_3'], $usd['base']['not_due'], $usd['base']['total']]);
        $this->assertSame($usd, $props['rows'][0]['currencies'][0]);
        $this->assertSame('ok', $props['checks'][0]['status']);
    }

    public function test_a_difference_with_the_control_account_is_shown_with_its_breakdown(): void {
        $this->invoice(1000, '2026-11-01');
        $this->book(null, $this->receivable, 50, [Customer::class, $this->customerId], '2026-11-02'); // Journal Voucher berpihak
        $this->book(null, $this->receivable, 20, null, '2026-11-03'); // tanpa pihak
        $this->book(null, $this->receivable, 7, [Supplier::class, $this->supplierId], '2026-11-04'); // pihak jenis lain
        // Tagihan pelanggan pada akun kontrol sisi lain.
        $this->book(null, $this->payable, 3, [Customer::class, $this->customerId], '2026-11-06');

        $props = $this->aging();

        $this->assertSame('1000.0000', $props['totals']['total']);
        $this->assertSame('1077.0000', $props['reconciliation']['gl']);
        $this->assertSame('77.0000', $props['reconciliation']['difference']);
        $this->assertSame(
            ['unassigned' => '20.0000', 'outside' => '50.0000', 'other_party' => '7.0000'],
            array_column($props['reconciliation']['components'], 'amount', 'key'),
        );
        $this->assertSame('failed', $props['checks'][0]['status']);
        $this->assertSame(['1077.0000', '1000.0000'], [$props['checks'][0]['expected'], $props['checks'][0]['actual']]);
        $this->assertStringContainsString('tanpa pihak', $props['checks'][0]['detail']);
        $this->assertSame('77.0000', collect($props['kpi'])->firstWhere('key', 'difference')['value']);
    }

    public function test_what_cannot_be_explained_is_never_hidden(): void {
        // Invoice yang buku besarnya masih bersaldo tetapi tidak lagi terbuka menurut dokumennya.
        $stale = $this->invoice(100, '2026-11-01');
        DB::table('sales_invoices')->where('id', $stale->id)->update(['amount' => 0]);
        // Tagihan pelanggan yang dibukukan pada akun kontrol sisi utang.
        $elsewhere = $this->makeUnpaidSalesInvoice(40);
        DB::table('sales_invoices')->where('id', $elsewhere->id)->update(['customer_id' => $this->customerId, 'date' => '2026-11-02 08:00:00']);
        $this->book($elsewhere, $this->payable, 40, [Customer::class, $this->customerId], '2026-11-02');

        $props = $this->aging();

        $this->assertSame('40.0000', $props['totals']['total']);
        $this->assertSame(['other_account' => '-40.0000', 'unexplained' => '100.0000'], array_column($props['reconciliation']['components'], 'amount', 'key'));
        $this->assertSame('60.0000', $props['reconciliation']['difference']);
        $this->assertSame('failed', $props['checks'][0]['status']);
    }

    public function test_a_difference_below_one_minor_unit_passes(): void {
        $this->invoice(100, '2026-11-01');
        // Pecahan di bawah satuan terkecil tidak dapat diposting, jadi disisipkan langsung ke barisnya.
        $this->book(null, $this->receivable, 1, null, '2026-11-02');
        $line = DB::table('general_ledgers')->where('account_id', $this->receivable->id)->whereNull('partyable_id');
        $line->update(['debit' => 0.001]);

        $this->assertSame('ok', $this->aging()['checks'][0]['status']);

        // Tepat satu satuan terkecil sudah dianggap berbeda.
        $line->update(['debit' => 0.01]);
        $this->assertSame('failed', $this->aging()['checks'][0]['status']);
    }

    public function test_a_failed_check_can_be_reported_only_with_the_permission_of_that_side(): void {
        $payload = ['report' => 'receivable_aging', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'aging_control', 'url' => 'http://localhost/reports/receivable-aging'];

        $this->actingWithAccess([PurchaseInvoice::class, GeneralLedger::class])->post(route('reports.issues.store'), $payload, ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_a_failed_check_can_be_reported_with_the_permission_of_that_side(): void {
        FormatingSeries::firstOrCreate(['model' => Ticket::class], ['name' => 'Ticket', 'format' => '#@[yy]/@[iiii]', 'logs' => ['iy' => []]]);
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        Notification::fake();
        $payload = ['report' => 'receivable_aging', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'aging_control', 'url' => 'http://localhost/reports/receivable-aging'];

        $this->actingWithAccess([SalesInvoice::class, GeneralLedger::class])->post(route('reports.issues.store'), $payload, ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_data_without_allocations_is_flagged_and_still_totals_the_control_account(): void {
        $invoice = $this->invoice(1000, '2026-10-01');
        $payment = $this->makePaymentEntry($invoice, 400, $this->receivable, $this->cash, [
            'partyable_id' => $this->customerId, 'status' => [FormStatus::PAID], 'date' => CarbonImmutable::parse('2026-11-10 08:00:00', 'UTC'),
        ]);
        $this->book($payment, $this->receivable, -400, [Customer::class, $this->customerId], '2026-11-10');
        $return = $this->invoice(100, '2026-11-12', returnAgainst: $invoice, extra: ['status' => json_encode([FormStatus::RETURNED->value])]);

        $props = $this->aging();

        $this->assertSame(['1000.0000', '400.0000', '100.0000', '500.0000'], [$props['totals']['bucket_3'], $props['totals']['advance'], $props['totals']['credit'], $props['totals']['total']]);
        $this->assertSame('ok', $props['checks'][0]['status']);
        $notices = array_column($props['notices'], 'message', 'key');
        $this->assertStringContainsString('1 pembayaran lama', $notices['legacy_payments']);
        $this->assertStringContainsString('backfill-allocations', $notices['legacy_payments']);
        $this->assertStringContainsString('1 retur', $notices['returns_without_credit']);
        // Sebelum tanggal pembayaran dan retur, tidak ada yang bergantung pada backfill.
        $this->assertSame([], array_intersect(['legacy_payments', 'returns_without_credit'], array_column($this->aging(['as_of' => '2026-11-01'])['notices'], 'key')));
        // Sisi utang tidak ikut diperingatkan.
        $this->assertSame([], array_intersect(['legacy_payments', 'returns_without_credit'], array_column($this->aging(route: 'reports.payableAging')['notices'], 'key')));
        $this->assertNotNull($return);
    }

    public function test_a_branch_report_only_counts_documents_of_that_branch(): void {
        $north = $this->invoice(100, '2026-11-01', extra: ['branch_id' => $this->north->id]);
        $this->invoice(200, '2026-11-01', extra: ['branch_id' => $this->south->id], customerId: $this->namedCustomer('Selatan Jaya'));
        $this->invoice(400, '2026-11-01', extra: ['branch_id' => null], customerId: $this->namedCustomer('Tanpa Cabang'));
        // Pembayaran dari cabang lain tetap mengurangi faktur cabang ini.
        $this->receive($north, 30, '2026-11-10', $this->south->id);

        $all = $this->aging();
        $this->assertSame('670.0000', $all['totals']['total']);

        foreach ([
            'pengguna terbatas, cabang lain diminta' => [$this->north, [$this->north], ['branch_id' => $this->south->id]],
            'pengguna cabang utama memilih cabang'   => [$this->north, null, ['branch_id' => $this->south->id]],
            'filter cabang'                          => [null, null, ['branch_id' => $this->north->id]],
        ] as $case => [$current, $branches, $query]) {
            $props = $this->aging($query, current: $current, branches: $branches);

            $this->assertSame('70.0000', $props['totals']['total'], $case);
            $this->assertSame(['Andalas'], array_column($props['rows'], 'name'), $case);
            $this->assertNull($props['reconciliation'], $case);
            $this->assertSame('skipped', $props['checks'][0]['status'], $case);
            $this->assertNull($props['checks'][0]['expected'], $case);
            $this->assertContains('aging_branch', array_column($props['notices'], 'key'), $case);
            $this->assertNotContains('gl', array_column($props['kpi'], 'key'), $case);
        }

        $restricted = $this->actingWithAccess(self::GRANTS, $this->north, [$this->north]);
        $csv        = $restricted->downloadCsv('receivable_aging', ['branch_id' => $this->south->id]);
        $this->assertStringContainsString('Andalas', $csv);
        $this->assertStringNotContainsString('Selatan Jaya', $csv);
        $this->assertStringNotContainsString('Tanpa Cabang', $csv);
        $this->assertStringContainsString(__('report.finance.notice.aging_branch'), $this->csvText($csv));
    }

    public function test_access_follows_the_invoice_permission_of_each_side(): void {
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.receivableAging'))->assertOk();
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.payableAging'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.export', ['report' => 'payable_aging', 'format' => 'csv']))->assertForbidden();
        $this->actingWithAccess([PurchaseInvoice::class])->get(route('reports.payableAging'))->assertOk();
        $this->actingWithAccess([PurchaseInvoice::class])->get(route('reports.receivableAging'))->assertForbidden();
        $this->actingWithAccess([GeneralLedger::class, Customer::class])->get(route('reports.receivableAging'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class => [true]])->get(route('reports.receivableAging'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class => [true]])->get(route('reports.export', ['report' => 'receivable_aging', 'format' => 'pdf']))->assertForbidden();
        // Cabang aktif yang bukan milik pengguna non-utama, dan pengguna tanpa cabang.
        $this->actingWithAccess([SalesInvoice::class], $this->south, [$this->north])->get(route('reports.receivableAging'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class], null, [])->get(route('reports.receivableAging'))->assertForbidden();
    }

    public function test_party_names_need_the_party_permission(): void {
        $this->invoice(100, '2026-11-01');

        $props = $this->aging(grants: [SalesInvoice::class]);
        $this->assertNull($props['rows'][0]['name']);
        $this->assertSame($this->customerId, $props['rows'][0]['partyId']);

        $csv = $this->actingWithAccess([SalesInvoice::class])->downloadCsv('receivable_aging');
        $this->assertStringNotContainsString('Andalas', $csv);
        $this->assertStringContainsString($this->customerId, $csv);
    }

    public function test_parties_are_paged_and_totals_cover_every_party(): void {
        for ($i = 1; $i <= 52; $i++) {
            $this->invoice(10, '2026-11-01', customerId: $this->namedCustomer(sprintf('P%02d', $i)));
        }

        $first  = $this->aging();
        $second = $this->aging(['page' => 2]);

        $this->assertSame([52, 50, 2], [$first['total'], \count($first['rows']), \count($second['rows'])]);
        $this->assertSame(['P51', 'P52'], array_column($second['rows'], 'name'));
        $this->assertSame('520.0000', $first['totals']['total']);
        $this->assertSame('520.0000', $second['totals']['total']);
        $this->assertSame(52 + 1, \count($this->tableRows($this->actingWithAccess(self::GRANTS)->downloadCsv('receivable_aging'))));
    }

    public function test_the_export_carries_the_columns_notes_and_neutralises_formulas(): void {
        $this->invoice(100, '2026-11-01', extra: ['currency_code' => 'USD', 'exchange_rate' => 15000], customerId: $this->namedCustomer('=HYPERLINK("x")'), baseAmount: 1500000);
        $this->book(null, $this->receivable, 20, null, '2026-11-03');

        $csv  = $this->actingWithAccess(self::GRANTS)->downloadCsv('receivable_aging');
        $rows = $this->tableRows($csv);

        $this->assertSame(['Pihak', 'Mata Uang', 'Tampilan', 'Belum Jatuh Tempo', '1–30 Hari', '31–60 Hari', '61–90 Hari', '> 90 Hari', 'Uang Muka', 'Kredit Terbuka', 'Penyesuaian Revaluasi', 'Neto'], $this->header($csv));
        $this->assertSame(['\'=HYPERLINK("x")', 'IDR', 'Nilai dasar'], \array_slice($rows[0], 0, 3));
        $this->assertSame(['USD', 'Mata uang asli', '100.00'], [$rows[1][1], $rows[1][2], $rows[1][11]]);
        $this->assertSame(['USD', 'Nilai dasar', '1500000.00'], [$rows[2][1], $rows[2][2], $rows[2][11]]);
        $this->assertSame('Total', $rows[3][0]);
        $this->assertStringContainsString('tanpa pihak', $this->csvText($csv));

        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $this->actingWithAccess(self::GRANTS)->get(route('reports.export', ['report' => 'receivable_aging', 'format' => 'pdf']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('tanpa pihak', implode(' ', $data['notes']));
    }

    public function test_invalid_filters_are_rejected(): void {
        $period = DB::table('fiscal_periods')->value('id');
        foreach ([
            ['as_of' => '2026-12-01', 'fiscal_period_id' => $period],
            ['as_of'     => '01-12-2026'],
            ['currency'  => 'USD'],
            ['as_of'     => ['x']],
            ['branch_id' => ['x']],
        ] as $query) {
            $this->actingWithAccess(self::GRANTS)->get(route('reports.receivableAging', $query))->assertSessionHasErrors();
        }

        // Filter yang ditolak tidak disimpan.
        $this->actingWithAccess(self::GRANTS)->get(route('reports.receivableAging'))->assertOk();
        // Nilai halaman berbentuk array tidak membuat galat.
        $this->actingWithAccess(self::GRANTS)->get(route('reports.receivableAging', ['page' => ['x']]))->assertOk();
    }

    public function test_a_fiscal_period_reports_as_of_its_last_day(): void {
        $this->invoice(100, '2026-11-01');
        $october = DB::table('fiscal_periods')->whereDate('start_date', '2026-10-01')->value('id');

        $props = $this->aging(['fiscal_period_id' => $october]);

        $this->assertSame('2026-10-31', $props['asOf']);
        $this->assertSame(0, $props['total']);
    }

    public function test_pending_postings_are_reported(): void {
        DB::table('gl_posting_statuses')->insert([
            'id'               => (string) Str::ulid(), 'referenceable_type' => SalesInvoice::class,
            'referenceable_id' => (string) Str::ulid(), 'status' => FormStatus::PENDING->value,
            'created_at'       => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);

        $this->assertContains('posting_lag', array_column($this->aging()['notices'], 'key'));
    }

    public function test_the_page_does_not_offer_a_legacy_journal_option(): void {
        $keys = array_column($this->aging()['filterFields'], 'key');

        $this->assertSame(['fiscal_period_id', 'as_of', 'branch_id'], $keys);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<class-string>  $grants
     * @param  list<Branch>|null  $branches
     * @return array<string, mixed>
     */
    private function aging(array $query = [], string $route = 'reports.receivableAging', array $grants = self::GRANTS, ?Branch $current = null, ?array $branches = null): array {
        // Filter tersimpan di sesi: setiap pemanggilan menyatakan seluruhnya.
        $query += ['as_of' => '', 'fiscal_period_id' => '', 'branch_id' => ''];

        return $this->actingWithAccess($grants, $current, $branches)->reportProps($route, $query);
    }

    private function csvText(string $csv): string {
        return implode("\n", array_map(fn (array $row) => implode(',', $row), $this->csvRows($csv)));
    }

    /**
     * @return list<string>
     */
    private function header(string $csv): array {
        return collect($this->csvRows($csv))->first(fn (array $row) => ($row[0] ?? null) === 'Pihak');
    }

    /**
     * @return list<list<string>> baris sesudah judul kolom
     */
    private function tableRows(string $csv): array {
        $rows  = $this->csvRows($csv);
        $index = collect($rows)->search(fn (array $row) => ($row[0] ?? null) === 'Pihak');

        return \array_slice($rows, $index + 1);
    }
}
