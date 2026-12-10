<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\YearEndClosing;
use App\Models\User\User;
use App\Services\Finances\Closing\YearEndClosingService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use App\Services\Report\Finance\FinanceConsistencyChecker;
use App\Services\Report\Finance\FinancialStatementBuilder;
use App\Services\Report\Finance\LedgerEarnings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 9.1-9.2 (Requirement 6.7, 6.8, 6.10, 5.3): laporan sebelum dan sesudah penutupan tahun buku. Angka Laba
 * Rugi dan Arus Kas sama, Neraca tetap seimbang dengan saldo laba ditahan yang benar, baris laba virtual nol pada tahun yang
 * ditutup, mutasi Neraca Saldo mengecualikan jurnal penutup (kecuali dipilih), jalur proyeksi sama dengan jalur view, dan
 * pemeriksaan `pl_earnings` gagal bila pengecualian pada isi Laba Rugi dilepas.
 */
class YearEndClosingReportsTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private const YEAR_2026 = ['date_from' => '2026-01-01', 'date_to' => '2026-12-31'];
    private const YEAR_2027 = ['date_from' => '2027-01-01', 'date_to' => '2027-12-31'];

    private User $closer;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpReportContext([PostingProfile::class, YearEndClosing::class]);
        $this->travelTo(CarbonImmutable::parse('2027-03-10 09:00:00', 'UTC'));
        $this->account('1000', 'Aset', null, 'asset', 'debit');
        $this->account('1100', 'Kas', '1000', 'asset', 'debit');
        $this->account('3000', 'Modal', null, 'equity', 'credit');
        $this->account('3100', 'Laba Ditahan', null, 'equity', 'credit');
        $this->account('4000', 'Pendapatan', null, 'income', 'credit');
        $this->account('4100', 'Penjualan', '4000', 'income', 'credit');
        $this->account('5100', 'Beban', null, 'expense', 'debit');
        $this->enableEnginePosting(['retained_earnings' => $this->coa['3100']]);
        app(FiscalPeriodService::class)->generateYear(2027);
        $this->switchPeriodEnforcement(true);

        // Pelaku penutupan memegang izin lewat peran; pengguna laporan (sesi) sengaja tanpa peran.
        $this->closer = User::factory()->create();
        $this->grantModelPermissions($this->closer, YearEndClosing::class, ['select', 'read', 'close', 'reopen']);

        $this->postEntry('1100', '3000', 1000, '2026-01-05 05:00:00');
        $this->postEntry('1100', '4100', 400, '2026-02-05 05:00:00');
        $this->postEntry('5100', '1100', 150, '2026-02-06 05:00:00');
        $this->postEntry('1100', '4100', 100, '2026-12-15 05:00:00');
        $this->postEntry('5100', '1100', 20, '2027-02-01 05:00:00');
    }

    protected function tearDown(): void {
        CarbonImmutable::setTestNow();
        $this->travelBack();

        parent::tearDown();
    }

    /** Laba 2026 = 400 + 100 - 150 = 350. */
    private function closeYear2026(): Journal {
        $this->setCloseSequential(false);
        $year = FiscalYear::query()->where('name', '2026')->firstOrFail();
        foreach ($year->periods as $period) {
            $this->softClosePeriodForTest($period);
        }
        $this->setCloseSequential(true);
        $this->givePassingCheckRun($year->periods()->reorder('end_date', 'desc')->firstOrFail());

        return app(YearEndClosingService::class)->close($year, $this->closer);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function props(string $route, array $query): array {
        return $this->actingWithAccess()->reportProps($route, $query);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, array<string, mixed>>
     */
    private function rows(array $props): array {
        return array_column($props['rows'], null, 'id');
    }

    private function id(string $number): string {
        return (string) $this->coa[$number]->id;
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, string> kunci pemeriksaan => status
     */
    private function checks(array $props): array {
        return array_column($props['checks'], 'status', 'key');
    }

    /**
     * @param  array<string, mixed>  $props
     * @return list<string> pemeriksaan yang tidak lulus
     */
    private function failures(array $props): array {
        return array_keys(array_filter($this->checks($props), fn (string $status): bool => $status === FinanceConsistencyChecker::FAILED));
    }

    // ------------------------------------------------------------------ Laba Rugi

    public function test_the_income_statement_is_identical_before_and_after_closing(): void {
        $before = $this->props('reports.incomeStatement', self::YEAR_2026);
        $this->assertSame('350.0000', $this->rows($before)['result:net_profit']['amount']);

        $this->closeYear2026();
        $after = $this->props('reports.incomeStatement', self::YEAR_2026);

        $this->assertSame($before['rows'], $after['rows']);
        $this->assertSame($before['kpi'], $after['kpi']);
        $this->assertSame([], $this->failures($after));
        $this->assertSame(FinanceConsistencyChecker::OK, $this->checks($after)[FinanceConsistencyChecker::PL_EARNINGS]);
    }

    public function test_including_the_closing_journal_zeroes_the_income_statement_of_the_closed_year(): void {
        $this->closeYear2026();

        $props = $this->props('reports.incomeStatement', [...self::YEAR_2026, 'include_closing' => '1']);

        $this->assertSame('0.0000', $this->rows($props)['result:net_profit']['amount']);
        $this->assertSame([], $this->failures($props), 'Isi dan pembanding mengikuti pilihan yang sama.');
        $this->assertArrayHasKey(__('report.filter.closing_journals'), $props['filters']);
    }

    public function test_the_next_year_income_statement_does_not_carry_the_closed_year(): void {
        $this->closeYear2026();

        $props = $this->props('reports.incomeStatement', self::YEAR_2027);

        $this->assertSame('-20.0000', $this->rows($props)['result:net_profit']['amount']);
        $this->assertSame([], $this->failures($props));
    }

    // ------------------------------------------------------------------ Neraca

    public function test_the_balance_sheet_stays_balanced_and_the_virtual_earnings_move_into_retained_earnings(): void {
        $before = $this->rows($this->props('reports.balanceSheet', ['as_of' => '2026-12-31']));
        $this->assertSame('350.0000', $before['virtual:current_earnings']['amount']);
        $this->assertSame('0.0000', $before['result:difference']['amount']);

        $journal = $this->closeYear2026();
        $this->assertNotNull($journal);
        $props = $this->props('reports.balanceSheet', ['as_of' => '2026-12-31']);
        $after = $this->rows($props);

        $this->assertSame('0.0000', $after['virtual:current_earnings']['amount'], 'Laba berjalan tahun yang ditutup nol.');
        $this->assertSame('350.0000', $after[$this->id('3100')]['amount'], 'Saldo akun laba ditahan = laba tahun itu.');
        $this->assertSame('0.0000', $after['result:difference']['amount']);
        $this->assertSame($before['total:asset']['amount'], $after['total:asset']['amount']);
        $this->assertSame($before['result:liabilities_equity']['amount'], $after['result:liabilities_equity']['amount']);
        $this->assertSame([], $this->failures($props));

        // Tahun berikutnya: laba ditahan belum ditutup nol, saldo ada pada akun laba ditahan.
        $next = $this->rows($this->props('reports.balanceSheet', ['as_of' => '2027-03-31']));
        $this->assertSame('0.0000', $next['virtual:retained_earnings']['amount'], 'Laba ditahan belum ditutup nol untuk tahun tertutup.');
        $this->assertSame('-20.0000', $next['virtual:current_earnings']['amount']);
        $this->assertSame('350.0000', $next[$this->id('3100')]['amount']);
        $this->assertSame('0.0000', $next['result:difference']['amount']);
    }

    /**
     * B-8 (Finance G1b, Requirement 9.2 dan 11.5, U-G1b-9): jurnal penutup tahun tetap tanpa cabang, tetapi Neraca tiap cabang
     * pada tanggal sesudah penutupan tetap seimbang, dan laba ditahan virtual tiap cabang sama dengan laba 2026 cabang itu.
     * Jurnal dokumen kini bercabang, jadi tiap cabang punya laba rugi sendiri.
     */
    public function test_each_branch_balance_sheet_stays_balanced_after_a_closing_journal_without_branch(): void {
        $this->postEntry('1100', '4100', 200, '2026-03-01 05:00:00', $this->north->id);
        $this->postEntry('5100', '1100', 60, '2026-04-01 05:00:00', $this->south->id);
        $profit2026 = [];
        foreach ([$this->branch, $this->north, $this->south] as $branch) {
            $profit2026[$branch->id] = $this->rows($this->props('reports.incomeStatement', [...self::YEAR_2026, 'branch_id' => $branch->id]))['result:net_profit']['amount'];
        }
        $this->assertSame(['350.0000', '200.0000', '-60.0000'], array_values($profit2026));

        $closing = $this->closeYear2026();

        $this->assertNull($closing->branch_id);
        $this->assertSame(0, DB::table('general_ledgers')->where('journal_id', $closing->id)->whereNotNull('branch_id')->count());
        foreach ([$this->branch, $this->north, $this->south] as $branch) {
            $props = $this->props('reports.balanceSheet', ['as_of' => '2027-03-31', 'branch_id' => $branch->id]);
            $rows  = $this->rows($props);

            $this->assertSame('0.0000', $rows['result:difference']['amount'], "Neraca cabang {$branch->code} harus seimbang.");
            $this->assertSame([], $this->failures($props));
            $this->assertSame($profit2026[$branch->id], $rows['virtual:retained_earnings']['amount'], "Laba ditahan virtual cabang {$branch->code} = laba 2026 cabang itu.");
            $this->assertSame('0.0000', $rows[$this->id('3100')]['amount'] ?? '0.0000', 'Saldo akun laba ditahan ada pada jurnal penutup yang tanpa cabang.');
        }
        $this->assertSame('-20.0000', $this->rows($this->props('reports.balanceSheet', ['as_of' => '2027-03-31', 'branch_id' => $this->branch->id]))['virtual:current_earnings']['amount']);

        // Semua cabang: akun laba ditahan memuat laba seluruh cabang (350 + 200 - 60) dan Neraca seimbang.
        $all = $this->rows($this->props('reports.balanceSheet', ['as_of' => '2027-03-31']));
        $this->assertSame('490.0000', $all[$this->id('3100')]['amount']);
        $this->assertSame('0.0000', $all['result:difference']['amount']);
    }

    public function test_the_balance_sheet_before_the_closing_date_is_not_affected(): void {
        $before = $this->rows($this->props('reports.balanceSheet', ['as_of' => '2026-06-30']));
        $this->closeYear2026();
        $after = $this->rows($this->props('reports.balanceSheet', ['as_of' => '2026-06-30']));

        $this->assertSame($before, $after);
    }

    // ------------------------------------------------------------------ Neraca Saldo

    public function test_trial_balance_movement_excludes_the_closing_journal_unless_it_is_included(): void {
        $this->closeYear2026();

        $defaultProps = $this->props('reports.trialBalance', self::YEAR_2026);
        $this->assertSame([], $this->failures($defaultProps), 'Neraca Saldo tanpa jurnal penutup tetap seimbang.');
        $default = $this->rows($defaultProps);
        $this->assertSame('500.0000', $default[$this->id('4100')]['credit'] ?? null);
        $this->assertSame('150.0000', $default[$this->id('5100')]['debit'] ?? null);
        $this->assertSame(['0.0000', '0.0000'], [$default[$this->id('3100')]['debit'] ?? '0.0000', $default[$this->id('3100')]['credit'] ?? '0.0000'], 'Akun laba ditahan tidak bermutasi tanpa jurnal penutup.');

        $includedProps = $this->props('reports.trialBalance', [...self::YEAR_2026, 'include_closing' => '1']);
        $this->assertSame([], $this->failures($includedProps), 'Neraca Saldo dengan jurnal penutup tetap seimbang.');
        $included = $this->rows($includedProps);
        $this->assertSame('500.0000', $included[$this->id('4100')]['debit']);
        $this->assertSame('350.0000', $included[$this->id('3100')]['credit']);
    }

    public function test_trial_balance_closing_column_is_the_real_ledger_balance_with_the_closing_journal_in_its_own_columns(): void {
        $this->closeYear2026();

        $props = $this->props('reports.trialBalance', self::YEAR_2026);
        $rows  = $this->rows($props);

        $this->assertTrue($props['hasClosingEntries']);
        $this->assertSame([], $this->failures($props));
        // Pendapatan: mutasi tanpa penutup 500 kredit, penutup 500 debit, saldo akhir nol (saldo buku besar sebenarnya).
        $this->assertSame(['500.0000', '0.0000', '500.0000', '0.0000'], [$rows[$this->id('4100')]['credit'], $rows[$this->id('4100')]['debit'], $rows[$this->id('4100')]['closing_entry_debit'], $rows[$this->id('4100')]['closing_entry_credit']]);
        $this->assertSame('0.0000', $rows[$this->id('4100')]['closing']);
        $this->assertSame('0.0000', $rows[$this->id('5100')]['closing']);
        // Laba ditahan: tanpa mutasi, penutup 350 kredit, saldo akhir 350.
        $this->assertSame(['0.0000', '0.0000', '0.0000', '350.0000', '350.0000'], [$rows[$this->id('3100')]['opening'], $rows[$this->id('3100')]['debit'], $rows[$this->id('3100')]['closing_entry_debit'], $rows[$this->id('3100')]['closing_entry_credit'], $rows[$this->id('3100')]['closing']]);
        $this->assertSame(['500.0000', '500.0000'], [$props['totals']['closing_entry_debit'], $props['totals']['closing_entry_credit']]);
        $this->assertContains('closing_entry_debit', array_column($props['kpi'], 'key'));
    }

    public function test_the_trial_balance_balance_sheet_and_ledger_agree_on_the_closing_balance_of_a_closed_year(): void {
        $this->closeYear2026();

        $trial   = $this->rows($this->props('reports.trialBalance', self::YEAR_2026));
        $balance = $this->rows($this->props('reports.balanceSheet', ['as_of' => '2026-12-31']));

        $this->assertSame($balance[$this->id('3100')]['amount'], $trial[$this->id('3100')]['closing']);
        $this->assertSame($balance[$this->id('1100')]['amount'], $trial[$this->id('1100')]['closing']);
    }

    public function test_trial_balance_rows_satisfy_opening_plus_movement_plus_closing_entries_equals_closing_balance(): void {
        $this->closeYear2026();
        $reader = app(BalanceReader::class);

        foreach ([new DateRange('2026-01-01', '2026-12-31'), new DateRange('2026-12-01', '2027-03-31'), new DateRange('2027-01-01', '2027-12-31'), new DateRange(null, null)] as $range) {
            foreach ($reader->trialBalance($range, null, true, null, true) as $row) {
                $expected = bcsub(bcadd(bcadd($row['opening_balance'], $row['debit'], 4), $row['closing_entry_debit'], 4), bcadd($row['credit'], $row['closing_entry_credit'], 4), 4);
                $this->assertSame($expected, $row['closing_balance'], "{$range->from} s.d. {$range->to}, akun {$row['account_id']}");
            }
        }
    }

    public function test_the_closing_columns_are_absent_without_a_closing_journal_in_the_range_or_when_it_is_included(): void {
        $this->closeYear2026();

        $next = $this->props('reports.trialBalance', self::YEAR_2027);
        $this->assertFalse($next['hasClosingEntries']);
        $this->assertNotContains('closing_entry_debit', array_column($next['kpi'], 'key'));

        $included = $this->props('reports.trialBalance', [...self::YEAR_2026, 'include_closing' => '1']);
        $this->assertFalse($included['hasClosingEntries']);
        $this->assertSame('350.0000', $this->rows($included)[$this->id('3100')]['closing']);

        $this->assertArrayNotHasKey('closing_entry_debit', array_values(app(BalanceReader::class)->trialBalance(new DateRange('2026-01-01', '2026-12-31'), null, true, null, false))[0]);
    }

    public function test_the_trial_balance_export_carries_the_closing_columns_only_when_the_range_has_them(): void {
        $this->closeYear2026();

        $with  = $this->actingWithAccess()->downloadCsv('trial_balance', self::YEAR_2026);
        $table = array_values(array_filter($this->csvRows($with), fn (array $cells) => \count($cells) === 10));
        $this->assertStringContainsString(__('report.finance.columns.closing_entry_debit'), $with);
        $this->assertNotSame([], $table);
        $retained = array_values(array_filter($table, fn (array $cells) => $cells[0] === '3100'));
        $this->assertSame(['3100', 'Laba Ditahan', '0', 'Kredit', '0.00', '0.00', '0.00', '0.00', '350.00', '350.00'], \count($retained) === 1 ? $retained[0] : []);

        $without = $this->actingWithAccess()->downloadCsv('trial_balance', self::YEAR_2027);
        $this->assertStringNotContainsString(__('report.finance.columns.closing_entry_debit'), $without);
        $this->assertSame([], array_filter($this->csvRows($without), fn (array $cells) => \count($cells) === 10));
    }

    public function test_the_trial_balance_pdf_export_has_ten_columns_when_the_range_has_closing_entries_and_eight_otherwise(): void {
        $this->closeYear2026();
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $response = $this->actingWithAccess()->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'pdf'] + self::YEAR_2026));
        $response->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());

        $this->assertSame([
            __('report.finance.columns.account_number'), __('report.finance.columns.account_name'), __('report.finance.columns.level'), __('report.finance.columns.balance_type'),
            __('report.finance.columns.opening'), __('report.finance.columns.debit'), __('report.finance.columns.credit'),
            __('report.finance.columns.closing_entry_debit'), __('report.finance.columns.closing_entry_credit'), __('report.finance.columns.closing'),
        ], $data['columns']);
        foreach ($data['rows'] as $cells) {
            $this->assertCount(10, $cells);
        }
        $retained = array_values(array_filter($data['rows'], fn (array $cells): bool => $cells[0] === '3100'));
        $this->assertCount(1, $retained);
        $this->assertSame(['0,00', '0,00', '0,00', '0,00', '350,00', '350,00'], \array_slice($retained[0], 4));
        $this->assertArrayHasKey(__('report.finance.trial_balance.kpi.closing_entry_debit'), $data['kpi']);

        $this->actingWithAccess()->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'pdf'] + self::YEAR_2027))->assertOk();
        $this->assertCount(8, $data['columns']);
        foreach ($data['rows'] as $cells) {
            $this->assertCount(8, $cells);
        }
    }

    public function test_the_next_year_trial_balance_opens_with_zero_profit_and_loss_and_the_retained_profit(): void {
        $this->closeYear2026();

        $props = $this->props('reports.trialBalance', self::YEAR_2027);
        $this->assertSame([], $this->failures($props), 'Neraca Saldo tahun berikutnya seimbang.');
        $rows = $this->rows($props);

        $this->assertSame('0.0000', $rows[$this->id('4100')]['opening'] ?? '0.0000', 'Saldo awal akun laba rugi nol sesudah penutupan.');
        $this->assertSame('350.0000', $rows[$this->id('3100')]['opening'] ?? null, 'Laba ditahan (saldo normal kredit) dibuka dengan laba 2026.');
    }

    // ------------------------------------------------------------------ Arus Kas

    public function test_the_cash_flow_net_profit_ignores_the_closing_journal(): void {
        $before = $this->props('reports.cashFlow', self::YEAR_2026);
        $this->closeYear2026();
        $after = $this->props('reports.cashFlow', self::YEAR_2026);

        $this->assertSame($before['rows'], $after['rows']);
        // Pemeriksaan lain (mis. kategori arus kas bagan akun uji) tidak berubah oleh penutupan.
        $this->assertSame($this->failures($before), $this->failures($after));
        $this->assertSame(FinanceConsistencyChecker::OK, $this->checks($after)[FinanceConsistencyChecker::CF_EARNINGS]);
    }

    // ------------------------------------------------------------------ Requirement 6.10

    public function test_the_consistency_check_fails_when_the_exclusion_on_the_report_content_is_dropped(): void {
        $this->closeYear2026();
        $range    = new DateRange('2026-01-01', '2026-12-31');
        $balances = app(BalanceReader::class);

        $compare = function (bool $excludeInContent) use ($range, $balances): string {
            // Isi laporan dibangun dari saldo yang pengecualiannya dilepas (atau dipasang); pembanding mengecualikan sendiri.
            $statement = app(FinancialStatementBuilder::class)->incomeStatement([$balances->trialBalance($range, null, true, null, $excludeInContent)]);
            $results   = app(FinanceConsistencyChecker::class)->incomeStatement([[
                'label'    => '2026',
                'expected' => app(LedgerEarnings::class)->net($range, null, true, true),
                'actual'   => $statement->total('net_profit', 0),
            ]]);

            return $results[0]['status'];
        };

        $this->assertSame(FinanceConsistencyChecker::OK, $compare(true));
        $this->assertSame(FinanceConsistencyChecker::FAILED, $compare(false), 'Laba tahun tertutup terbaca nol pada isi, tetapi pembanding mandiri membacanya 350.');
    }

    public function test_the_cash_flow_consistency_check_fails_when_the_exclusion_on_the_report_content_is_dropped(): void {
        $this->closeYear2026();
        $range    = new DateRange('2026-01-01', '2026-12-31');
        $balances = app(BalanceReader::class);

        $compare = function (bool $excludeInContent) use ($range, $balances): string {
            // Isi Arus Kas dibangun dari saldo yang pengecualiannya dilepas (atau dipasang); pembanding mengecualikan sendiri.
            $statement = app(FinancialStatementBuilder::class)->cashFlow([$balances->trialBalance($range, null, true, null, $excludeInContent)], false);
            $results   = app(FinanceConsistencyChecker::class)->cashFlowEarnings([[
                'label'    => '2026',
                'expected' => app(LedgerEarnings::class)->net($range, null, true, true),
                'actual'   => $statement->total('net_profit', 0),
            ]]);

            return $results[0]['status'];
        };

        $this->assertSame(FinanceConsistencyChecker::OK, $compare(true));
        $this->assertSame(FinanceConsistencyChecker::FAILED, $compare(false), 'Laba bersih Arus Kas tahun tertutup terbaca nol pada isi, tetapi pembanding mandiri membacanya 350.');
    }

    // ------------------------------------------------------------------ view laporan

    public function test_the_ledger_line_view_flags_closing_journal_lines_only(): void {
        $this->assertTrue(Schema::hasColumn('report_ledger_line_view', 'is_closing'));
        $journal = $this->closeYear2026();

        $this->assertSame([1], DB::table('report_ledger_line_view')->where('journal_id', $journal->id)->pluck('is_closing')->map(fn ($flag): int => (int) $flag)->unique()->values()->all());
        $this->assertSame([0], DB::table('report_ledger_line_view')->where('journal_id', '!=', $journal->id)->pluck('is_closing')->map(fn ($flag): int => (int) $flag)->unique()->values()->all());
    }

    public function test_the_ledger_line_view_gets_and_loses_the_closing_column_with_its_migration(): void {
        $this->assertTrue(Schema::hasColumn('report_ledger_line_view', 'is_closing'));
        $migration = require base_path('database/migrations/2026_12_08_100001_add_is_closing_to_report_ledger_line_view.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('report_ledger_line_view', 'is_closing'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('report_ledger_line_view', 'is_closing'));
    }

    // ------------------------------------------------------------------ jalur proyeksi

    public function test_the_projection_path_matches_the_view_path_when_closing_is_excluded_or_included(): void {
        $this->closeYear2026();
        $ranges = [
            new DateRange('2026-01-01', '2026-12-31'),
            new DateRange('2026-12-01', '2026-12-31'),
            new DateRange('2026-12-20', '2027-01-31'),
            new DateRange('2027-01-01', '2027-12-31'),
            new DateRange(null, '2026-12-31'),
        ];
        $reader = app(BalanceReader::class);

        $this->assertFalse($reader->usesProjection());
        $view = [];
        foreach ($ranges as $index => $range) {
            foreach ([true, false] as $exclude) {
                $view[$index][(int) $exclude] = $reader->trialBalance($range, null, true, null, $exclude);
            }
        }

        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $this->assertTrue($reader->usesProjection());

        foreach ($ranges as $index => $range) {
            foreach ([true, false] as $exclude) {
                $this->assertSame($view[$index][(int) $exclude], $reader->trialBalance($range, null, true, null, $exclude), "Rentang #{$index}, kecualikan penutup: " . ($exclude ? 'ya' : 'tidak'));
            }
        }
        $this->assertNotSame($view[0][0], $view[0][1], 'Pengecualian benar-benar mengubah mutasi tahun yang ditutup.');
    }
}
