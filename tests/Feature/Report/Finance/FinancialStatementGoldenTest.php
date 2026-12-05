<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\Currency;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalYear;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Database\Seeders\AccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 5.4: dataset "golden" pada bagan akun bawaan (`AccountSeeder`) dengan angka yang dihitung manual
 * (P-2 Neraca seimbang, P-5 Laba Rugi = Laba Berjalan, akun kontra). Angkanya **belum ditinjau akuntan**.
 *
 * Isi: modal awal, pembelian aset dan persediaan, penjualan dengan PPN terpisah beserta HPP, penerimaan dan pembayaran,
 * retur dan potongan penjualan, penyusutan, penyesuaian stok, dan pelepasan aset (laba dan rugi), pada tahun fiskal
 * 2025 (tanpa jurnal penutup) dan 2026.
 */
class FinancialStatementGoldenTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const FIRST_QUARTER = ['date_from' => '2026-01-01', 'date_to' => '2026-03-31'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpReportContext();
        app(FiscalPeriodService::class)->generateYear(2025);
        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
        $this->seed(AccountSeeder::class);
        $this->coa = Account::query()->get()->keyBy('account_number')->all();

        $this->seedGolden();
    }

    private function seedGolden(): void {
        // Tahun fiskal 2025.
        $this->journal('2025-01-05', ['1221' => 100000, '3110' => -100000]);
        $this->journal('2025-01-10', ['1110' => 24000, '1221' => -24000]);
        $this->journal('2025-02-10', ['1241' => 40000, '2211' => -40000]);
        $this->journal('2025-03-15', ['1231' => 33300, '4110' => -30000, '2310' => -3300]);
        $this->journal('2025-03-15', ['4210' => 18000, '1241' => -18000]);
        $this->journal('2025-12-31', ['5210' => 2000, '1120' => -2000]);
        // Tahun fiskal 2026.
        $this->journal('2026-01-12', ['1221' => 33300, '1231' => -33300]);
        $this->journal('2026-01-20', ['2211' => 25000, '1221' => -25000]);
        $this->journal('2026-01-25', ['1241' => 20000, '2211' => -20000]);
        $this->journal('2026-02-03', ['1231' => 55500, '4110' => -50000, '2310' => -5500]);
        $this->journal('2026-02-03', ['4210' => 31000, '1241' => -31000]);
        $this->journal('2026-02-10', ['4120' => 5000, '2310' => 550, '1231' => -5550]);
        $this->journal('2026-02-10', ['1241' => 3100, '4210' => -3100]);
        $this->journal('2026-02-12', ['4130' => 1000, '1231' => -1000]);
        $this->journal('2026-02-28', ['5210' => 500, '1120' => -500]);
        $this->journal('2026-03-05', ['5110' => 200, '1241' => -200]);
        $this->journal('2026-03-10', ['1211' => 3500, '1120' => 1000, '1110' => -4000, '4310' => -500]);
        $this->journal('2026-03-11', ['1211' => 300, '5310' => 100, '1110' => -400]);
    }

    /**
     * @param  array<string, int|float>  $lines  nomor akun => nilai; positif debit, negatif kredit
     */
    private function journal(string $date, array $lines, ?string $branchId = null): void {
        $drafts = [];
        foreach ($lines as $number => $amount) {
            $drafts[] = new JournalLineDraft($this->coa[$number]->id, debit: max($amount, 0), credit: max(-$amount, 0));
        }
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse("{$date} 05:00:00"),
            lines: $drafts,
            branchId: $branchId ?? $this->branch->id,
        ));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function incomeStatement(array $query = []): array {
        return $this->actingWithAccess()->reportProps('reports.incomeStatement', $query + $this->emptyQuery());
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function balanceSheet(array $query = []): array {
        return $this->actingWithAccess()->reportProps('reports.balanceSheet', $query + ['as_of' => '', 'compare_as_of' => '', 'fiscal_period_id' => '']);
    }

    /** Filter eksplisit kosong, supaya filter permintaan sebelumnya di sesi tidak terbawa. */
    private function emptyQuery(): array {
        return ['date_from' => '', 'date_to' => '', 'compare_from' => '', 'compare_to' => ''];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, string|null> nomor akun (baris akun) atau id baris => jumlah, urut tampil
     */
    private function amounts(array $props, string $column = 'amount'): array {
        $amounts = [];
        foreach ($props['rows'] as $row) {
            if ($row['kind'] !== 'section') {
                $amounts[$row['kind'] === 'account' ? $row['code'] : $row['id']] = $row[$column];
            }
        }

        return $amounts;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, string> kunci => nilai
     */
    private function kpi(array $items): array {
        return array_column($items, 'value', 'key');
    }

    public function test_the_income_statement_matches_the_hand_computed_figures(): void {
        $props = $this->incomeStatement(self::FIRST_QUARTER);

        $this->assertSame([
            '4000' => '44500.0000', '4100' => '44000.0000', '4110' => '50000.0000', '4120' => '-5000.0000', '4130' => '-1000.0000',
            '4300' => '500.0000', '4310' => '500.0000', 'total:revenue' => '44500.0000',
            // HPP berada di bawah akar Pendapatan, tampil sebagai beban tersendiri (Q-P5-3).
            '4200'                => '27900.0000', '4210' => '27900.0000', 'total:cogs' => '27900.0000',
            'result:gross_profit' => '16600.0000',
            '5000'                => '800.0000', '5100' => '200.0000', '5110' => '200.0000', '5200' => '500.0000', '5210' => '500.0000',
            '5300'                => '100.0000', '5310' => '100.0000', 'total:expense' => '800.0000',
            'result:net_profit'   => '15800.0000',
        ], $this->amounts($props));
        $this->assertSame(
            ['revenue' => '44500.0000', 'cogs' => '27900.0000', 'gross_profit' => '16600.0000', 'expense' => '800.0000', 'net_profit' => '15800.0000'],
            $this->kpi($props['kpi']),
        );
        $this->assertSame(['pl_earnings' => 'ok'], array_column($props['checks'], 'status', 'key'));
        // Bagan akun bawaan pemasangan baru: HPP bersaldo normal debit, tanpa peringatan (keputusan 5 Desember 2026).
        $this->assertSame(['projection'], array_column($props['notices'], 'key'));
        $this->assertSame(['2026-01-01', '2026-03-31', ''], [$props['ledgerQuery']['date_from'], $props['ledgerQuery']['date_to'], $props['ledgerQuery']['account_id']]);

        // Induk selalu sebelum anaknya, dan anak menunjuk induk yang tampil.
        $seen = [null => true];
        foreach ($props['rows'] as $row) {
            $this->assertArrayHasKey((string) $row['parentId'], $seen, $row['label']);
            $seen[$row['id']] = true;
        }
    }

    /** Pemasangan lama tetap bersaldo normal kredit pada HPP: angkanya sama, hanya ditambah peringatan (U-5-12). */
    public function test_a_credit_normal_cost_of_goods_sold_account_is_still_presented_as_an_expense(): void {
        Account::query()->whereIn('account_number', ['4200', '4210'])->update(['balance_type' => 'credit']);

        $props = $this->incomeStatement(self::FIRST_QUARTER);

        $this->assertSame(['27900.0000', '15800.0000'], [$this->amounts($props)['4210'], $this->amounts($props)['result:net_profit']]);
        $this->assertSame(['projection', 'cogs_credit_normal'], array_column($props['notices'], 'key'));
        $this->assertStringContainsString('4210', $props['notices'][1]['message']);
    }

    public function test_the_income_statement_compares_two_ranges_and_may_cross_fiscal_years(): void {
        $props = $this->incomeStatement(['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'compare_from' => '2026-02-01', 'compare_to' => '2026-02-28']);
        $rows  = array_column($props['rows'], null, 'id')['result:net_profit'];

        $this->assertSame(['200.0000', '15600.0000', '-15400.0000', '-98.72'], [$rows['amount'], $rows['comparative'], $rows['difference'], $rows['percent']]);
        // Pembanding nol: tanpa persen.
        $cogs = array_column($props['rows'], null, 'id')['total:cogs'];
        $this->assertSame(['0.0000', '27900.0000', '-100.00'], [$cogs['amount'], $cogs['comparative'], $cogs['percent']]);
        $reversed = $this->incomeStatement(['date_from' => '2026-02-01', 'date_to' => '2026-02-28', 'compare_from' => '2026-03-01', 'compare_to' => '2026-03-31']);
        $this->assertNull(array_column($reversed['rows'], null, 'id')['total:cogs']['percent']);
        $this->assertSame('2026-02-01 s.d. 2026-02-28', $props['columns']['comparative']);
        $this->assertSame('ok', $props['checks'][0]['status']);

        $crossing = $this->incomeStatement(['date_from' => '2025-03-01', 'date_to' => '2026-02-28']);
        $this->assertSame(
            ['revenue' => '74000.0000', 'cogs' => '45900.0000', 'gross_profit' => '28100.0000', 'expense' => '2500.0000', 'net_profit' => '25600.0000'],
            $this->kpi($crossing['kpi']),
        );
        $this->assertSame('ok', $crossing['checks'][0]['status']);
    }

    public function test_the_balance_sheet_matches_the_hand_computed_figures_on_two_dates(): void {
        $props = $this->balanceSheet(['as_of' => '2026-03-31', 'compare_as_of' => '2025-12-31']);

        $current = $this->amounts($props);
        $this->assertSame(
            ['18100.0000', '19600.0000', '-1500.0000', '3800.0000', '84300.0000', '48950.0000', '13900.0000', '169050.0000'],
            array_map(fn (string $key) => $current[$key], ['1100', '1110', '1120', '1211', '1221', '1231', '1241', 'total:asset']),
        );
        $this->assertSame(
            ['35000.0000', '8250.0000', '43250.0000', '100000.0000', '10000.0000', '15800.0000', '125800.0000', '169050.0000', '0.0000'],
            array_map(fn (string $key) => $current[$key], ['2211', '2310', 'total:liability', '3110', 'virtual:retained_earnings', 'virtual:current_earnings', 'total:equity', 'result:liabilities_equity', 'result:difference']),
        );
        // Akun laba rugi tidak tampil satu per satu di Neraca.
        $this->assertArrayNotHasKey('4110', $current);

        $before = $this->amounts($props, 'comparative');
        $this->assertSame(
            ['153300.0000', '43300.0000', '100000.0000', '0.0000', '10000.0000', '110000.0000', '0.0000'],
            array_map(fn (string $key) => $before[$key], ['total:asset', 'total:liability', '3110', 'virtual:retained_earnings', 'virtual:current_earnings', 'total:equity', 'result:difference']),
        );
        $assets = array_column($props['rows'], null, 'id')['total:asset'];
        $this->assertSame(['15750.0000', '10.27'], [$assets['difference'], $assets['percent']]);
        $this->assertSame(['bs_balanced' => 'ok', 'bs_current_earnings' => 'ok'], array_column($props['checks'], 'status', 'key'));
        $this->assertSame(['assets' => '169050.0000', 'liabilities' => '43250.0000', 'equity' => '125800.0000', 'difference' => '0.0000'], $this->kpi($props['kpi']));
        $this->assertSame(['projection'], array_column($props['notices'], 'key'));
        $this->assertSame(['', '2026-03-31'], [$props['ledgerQuery']['date_from'], $props['ledgerQuery']['date_to']]);
    }

    /** Belum ada jurnal penutup: status tahun fiskal tidak boleh mengeluarkan labanya dari Neraca. */
    public function test_a_closed_fiscal_year_without_closing_entries_stays_in_retained_earnings(): void {
        FiscalYear::query()->where('name', '2025')->first()->forceFill(['status' => FiscalYear::STATUS_CLOSED])->save();

        $current = $this->amounts($this->balanceSheet(['as_of' => '2026-03-31']));

        $this->assertSame(['10000.0000', '0.0000'], [$current['virtual:retained_earnings'], $current['result:difference']]);
    }

    /**
     * P-5 lewat kedua halaman: laba bersih suatu rentang = perubahan (Laba Berjalan + Laba Ditahan) pada Neraca, juga
     * melintasi tahun fiskal; sejak awal tahun fiskal sama dengan Laba Berjalan.
     */
    public function test_the_net_profit_equals_the_change_in_earnings_on_the_balance_sheet(): void {
        $unclosed = function (string $day): string {
            $rows = $this->amounts($this->balanceSheet(['as_of' => $day]));

            return bcadd($rows['virtual:retained_earnings'], $rows['virtual:current_earnings'], 4);
        };

        foreach ([['2026-01-01', '2026-02-09'], ['2026-02-10', '2026-03-31'], ['2025-03-15', '2026-02-28']] as [$from, $to]) {
            $net = $this->kpi($this->incomeStatement(['date_from' => $from, 'date_to' => $to])['kpi'])['net_profit'];
            $day = CarbonImmutable::parse($from)->subDay()->toDateString();

            $this->assertSame(bcsub($unclosed($to), $unclosed($day), 4), $net, "{$from}..{$to}");
        }
        foreach (['2025-06-30', '2026-02-28', '2026-03-31'] as $day) {
            $net = $this->kpi($this->incomeStatement(['date_from' => substr($day, 0, 4) . '-01-01', 'date_to' => $day])['kpi'])['net_profit'];

            $this->assertSame($net, $this->amounts($this->balanceSheet(['as_of' => $day]))['virtual:current_earnings'], $day);
        }
    }

    /**
     * P-2 dan P-5 pada jurnal acak (benih tetap), lewat agregasi langsung dan lewat proyeksi.
     */
    public function test_random_journals_keep_the_balance_sheet_balanced_on_both_sources(): void {
        $random   = new Randomizer(new Mt19937(23));
        $postable = ['1110', '1120', '1211', '1221', '1231', '1241', '2211', '2310', '3110', '4110', '4120', '4210', '4310', '5110', '5210', '5310'];
        for ($i = 0; $i < 60; $i++) {
            [$debit, $credit] = array_slice($random->shuffleArray($postable), 0, 2);
            $amount           = $random->getInt(1, 9_999_999) / 100;
            $date             = sprintf('202%d-%02d-%02d', $random->getInt(5, 6), $random->getInt(1, 12), $random->getInt(1, 28));
            $this->journal($date, [$debit => $amount, $credit => -$amount], [$this->north, $this->south][$random->getInt(0, 1)]->id);
        }
        $sheet  = ['as_of' => '2026-07-17', 'compare_as_of' => '2025-08-09'];
        $profit = ['date_from' => '2025-05-13', 'date_to' => '2026-07-17'];

        $direct = [$this->balanceSheet($sheet), $this->incomeStatement($profit)];
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $projected = [$this->balanceSheet($sheet), $this->incomeStatement($profit)];

        $this->assertNotContains('projection', array_column($projected[0]['notices'], 'key'));
        foreach ([0, 1] as $report) {
            $this->assertSame($direct[$report]['rows'], $projected[$report]['rows']);
            foreach ([$direct[$report], $projected[$report]] as $props) {
                $this->assertSame([], array_diff(array_column($props['checks'], 'status'), ['ok']));
            }
        }
        $this->assertSame(['0.0000', '0.0000'], [$this->amounts($projected[0])['result:difference'], $this->amounts($projected[0], 'comparative')['result:difference']]);
    }

    public function test_a_branch_user_only_sees_the_active_branch_on_both_statements_and_their_exports(): void {
        $this->journal('2026-03-20', ['1211' => 777, '4110' => -777], $this->north->id);
        $this->journal('2026-03-21', ['1211' => 888, '4110' => -888], $this->south->id);
        $north = fn () => $this->actingWithAccess(current: $this->north, branches: [$this->north]);
        $query = ['branch_id' => $this->south->id];

        $profit = $north()->reportProps('reports.incomeStatement', self::FIRST_QUARTER + $query);
        $sheet  = $north()->reportProps('reports.balanceSheet', ['as_of' => '2026-03-31'] + $query);
        $this->assertSame('777.0000', $this->kpi($profit['kpi'])['net_profit']);
        $this->assertSame(['777.0000', '0.0000'], [$this->kpi($sheet['kpi'])['assets'], $this->kpi($sheet['kpi'])['difference']]);
        $this->assertSame((string) $this->north->id, $profit['ledgerQuery']['branch_id']);
        $this->assertNotContains('branch_id', array_column($sheet['filterFields'], 'key'));

        foreach (['income_statement' => self::FIRST_QUARTER, 'balance_sheet' => ['as_of' => '2026-03-31']] as $report => $range) {
            $north();
            $csv = $this->downloadCsv($report, $range + $query);
            $this->assertStringContainsString('777.00', $csv);
            $this->assertStringNotContainsString('888.00', $csv);
            $this->assertStringNotContainsString('100000.00', $csv);
        }

        $foreign = fn () => $this->actingWithAccess(current: $this->south, branches: [$this->north]);
        foreach (['reports.incomeStatement', 'reports.balanceSheet'] as $route) {
            $foreign()->get(route($route))->assertForbidden();
        }
        foreach (['income_statement', 'balance_sheet'] as $report) {
            foreach (['csv', 'pdf'] as $format) {
                $foreign()->get(route('reports.export', ['report' => $report, 'format' => $format]))->assertForbidden();
            }
        }
    }
}
