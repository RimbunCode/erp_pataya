<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Helpdesk\Ticket;
use App\Models\Report\LedgerLineRow;
use App\Models\User\Role;
use App\Models\User\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 5.1-5.4: Laba Rugi dan Neraca di luar dataset golden (Requirement 4, 5, 9, 11): klasifikasi yang
 * tidak rapi, akun terhapus, filter, izin, ekspor, dan banner.
 */
class FinancialStatementReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const QUARTER = ['date_from' => '2026-01-01', 'date_to' => '2026-03-31'];
    private const AS_OF   = ['as_of' => '2026-03-31'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpLedgerReports();
        $this->account('3000', 'Modal', null, 'equity', 'credit');
    }

    protected function tearDown(): void {
        CarbonImmutable::setTestNow();
        $this->travelBack();

        parent::tearDown();
    }

    private function seedEntries(): void {
        $this->postEntry('1100', '3000', 1000, '2026-01-05 05:00:00');
        $this->postEntry('1100', '4100', 400, '2026-02-05 05:00:00');
        $this->postEntry('5100', '1100', 150, '2026-02-06 05:00:00');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function profit(array $query = self::QUARTER): array {
        return $this->actingWithAccess()->reportProps('reports.incomeStatement', $query);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function sheet(array $query = self::AS_OF): array {
        return $this->actingWithAccess()->reportProps('reports.balanceSheet', $query);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, array<string, mixed>> id baris => baris
     */
    private function rows(array $props): array {
        return array_column($props['rows'], null, 'id');
    }

    private function id(string $number): string {
        return (string) $this->coa[$number]->id;
    }

    /**
     * @param  array<string, mixed>  $props
     * @return list<string> id baris di antara dua baris
     */
    private function between(array $props, string $from, string $to): array {
        $ids   = array_column($props['rows'], 'id');
        $start = array_search($from, $ids, true);

        return array_slice($ids, $start + 1, array_search($to, $ids, true) - $start - 1);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function notice(array $props, string $key): ?string {
        return collect($props['notices'])->firstWhere('key', $key)['message'] ?? null;
    }

    private function setAccount(string $number, array $values): void {
        DB::table('accounts')->where('id', $this->coa[$number]->id)->update($values);
    }

    public function test_a_contra_account_reduces_its_section_and_a_group_keeps_its_own_lines(): void {
        $this->seedEntries();
        $this->postEntry('1251.1', '3000', 500, '2026-02-07 05:00:00');
        $this->postEntry('5100', '1259', 30, '2026-02-08 05:00:00');
        $this->postEntry('1250', '3000', 7, '2026-02-09 05:00:00');

        $rows = $this->rows($this->sheet());

        $this->assertSame('-30.0000', $rows[$this->id('1259')]['amount']);
        $this->assertSame('477.0000', $rows[$this->id('1250')]['amount']);
        $own = $rows['own:' . $this->id('1250')];
        $this->assertSame(['7.0000', 'own', '1250'], [$own['amount'], $own['kind'], $own['code']]);
        $this->assertSame('1727.0000', $rows['total:asset']['amount']);
        $this->assertSame('0.0000', $rows['result:difference']['amount']);
    }

    public function test_accounts_without_a_cost_of_goods_sold_type_are_reported_not_guessed(): void {
        $this->account('5200', 'Harga Pokok Penjualan', '5100', 'expense', 'debit');
        $this->postEntry('5200', '1100', 60, '2026-02-10 05:00:00');
        $this->postEntry('1100', '4100', 100, '2026-02-11 05:00:00');

        $props = $this->profit();

        // Namanya saja tidak membuatnya menjadi harga pokok.
        $this->assertSame(['0.0000', '100.0000', '60.0000'], array_map(fn (string $key) => $this->rows($props)[$key]['amount'], ['total:cogs', 'result:gross_profit', 'total:expense']));
        $this->assertStringContainsString('5200', (string) $this->notice($props, 'missing_account_type'));
        $this->assertNotNull($this->notice($props, 'no_cogs_account'));
    }

    public function test_a_misclassified_balance_sheet_account_stays_visible_and_shows_up_as_the_difference(): void {
        $this->seedEntries();
        $this->account('1300', 'Salah Akar', '1000', 'asset', 'debit');
        $this->account('1400', 'Tanpa Jenis Laporan', null, 'asset', 'debit');
        $this->postEntry('1300', '3000', 40, '2026-02-10 05:00:00');
        $this->postEntry('1400', '3000', 5, '2026-02-11 05:00:00');
        $this->setAccount('1300', ['root_type' => 'income']);
        $this->setAccount('1400', ['report_type' => 'lain']);

        $props = $this->sheet();
        $rows  = $this->rows($props);

        $this->assertEqualsCanonicalizing([$this->id('1300'), $this->id('1400')], $this->between($props, 'section:bs_unclassified', 'total:bs_unclassified'));
        $this->assertSame('45.0000', $rows['total:bs_unclassified']['amount']);
        $this->assertSame(['1250.0000', '1295.0000', '-45.0000'], [$rows['total:asset']['amount'], $rows['result:liabilities_equity']['amount'], $rows['result:difference']['amount']]);
        $check = $props['checks'][0];
        $this->assertSame(['bs_balanced', 'failed'], [$check['key'], $check['status']]);
        $this->assertStringContainsString('-45,00', $check['detail']);
        $this->assertStringContainsString('finance:audit-gl', $check['detail']);
        $this->assertStringContainsString('1300', (string) $this->notice($props, 'classification_mismatch'));
        $this->assertStringContainsString('1400', (string) $this->notice($props, 'unknown_report_type'));
    }

    public function test_a_misclassified_profit_and_loss_account_counts_towards_net_profit_and_stays_balanced(): void {
        $this->seedEntries();
        $this->account('4200', 'Akar Aset di Laba Rugi', '4000', 'income', 'credit');
        $this->postEntry('1100', '4200', 25, '2026-02-10 05:00:00');
        $this->setAccount('4200', ['root_type' => 'asset']);

        $profit = $this->profit();
        $rows   = $this->rows($profit);
        $this->assertSame([$this->id('4200')], $this->between($profit, 'section:pl_unclassified', 'total:pl_unclassified'));
        $this->assertSame(['400.0000', '25.0000', '275.0000'], [$rows['total:revenue']['amount'], $rows['total:pl_unclassified']['amount'], $rows['result:net_profit']['amount']]);
        $this->assertContains('unclassified', array_column($profit['kpi'], 'key'));
        $this->assertStringContainsString('4200', (string) $this->notice($profit, 'classification_mismatch'));

        $sheet = $this->rows($this->sheet());
        $this->assertSame(['275.0000', '0.0000'], [$sheet['virtual:current_earnings']['amount'], $sheet['result:difference']['amount']]);
    }

    public function test_deleted_accounts_that_still_carry_a_value_are_kept_and_reported(): void {
        $this->seedEntries();
        $this->account('5300', 'Dihapus Tanpa Transaksi', null, 'expense', 'debit');
        $this->setAccount('5300', ['deleted_at' => now()]);
        $this->setAccount('5100', ['deleted_at' => now()]);
        $this->setAccount('1100', ['deleted_at' => now()]);

        $profit = $this->profit();
        $this->assertSame('150.0000', $this->rows($profit)[$this->id('5100')]['amount']);
        $this->assertArrayNotHasKey($this->id('5300'), $this->rows($profit));
        $this->assertStringContainsString('5100', (string) $this->notice($profit, 'deleted_account'));

        $sheet = $this->sheet();
        $this->assertSame('1250.0000', $this->rows($sheet)[$this->id('1100')]['amount']);
        $this->assertSame('0.0000', $this->rows($sheet)['result:difference']['amount']);
        $this->assertStringContainsString('1100', (string) $this->notice($sheet, 'deleted_account'));
    }

    public function test_only_active_hides_idle_accounts_without_changing_the_totals(): void {
        $this->seedEntries();

        $all    = $this->profit(self::QUARTER + ['only_active' => '']);
        $active = $this->profit(self::QUARTER + ['only_active' => '1']);
        $this->assertArrayHasKey($this->id('4000'), $this->rows($active));
        $this->assertSame($all['kpi'], $active['kpi']);

        $sheet = $this->sheet(self::AS_OF + ['only_active' => '1']);
        $this->assertArrayNotHasKey($this->id('1250'), $this->rows($sheet));
        $this->assertArrayHasKey($this->id('1100'), $this->rows($sheet));
        $this->assertArrayHasKey($this->id('1250'), $this->rows($this->sheet(self::AS_OF + ['only_active' => ''])));
    }

    public function test_the_income_statement_defaults_to_the_current_fiscal_year_up_to_today(): void {
        $this->seedEntries();
        $this->travelTo('2026-02-05 20:00:00'); // sudah 6 Februari WIB

        $props = $this->actingWithAccess()->reportProps('reports.incomeStatement');

        $this->assertSame(['2026-01-01', '2026-02-06'], [$props['filters'][__('report.filter.date_from')], $props['filters'][__('report.filter.date_to')]]);
        $this->assertSame('250.0000', $this->rows($props)['result:net_profit']['amount']);
    }

    public function test_the_balance_sheet_defaults_to_today_and_a_fiscal_period_means_its_last_day(): void {
        $this->seedEntries();
        $this->travelTo('2026-02-05 05:00:00');

        $today = $this->actingWithAccess()->reportProps('reports.balanceSheet');
        $this->assertSame('2026-02-05', $today['filters'][__('report.filter.as_of')]);
        $this->assertSame('1400.0000', $this->rows($today)['total:asset']['amount']);
        $this->assertArrayNotHasKey(__('report.filter.date_to'), $today['filters']);

        $january = DB::table('fiscal_periods')->where('name', '2026-01')->value('id');
        $period  = $this->sheet(['fiscal_period_id' => $january, 'as_of' => '']);
        $this->assertSame('2026-01-31', $period['filters'][__('report.filter.as_of')]);
        $this->assertArrayNotHasKey(__('report.filter.date_from'), $period['filters']);
        $this->assertSame('1000.0000', $this->rows($period)['total:asset']['amount']);
    }

    public function test_a_date_without_a_fiscal_year_shows_one_unsplit_earnings_line(): void {
        $this->postEntry('1100', '4100', 90, '2027-02-05 05:00:00');
        $this->seedEntries();

        $props = $this->sheet(['as_of' => '2027-03-31', 'compare_as_of' => '2026-03-31']);
        $rows  = $this->rows($props);

        $this->assertSame(['340.0000', null], [$rows['virtual:unsplit_earnings']['amount'], $rows['virtual:unsplit_earnings']['comparative']]);
        $this->assertSame([null, '250.0000'], [$rows['virtual:current_earnings']['amount'], $rows['virtual:current_earnings']['comparative']]);
        $this->assertSame('0.0000', $rows['result:difference']['amount']);
        $this->assertStringContainsString('2027-03-31', (string) $this->notice($props, 'no_fiscal_year'));
        $this->assertSame(['ok', 'ok'], array_column($props['checks'], 'status'));

        $alone = $this->sheet(['as_of' => '2027-03-31', 'compare_as_of' => '']);
        $this->assertSame(['ok', 'skipped'], array_column($alone['checks'], 'status'));
    }

    public function test_the_banners_cover_the_comparative_range(): void {
        $this->seedEntries();
        $pending = GlPostingStatus::create(['referenceable_type' => 'App\\Models\\Tidak\\Ada', 'referenceable_id' => (string) Str::ulid(), 'status' => 'pending']);
        DB::table('gl_posting_statuses')->where('id', $pending->id)->update(['created_at' => '2026-05-10 00:00:00']);
        $journal = $this->postEntry('1100', '4100', 1, '2026-05-11 05:00:00');
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);

        $alone = $this->profit(self::QUARTER + ['compare_from' => '', 'compare_to' => '']);
        $this->assertNull($this->notice($alone, 'posting_lag'));
        $this->assertNull($this->notice($alone, 'compare_legacy_unbalanced'));

        $compared = $this->profit(self::QUARTER + ['compare_from' => '2026-05-01', 'compare_to' => '2026-05-31']);
        $this->assertNotNull($this->notice($compared, 'posting_lag'));
        $this->assertNotNull($this->notice($compared, 'compare_legacy_unbalanced'));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function invalidFilters(): array {
        return [
            'tanggal pembanding tidak sah' => ['reports.incomeStatement', ['compare_from' => '2026-02-30'], 'compare_from'],
            'rentang pembanding terbalik'  => ['reports.incomeStatement', ['compare_from' => '2026-03-02', 'compare_to' => '2026-03-01'], 'compare_to'],
            'rentang terbalik'             => ['reports.incomeStatement', ['date_from' => '2026-03-02', 'date_to' => '2026-03-01'], 'date_to'],
            'suntikan SQL pada tanggal'    => ['reports.balanceSheet', ['as_of' => "2026-01-01' OR 1=1 --"], 'as_of'],
            'tanggal pembanding array'     => ['reports.balanceSheet', ['compare_as_of' => ['2026-01-01']], 'compare_as_of'],
            'pembanding Neraca tidak sah'  => ['reports.balanceSheet', ['compare_as_of' => 'kemarin'], 'compare_as_of'],
            'periode tidak dikenal'        => ['reports.balanceSheet', ['fiscal_period_id' => 'delete'], 'fiscal_period_id'],
            'mata uang lain'               => ['reports.incomeStatement', ['currency' => 'USD'], 'currency'],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('invalidFilters')]
    public function test_invalid_filter_values_are_rejected_and_not_remembered(string $route, array $query, string $field): void {
        $this->actingWithAccess()->get(route($route, $query))->assertSessionHasErrors($field);

        $this->assertNull(session('report_filters.income_statement'));
        $this->assertNull(session('report_filters.balance_sheet'));
        $this->actingWithAccess()->get(route($route))->assertOk();
    }

    /**
     * @return array<string, array{0: array<int|string, mixed>}>
     */
    public static function insufficientGrants(): array {
        return [
            'tanpa izin'                 => [[]],
            'hanya izin Journal'         => [[Journal::class]],
            'hanya izin model baris'     => [[LedgerLineRow::class]],
            'GeneralLedger only_creator' => [[GeneralLedger::class => [true]]],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('insufficientGrants')]
    public function test_pages_exports_and_issue_reports_require_select_on_the_general_ledger(array $grants): void {
        foreach (['reports.incomeStatement', 'reports.balanceSheet'] as $route) {
            $this->actingWithAccess($grants)->get(route($route))->assertForbidden();
        }
        foreach (['income_statement', 'balance_sheet'] as $report) {
            foreach (['csv', 'pdf'] as $format) {
                $this->actingWithAccess($grants)->get(route('reports.export', ['report' => $report, 'format' => $format]))->assertForbidden();
            }
            $this->withCredentials();
            $this->actingWithAccess($grants)->postJson(route('reports.issues.store'), [
                'report' => $report, 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'bs_balanced', 'url' => 'https://erp.test/reports',
            ])->assertForbidden();
        }
    }

    public function test_statements_have_no_recount_endpoint(): void {
        $entry       = fn (string $model, array $actions) => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        $permissions = [GeneralLedger::class => $entry(GeneralLedger::class, ['select']), User::class => $entry(User::class, ['manage_roles'])];

        foreach (['income_statement', 'balance_sheet'] as $report) {
            $this->actingAs($this->user)->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
                ->get(route('reports.recount', ['report' => $report]))->assertNotFound();
        }
    }

    public function test_a_failed_balance_check_can_be_reported(): void {
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        FormatingSeries::ensureExists(Ticket::class, 'Ticket', '#@[yy]/@[iiii]');
        Notification::fake();
        $filters = $this->sheet(self::AS_OF + ['compare_as_of' => '2026-02-28', 'only_active' => '1'])['filters'];

        $this->withCredentials();
        $this->actingWithAccess()->postJson(route('reports.issues.store'), [
            'report' => 'balance_sheet', 'kpi_rows' => 3, 'table_rows' => 3, 'filter' => $filters, 'check' => 'bs_balanced', 'url' => 'https://erp.test/reports/balance-sheet',
        ])->assertCreated();

        $this->assertStringContainsString(__('report.finance.check.bs_balanced.name'), (string) DB::table('ticket_responses')->value('content'));
    }

    public function test_the_csv_export_is_flat_keeps_account_numbers_and_neutralises_formulas(): void {
        $this->seedEntries();
        $this->postEntry('1251.1', '3000', 1200000.5, '2026-02-07 05:00:00');
        $this->setAccount('1100', ['account_name' => '=HYPERLINK("x")']);
        $this->account('6000', '+cmd', null, 'expense', 'debit');

        $csv  = $this->actingWithAccess()->downloadCsv('balance_sheet', self::AS_OF + ['compare_as_of' => '2026-01-31']);
        $rows = collect($this->csvRows($csv))->filter(fn (array $cells) => \count($cells) === 7)->values();

        $this->assertSame([__('report.finance.columns.account_number'), __('report.finance.columns.account_name'), 'Level', __('report.finance.columns.amount'), __('report.finance.columns.comparative'), __('report.finance.columns.difference'), __('report.finance.columns.percent')], $rows[0]);
        $byNumber = $rows->keyBy(0);
        $this->assertSame(['1251.1', '      Peralatan', '3', '1200000.50', '0.00', '1200000.50', ''], $byNumber['1251.1']);
        $this->assertSame(['1100', '\'    =HYPERLINK("x")', '2', '1250.00', '1000.00', '250.00', '25.00'], $byNumber['1100']);
        $byName = $rows->keyBy(1);
        $this->assertSame(['', __('report.finance.statement.result.difference'), '0', '0.00', '0.00', '0.00', ''], $byName[__('report.finance.statement.result.difference')]);
        $this->assertSame('250.00', $byName['  ' . __('report.finance.statement.virtual.current_earnings')][3]);
        $this->assertStringContainsString(__('report.finance.balance_sheet.title'), $csv);

        // Indentasi tidak meloloskan rumus.
        $profit = $this->actingWithAccess()->downloadCsv('income_statement', self::QUARTER);
        $this->assertSame('\'  +cmd', collect($this->csvRows($profit))->filter(fn (array $cells) => \count($cells) === 7)->keyBy(0)['6000'][1]);
    }

    public function test_the_pdf_export_carries_the_banners_checks_and_basic_version_note(): void {
        $this->seedEntries();
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        foreach (['income_statement' => [self::QUARTER, 'pl_earnings'], 'balance_sheet' => [self::AS_OF, 'bs_balanced']] as $report => [$query, $check]) {
            $this->actingWithAccess()->get(route('reports.export', ['report' => $report, 'format' => 'pdf'] + $query))
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');

            $notes = implode("\n", $data['notes']);
            $this->assertStringContainsString(__('report.finance.statement.basic_version'), $notes);
            $this->assertStringContainsString(__('report.finance.notice.projection.unknown'), $notes);
            $this->assertStringContainsString(__("report.finance.check.{$check}.name") . ': ' . __('report.finance.check.status.ok'), $notes);
        }
        $this->assertSame('1.250,00', $data['kpi'][__('report.finance.balance_sheet.kpi.assets')]);
    }
}
