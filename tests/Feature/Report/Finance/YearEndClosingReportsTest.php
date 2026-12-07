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

    // ------------------------------------------------------------------ view laporan

    public function test_the_ledger_line_view_flags_closing_journal_lines_only(): void {
        $this->assertTrue(Schema::hasColumn('report_ledger_line_view', 'is_closing'));
        $journal = $this->closeYear2026();

        $this->assertSame([1], DB::table('report_ledger_line_view')->where('journal_id', $journal->id)->pluck('is_closing')->map(fn ($flag): int => (int) $flag)->unique()->values()->all());
        $this->assertSame([0], DB::table('report_ledger_line_view')->where('journal_id', '!=', $journal->id)->pluck('is_closing')->map(fn ($flag): int => (int) $flag)->unique()->values()->all());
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
