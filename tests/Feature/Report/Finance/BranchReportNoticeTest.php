<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalBranchBackfillService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use App\Services\Report\Finance\FinanceReportNotices;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Peringatan cakupan laporan keuangan per cabang (Finance G1b, Task 7.1, 7.2, dan 7.4; keputusan pemilik produk 10
 * Desember 2026, U-G1b-13). Sejak G1b peringatan `branch_incomplete` bersyarat: muncul hanya bila pada rentang ada jurnal
 * otomatis tanpa cabang, dengan jumlahnya. Kebenaran bahwa jurnal otomatis baru membawa cabang diuji `AutomaticJournalBranchTest`.
 */
class BranchReportNoticeTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const RANGE = ['date_from' => '2026-01-01', 'date_to' => '2026-03-31'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpLedgerReports();
        $this->withoutVite();
        foreach ([SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, PaymentSchedule::class] as $model) {
            $model::initPermissions();
        }
        // Jurnal bercabang yang lengkap: tidak membuat peringatan.
        $this->postEntry('1100', '4100', 100, '2026-02-01 05:00:00', $this->north->id);
    }

    /**
     * @return array<string, array{0: string, 1: string}> rute halaman, kunci ekspor
     */
    public static function reports(): array {
        return [
            'Neraca Saldo' => ['reports.trialBalance', 'trial_balance'],
            'Buku Besar'   => ['reports.generalLedger', 'general_ledger'],
            'Laba Rugi'    => ['reports.incomeStatement', 'income_statement'],
            'Neraca'       => ['reports.balanceSheet', 'balance_sheet'],
            'Arus Kas'     => ['reports.cashFlow', 'cash_flow'],
        ];
    }

    /**
     * Jurnal tanpa cabang pada semua barisnya. `$type` null = jurnal manual tanpa sumber.
     */
    private function postWithoutBranch(string $date, ?string $type = SalesInvoice::class, bool $revaluation = false, bool $closing = false, ?string $id = null): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->coa['1100']->id, debit: 50),
                new JournalLineDraft($this->coa['4100']->id, credit: 50),
            ],
            branchId: null,
            sourceType: $type,
            sourceId: $type === null ? null : ($id ?? (string) Str::ulid()),
            isRevaluation: $revaluation,
            isClosing: $closing,
        ));
    }

    /**
     * @return array<string, string>
     */
    private function query(string $export): array {
        return match ($export) {
            'balance_sheet'                 => ['as_of' => '2026-03-31', 'compare_as_of' => ''],
            'income_statement', 'cash_flow' => self::RANGE + ['compare_from' => '', 'compare_to' => ''],
            default                         => self::RANGE,
        };
    }

    /**
     * @return array<string, string> pesan menurut kunci
     */
    private function notices(string $route, string $export, string $branch): array {
        return array_column($this->actingWithAccess()->reportProps($route, $this->query($export) + ['branch_id' => $branch])['notices'], 'message', 'key');
    }

    // ---------------------------------------------------------------- 7.1: peringatan bersyarat

    #[DataProvider('reports')]
    public function test_a_branch_report_without_unassigned_automatic_journals_has_no_incomplete_warning(string $route, string $export): void {
        $notices = $this->notices($route, $export, $this->north->id);

        $this->assertArrayNotHasKey('branch_incomplete', $notices);
        $this->assertArrayNotHasKey('branch_revaluation', $notices);
        $this->assertArrayNotHasKey('branch_cross_allocation', $notices);
    }

    #[DataProvider('reports')]
    public function test_a_branch_report_warns_with_the_journal_count_on_the_page_and_in_the_pdf(string $route, string $export): void {
        $this->postWithoutBranch('2026-02-02 05:00:00');
        $this->postWithoutBranch('2026-02-03 05:00:00', Journal::class);
        // Di luar rentang dan jurnal yang tidak dihitung.
        $this->postWithoutBranch('2026-04-02 05:00:00');
        $this->postWithoutBranch('2026-02-04 05:00:00', null);
        $this->postWithoutBranch('2026-02-05 05:00:00', (new JournalVoucher)->getMorphClass());
        $this->postWithoutBranch('2026-02-06 05:00:00', SalesInvoice::class, closing: true);
        $warning = __('report.finance.notice.branch_incomplete', ['count' => 2]);
        $this->assertStringContainsString('2 jurnal', $warning);
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        foreach ([[$this->north->id, true], ['', false]] as [$branch, $expected]) {
            $query   = $this->query($export) + ['branch_id' => $branch];
            $notices = $this->notices($route, $export, $branch);
            $this->actingWithAccess()->get(route('reports.export', ['report' => $export, 'format' => 'pdf'] + $query))->assertOk();

            $this->assertSame($expected ? $warning : null, $notices['branch_incomplete'] ?? null);
            $this->assertSame($expected, \in_array($warning, $data['notes'], true));
        }
    }

    public function test_reversed_journals_count_but_voided_and_deleted_lines_do_not(): void {
        $reversed = $this->postWithoutBranch('2026-02-02 05:00:00');
        app(JournalReversalService::class)->reverse($reversed, CarbonImmutable::parse('2026-02-10 05:00:00'));
        $voided = $this->postWithoutBranch('2026-02-03 05:00:00');
        DB::table('journals')->where('id', $voided->id)->update(['status' => 'voided']);
        $deleted = $this->postWithoutBranch('2026-02-04 05:00:00');
        DB::table('general_ledgers')->where('journal_id', $deleted->id)->update(['deleted_at' => now()]);

        // Jurnal asal (reversed) dan pembaliknya (posted) tanpa cabang: dua jurnal.
        $scope = app(FinanceReportNotices::class)->branchScope($this->north->id, new DateRange('2026-01-01', '2026-03-31'));
        $this->assertSame(2, $scope['incomplete']);
        $this->assertFalse($scope['revaluation']);
    }

    public function test_a_journal_with_only_some_lines_unassigned_counts_once(): void {
        $journal = $this->postWithoutBranch('2026-02-02 05:00:00');
        DB::table('general_ledgers')->where('journal_id', $journal->id)->where('line_no', 1)->update(['branch_id' => $this->north->id]);

        $scope = app(FinanceReportNotices::class)->branchScope($this->north->id, new DateRange('2026-01-01', '2026-03-31'));
        $this->assertSame(1, $scope['incomplete']);
    }

    /** Baris kas/bank revaluasi memang tanpa cabang: tidak dihitung, tetapi disebut sebagai keterangan tetap. */
    public function test_revaluation_lines_are_a_fixed_note_not_part_of_the_count(): void {
        // Jurnal revaluasi sungguhan bersumber `FxRevaluation` (bukan tanpa sumber): pengecualian `is_revaluation` yang menahannya.
        $this->postWithoutBranch('2026-02-02 05:00:00', FxRevaluation::class, revaluation: true);

        $notices = $this->notices('reports.trialBalance', 'trial_balance', $this->north->id);
        $this->assertArrayNotHasKey('branch_incomplete', $notices);
        $this->assertSame(__('report.finance.notice.branch_revaluation'), $notices['branch_revaluation']);
        $this->assertArrayNotHasKey('branch_revaluation', $this->notices('reports.trialBalance', 'trial_balance', ''));

        // Di luar rentang: tanpa keterangan.
        $this->assertArrayNotHasKey('branch_revaluation', array_column($this->actingWithAccess()->reportProps('reports.trialBalance', ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_id' => $this->north->id])['notices'], 'message', 'key'));
    }

    /** Pengguna yang cabang aktifnya bukan cabang utama selalu melihat laporan per cabang. */
    public function test_a_user_limited_to_a_branch_sees_the_warning_without_choosing_a_branch(): void {
        $this->postWithoutBranch('2026-02-02 05:00:00');

        $props = $this->actingWithAccess([GeneralLedger::class], $this->north, [$this->north])->reportProps('reports.trialBalance', self::RANGE);

        $this->assertContains('branch_incomplete', array_column($props['notices'], 'key'));
    }

    /** Hanya CSV Arus Kas yang sudah punya baris keterangan; susunan CSV laporan lain tidak berubah. */
    #[DataProvider('reports')]
    public function test_only_the_cash_flow_csv_carries_the_warning(string $route, string $export): void {
        $this->postWithoutBranch('2026-02-02 05:00:00');
        $this->postWithoutBranch('2026-02-03 05:00:00', FxRevaluation::class, revaluation: true);
        $warning = [__('report.finance.notice.branch_incomplete', ['count' => 1])];
        $branch  = $this->csvRows($this->actingWithAccess()->downloadCsv($export, $this->query($export) + ['branch_id' => $this->north->id]));
        $all     = $this->csvRows($this->actingWithAccess()->downloadCsv($export, $this->query($export) + ['branch_id' => '']));

        $this->assertSame($export === 'cash_flow', \in_array($warning, $branch, true));
        $this->assertSame($export === 'cash_flow', \in_array([__('report.finance.notice.branch_revaluation')], $branch, true));
        $this->assertNotContains($warning, $all);
        // Baris kosong pemisah sesudah keterangan tetap pada tempatnya: filter, (keterangan), kosong.
        if ($export !== 'cash_flow') {
            $this->assertSame([null], $branch[3]);
        }
    }

    public function test_a_clean_branch_cash_flow_csv_has_no_extra_note_rows(): void {
        $branch = $this->csvRows($this->actingWithAccess()->downloadCsv('cash_flow', $this->query('cash_flow') + ['branch_id' => $this->north->id]));
        $notes  = array_filter($branch, fn (array $row): bool => \count($row) === 1 && str_contains((string) $row[0], 'cabang'));

        $this->assertSame([], array_values($notes), 'Tanpa jurnal tanpa cabang, alokasi lintas cabang, atau revaluasi, CSV tidak membawa keterangan cabang.');
    }

    // ---------------------------------------------------------------- 7.4: hilang sesudah backfill, angka gabungan tetap

    public function test_the_warning_disappears_after_the_backfill_and_the_combined_report_does_not_change(): void {
        $invoice = SalesInvoice::create(['date' => now(), 'amount' => 100, 'status' => [FormStatus::UNPAID], 'branch_id' => $this->north->id, 'code' => 'SI-' . Str::upper(Str::random(8))]);
        $this->postWithoutBranch('2026-02-02 05:00:00', SalesInvoice::class, id: (string) $invoice->id);
        $reader       = app(BalanceReader::class);
        $before       = $reader->trialBalance(new DateRange('2026-01-01', '2026-03-31'), null);
        $branchBefore = $reader->trialBalance(new DateRange('2026-01-01', '2026-03-31'), $this->north->id);
        $pagesBefore  = $this->allBranchesPages();

        $this->assertSame(__('report.finance.notice.branch_incomplete', ['count' => 1]), $this->notices('reports.trialBalance', 'trial_balance', $this->north->id)['branch_incomplete']);

        $report = app(JournalBranchBackfillService::class)->run();
        app(SourceBranchRegistry::class)->flush();

        $this->assertSame(1, $report['filled_journals']);
        $this->assertArrayNotHasKey('branch_incomplete', $this->notices('reports.trialBalance', 'trial_balance', $this->north->id));
        $this->assertSame($before, $reader->trialBalance(new DateRange('2026-01-01', '2026-03-31'), null), 'Laporan semua cabang identik sebelum dan sesudah backfill.');
        $this->assertNotSame($branchBefore, $reader->trialBalance(new DateRange('2026-01-01', '2026-03-31'), $this->north->id), 'Laporan cabang kini memuat jurnal itu.');
        $this->assertEquals($pagesBefore, $this->allBranchesPages(), 'Laporan semua cabang (Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, Umur, Rekap Pajak) identik sebelum dan sesudah backfill (selain peringatan).');
    }

    /**
     * Isi laporan keuangan semua cabang tanpa peringatan (peringatan memang berubah sesudah backfill).
     *
     * @return array<string, mixed>
     */
    private function allBranchesPages(): array {
        $pages = [];
        foreach (self::reports() as [$route, $export]) {
            $props = $this->actingWithAccess()->reportProps($route, $this->query($export) + ['branch_id' => '']);
            unset($props['notices']);
            $pages[$route] = $props;
        }
        // Umur dan Rekap Pajak (Requirement 4.2); Buku Besar Pihak diuji di `PartyStatementReportTest`.
        $grants = [GeneralLedger::class, SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class];
        foreach ([
            'reports.receivableAging' => ['as_of' => '2026-03-31', 'fiscal_period_id' => '', 'branch_id' => ''],
            'reports.payableAging'    => ['as_of' => '2026-03-31', 'fiscal_period_id' => '', 'branch_id' => ''],
            'reports.taxSummary'      => ['month' => '2026-02', 'branch_id' => ''],
        ] as $route => $query) {
            $props = $this->actingWithAccess($grants)->reportProps($route, $query);
            unset($props['notices']);
            $pages[$route] = $props;
        }

        return $pages;
    }

    // ---------------------------------------------------------------- 7.2: alokasi lintas cabang

    private function allocation(Branch $paymentBranch, Branch $invoiceBranch, string $date = '2026-02-10', string $status = 'active', string $type = 'sales'): void {
        $accounts = [$this->coa['1100'], $this->coa['4100']];
        if ($type === 'sales') {
            $invoice = $this->makeUnpaidSalesInvoice(100);
            DB::table('sales_invoices')->where('id', $invoice->id)->update(['branch_id' => $invoiceBranch->id]);
        } else {
            $invoice = $this->makeUnpaidPurchaseInvoice(100);
            DB::table('purchase_invoices')->where('id', $invoice->id)->update(['branch_id' => $invoiceBranch->id]);
        }
        $payment = $this->makePaymentEntry($invoice, 40, $accounts[0], $accounts[1], ['payment_method_id' => null, 'branch_id' => $paymentBranch->id]);
        DB::table('payment_allocations')->insert([
            'id'                   => (string) Str::ulid(),
            'payment_entry_id'     => $payment->id,
            'allocatable_type'     => $invoice::class,
            'allocatable_id'       => $invoice->id,
            'kind'                 => 'invoice',
            'allocated_amount'     => 40,
            'payment_amount'       => 40,
            'base_at_invoice_rate' => 40,
            'base_at_payment_rate' => 40,
            'realized_fx'          => 0,
            'status'               => $status,
            'allocated_at'         => $date,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    public function test_a_branch_report_warns_about_cross_branch_allocations_in_the_range_on_both_sides(): void {
        $this->allocation($this->north, $this->south);
        $this->allocation($this->south, $this->north, type: 'purchase');
        // Tidak dihitung: cabang sama, di luar rentang, sudah dibalik, dan tidak melibatkan cabang laporan.
        $this->allocation($this->north, $this->north);
        $this->allocation($this->north, $this->south, '2026-05-01');
        $this->allocation($this->north, $this->south, status: 'reversed');
        $this->allocation($this->south, $this->branch);

        foreach ([[$this->north, 2], [$this->south, 3], [$this->branch, 1]] as [$branch, $count]) {
            $notices = $this->notices('reports.trialBalance', 'trial_balance', $branch->id);
            $this->assertSame(__('report.finance.notice.branch_cross_allocation', ['count' => $count]), $notices['branch_cross_allocation'], $branch->name);
        }
        $this->assertArrayNotHasKey('branch_cross_allocation', $this->notices('reports.trialBalance', 'trial_balance', ''), 'Laporan semua cabang tidak terpengaruh.');
    }

    public function test_the_cross_branch_warning_goes_to_the_pdf_too(): void {
        $this->allocation($this->north, $this->south);
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $this->actingWithAccess()->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'pdf'] + self::RANGE + ['branch_id' => $this->north->id]))->assertOk();

        $this->assertContains(__('report.finance.notice.branch_cross_allocation', ['count' => 1]), $data['notes']);
    }

    public function test_the_cross_branch_warning_comes_with_the_cash_flow_csv(): void {
        $this->allocation($this->north, $this->south);

        $rows = $this->csvRows($this->actingWithAccess()->downloadCsv('cash_flow', $this->query('cash_flow') + ['branch_id' => $this->north->id]));

        $this->assertContains([__('report.finance.notice.branch_cross_allocation', ['count' => 1])], $rows);
    }

    // ---------------------------------------------------------------- review putaran 3: nota kredit, saldo awal, pembanding

    /** I-1: alokasi nota kredit tidak punya Payment Entry; sisi pemberinya faktur retur. */
    public function test_credit_note_allocations_across_branches_are_warned_about_too(): void {
        $credit = function (Branch $returnBranch, Branch $targetBranch): void {
            $return = $this->makeUnpaidSalesInvoice(30);
            $target = $this->makeUnpaidSalesInvoice(100);
            DB::table('sales_invoices')->where('id', $return->id)->update(['branch_id' => $returnBranch->id]);
            DB::table('sales_invoices')->where('id', $target->id)->update(['branch_id' => $targetBranch->id]);
            DB::table('payment_allocations')->insert([
                'id'               => (string) Str::ulid(), 'payment_entry_id' => null, 'source_type' => SalesInvoice::class, 'source_id' => $return->id,
                'allocatable_type' => SalesInvoice::class, 'allocatable_id' => $target->id, 'kind' => 'credit_note',
                'allocated_amount' => 30, 'payment_amount' => 30, 'base_at_invoice_rate' => 30, 'base_at_payment_rate' => 30, 'realized_fx' => 0,
                'status'           => 'active', 'allocated_at' => '2026-02-10', 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $credit($this->south, $this->north);
        $credit($this->north, $this->north);

        foreach ([[$this->north, 1], [$this->south, 1], [$this->branch, 0]] as [$branch, $count]) {
            $notices = $this->notices('reports.trialBalance', 'trial_balance', $branch->id);
            $this->assertSame($count === 0 ? null : __('report.finance.notice.branch_cross_allocation', ['count' => $count]), $notices['branch_cross_allocation'] ?? null, $branch->name);
        }
    }

    /**
     * @return array<string, string>
     */
    private function noticesWithOpening(string $route, string $branch, array $extra = []): array {
        return array_column($this->actingWithAccess()->reportProps($route, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_id' => $branch] + $extra)['notices'], 'message', 'key');
    }

    /** I-3: jurnal tanpa cabang sebelum tanggal mulai membuat saldo awal per cabang kurang. */
    public function test_a_branch_report_with_an_opening_balance_warns_about_unassigned_journals_before_the_start_date(): void {
        $this->postWithoutBranch('2026-01-15 05:00:00');
        $this->postWithoutBranch('2026-01-16 05:00:00', null);
        $this->postWithoutBranch('2026-01-17 05:00:00', FxRevaluation::class, revaluation: true);
        $this->postWithoutBranch('2026-03-10 05:00:00');
        $message = __('report.finance.notice.branch_opening', ['count' => 1]);
        $this->assertStringContainsString('saldo awal', $message);

        foreach (['reports.trialBalance', 'reports.generalLedger', 'reports.cashFlow'] as $route) {
            $extra = $route === 'reports.cashFlow' ? ['compare_from' => '', 'compare_to' => ''] : [];
            $this->assertSame($message, $this->noticesWithOpening($route, $this->north->id, $extra)['branch_opening'], $route);
            $this->assertSame(__('report.finance.notice.branch_incomplete', ['count' => 1]), $this->noticesWithOpening($route, $this->north->id, $extra)['branch_incomplete'], 'Jurnal dalam rentang tetap dihitung terpisah.');
            $this->assertArrayNotHasKey('branch_opening', $this->noticesWithOpening($route, '', $extra), 'Laporan semua cabang lengkap.');
        }
        // Laba Rugi dan Neraca tidak punya saldo awal; tanpa tanggal mulai tidak ada "sebelum".
        $this->assertArrayNotHasKey('branch_opening', $this->noticesWithOpening('reports.incomeStatement', $this->north->id, ['compare_from' => '', 'compare_to' => '']));
        $this->assertArrayNotHasKey('branch_opening', array_column($this->actingWithAccess()->reportProps('reports.balanceSheet', ['as_of' => '2026-03-31', 'compare_as_of' => '', 'branch_id' => $this->north->id])['notices'], 'message', 'key'));
        $this->assertArrayNotHasKey('branch_opening', array_column($this->actingWithAccess()->reportProps('reports.trialBalance', ['date_from' => '', 'date_to' => '2026-03-31', 'branch_id' => $this->north->id])['notices'], 'message', 'key'));
    }

    /** N-5: jurnal tepat di awal hari tanggal mulai (zona perusahaan) masuk rentang, bukan saldo awal; sedetik sebelumnya saldo awal. */
    public function test_a_journal_exactly_at_the_start_of_the_start_day_counts_in_the_range_not_in_the_opening(): void {
        $periods = app(FiscalPeriodService::class);
        $start   = CarbonImmutable::parse($periods->storageDayStart('2026-03-01'));
        $this->postWithoutBranch($start->subSecond()->format('Y-m-d H:i:s'));
        $this->postWithoutBranch($start->format('Y-m-d H:i:s'));
        // Tepat di batas atas eksklusif (awal hari sesudah tanggal akhir): di luar rentang dan bukan saldo awal.
        $this->postWithoutBranch($periods->storageDayStart('2026-03-31', 1));

        $scope = app(FinanceReportNotices::class)->branchScope($this->north->id, new DateRange('2026-03-01', '2026-03-31'), opening: true);

        $this->assertSame(1, $scope['incomplete'], 'Jurnal tepat di awal hari tanggal mulai ikut hitungan rentang.');
        $this->assertSame(1, $scope['opening'], 'Hanya jurnal sedetik sebelumnya yang saldo awal.');
    }

    public function test_the_opening_warning_goes_to_the_pdf_and_the_cash_flow_csv_and_disappears_after_the_backfill(): void {
        $invoice = SalesInvoice::create(['date' => now(), 'amount' => 100, 'status' => [FormStatus::UNPAID], 'branch_id' => $this->north->id, 'code' => 'SI-' . Str::upper(Str::random(8))]);
        $this->postWithoutBranch('2026-01-15 05:00:00', SalesInvoice::class, id: (string) $invoice->id);
        $message = __('report.finance.notice.branch_opening', ['count' => 1]);
        $query   = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_id' => $this->north->id];
        $data    = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $this->actingWithAccess()->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'pdf'] + $query))->assertOk();
        $this->assertContains($message, $data['notes']);
        $this->assertContains([$message], $this->csvRows($this->actingWithAccess()->downloadCsv('cash_flow', $query + ['compare_from' => '', 'compare_to' => ''])));

        app(JournalBranchBackfillService::class)->run();
        app(SourceBranchRegistry::class)->flush();

        $this->assertArrayNotHasKey('branch_opening', $this->noticesWithOpening('reports.trialBalance', $this->north->id));
    }

    /** M-2: rentang pembanding yang tidak tercakup rentang laporan diperiksa juga, dan CSV Arus Kas membawanya. */
    public function test_the_comparison_range_is_checked_too_and_the_cash_flow_csv_carries_it(): void {
        $this->postWithoutBranch('2026-01-10 05:00:00');
        $query   = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'compare_from' => '2026-01-01', 'compare_to' => '2026-01-31', 'branch_id' => $this->north->id];
        $message = __('report.finance.notice.comparison', ['message' => __('report.finance.notice.branch_incomplete', ['count' => 1])]);

        foreach (['reports.incomeStatement', 'reports.cashFlow'] as $route) {
            $notices = array_column($this->actingWithAccess()->reportProps($route, $query)['notices'], 'message', 'key');
            $this->assertSame($message, $notices['compare_branch_incomplete'], $route);
            $this->assertArrayNotHasKey('branch_incomplete', $notices, 'Rentang laporan sendiri tidak memuat jurnal itu.');
        }
        $this->assertContains([$message], $this->csvRows($this->actingWithAccess()->downloadCsv('cash_flow', $query)));
        $this->assertNotContains([$message], $this->csvRows($this->actingWithAccess()->downloadCsv('cash_flow', ['branch_id' => ''] + $query)));

        // Pembanding yang tercakup rentang laporan tidak dihitung dua kali.
        $covered = array_column($this->actingWithAccess()->reportProps('reports.incomeStatement', ['date_from' => '2026-01-01', 'date_to' => '2026-03-31', 'compare_from' => '2026-01-01', 'compare_to' => '2026-01-31', 'branch_id' => $this->north->id])['notices'], 'message', 'key');
        $this->assertArrayNotHasKey('compare_branch_incomplete', $covered);
        $this->assertArrayHasKey('branch_incomplete', $covered);
    }
    // ---------------------------------------------------------------- 7.4: biaya query peringatan

    /**
     * Setelah pemeriksaan skema (sekali per instance), peringatan cakupan cabang memakai jumlah query tetap pada laporan per
     * cabang (jurnal tanpa cabang, alokasi atas faktur penjualan dan pembelian, dan pembacaan zona waktu perusahaan untuk
     * batas rentang), berapa pun jumlah jurnalnya.
     */
    public function test_the_notice_queries_do_not_grow_with_the_number_of_journals(): void {
        $notices = app(FinanceReportNotices::class);
        $range   = new DateRange('2026-01-01', '2026-03-31');
        $count   = function () use ($notices, $range): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $notices->branchScope($this->north->id, $range);

            return $queries;
        };

        $this->postWithoutBranch('2026-02-02 05:00:00');
        $notices->branchScope($this->north->id, $range);
        $few = $count();
        foreach (range(3, 12) as $day) {
            $this->postWithoutBranch(sprintf('2026-02-%02d 05:00:00', $day));
        }

        $this->assertSame($few, $count());
        $this->assertLessThanOrEqual(8, $few);
    }
}
