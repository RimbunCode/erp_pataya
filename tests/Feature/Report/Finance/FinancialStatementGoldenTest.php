<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Asset\AssetCategoryAccount;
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
use Illuminate\Support\Facades\DB;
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
        // Kategori arus kas diatur tiap tes lewat `categorize()`; isian seeder diuji di `FinanceDefaultSeedersTest`.
        DB::table('accounts')->update(['cash_flow_category' => null]);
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
        // Pelepasan aset: kunci posting `:disposal:` seperti jurnal `AssetDisposalRule`, uangnya langsung ke kas.
        $this->journal('2026-03-10', ['1211' => 3500, '1120' => 1000, '1110' => -4000, '4310' => -500], postingKey: 'asset:golden-1:disposal:1');
        $this->journal('2026-03-11', ['1211' => 300, '5310' => 100, '1110' => -400], postingKey: 'asset:golden-2:disposal:2');
        $this->mapDisposalAccounts();
    }

    /** Akun harga perolehan, akumulasi penyusutan, dan laba/rugi pelepasan seperti dipetakan pada kategori aset. */
    private function mapDisposalAccounts(): void {
        foreach (['4310', '5310'] as $gainLoss) {
            AssetCategoryAccount::factory()->create([
                'branch_id'                           => $this->branch->id,
                'fixed_asset_account_id'              => $this->coa['1110']->id,
                'accumulated_depreciation_account_id' => $this->coa['1120']->id,
                'gain_loss_disposal_account_id'       => $this->coa[$gainLoss]->id,
            ]);
        }
    }

    /**
     * @param  array<string, int|float>  $lines  nomor akun => nilai; positif debit, negatif kredit
     */
    private function journal(string $date, array $lines, ?string $branchId = null, ?string $postingKey = null, bool $revaluation = false): void {
        $drafts = [];
        foreach ($lines as $number => $amount) {
            $drafts[] = new JournalLineDraft($this->coa[$number]->id, debit: max($amount, 0), credit: max(-$amount, 0));
        }
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse("{$date} 05:00:00"),
            lines: $drafts,
            branchId: $branchId ?? $this->branch->id,
            postingKey: $postingKey,
            isRevaluation: $revaluation,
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

    /**
     * Kategori arus kas diisi di sini seperti yang dilakukan pengguna (D-20).
     *
     * @param  array<string, list<string>>  $overrides  kategori => nomor akun
     */
    private function categorize(array $overrides = []): void {
        $categories = $overrides + [
            'cash'                => ['1211', '1221'],
            'operating'           => ['1231', '1241', '2211', '2310'],
            'non_cash_adjustment' => ['1120'],
            'investing'           => ['1110'],
            'financing'           => ['3110'],
        ];
        foreach ($categories as $category => $numbers) {
            DB::table('accounts')->whereIn('account_number', $numbers)->update(['cash_flow_category' => $category === 'kosong' ? null : $category]);
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function cashFlow(array $query = []): array {
        return $this->actingWithAccess()->reportProps('reports.cashFlow', $query + $this->emptyQuery());
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, string|null> id baris, dengan id akun diganti nomor akunnya => jumlah, urut tampil
     */
    private function cashRows(array $props, string $column = 'amount'): array {
        $rows = [];
        foreach ($props['rows'] as $row) {
            if ($row['kind'] !== 'section') {
                $rows[$row['kind'] === 'account' ? str_replace($row['accountId'], $row['code'], $row['id']) : $row['id']] = $row[$column];
            }
        }

        return $rows;
    }

    public function test_the_cash_flow_matches_the_hand_computed_figures(): void {
        $this->categorize();

        $props = $this->cashFlow(self::FIRST_QUARTER + ['compare_from' => '2025-01-01', 'compare_to' => '2025-12-31']);

        $this->assertSame([
            'virtual:cf_net_profit' => '15800.0000',
            // Laba 500 dan rugi 100 pelepasan aset dikeluarkan dari operasi (IAS 7 par. 20(c)).
            'virtual:cf_disposal_gain' => '-400.0000',
            // Hanya penyusutan 500: akumulasi 1.000 yang keluar saat pelepasan aset ikut hasil pelepasan.
            '1120'               => '500.0000', 'total:cf_non_cash' => '500.0000',
            '1231'               => '-15650.0000', '1241' => '8100.0000', '2211' => '-5000.0000', '2310' => '4950.0000', 'total:cf_working_capital' => '-7600.0000',
            'total:cf_operating' => '8300.0000',
            // Hasil pelepasan = harga jual 3.500 + 300; harga perolehan 4.400 tidak lagi tampil sebagai investasi (1110 tetap
            // ada karena kolom pembanding memuat pembelian 2025).
            '1110'                 => '0.0000', 'virtual:cf_disposal_proceeds' => '3800.0000', 'total:cf_investing' => '3800.0000',
            'total:cf_financing'   => '0.0000',
            'result:cf_activities' => '12100.0000', 'result:cf_cash_change' => '12100.0000',
            'opening:1211'         => '0.0000', 'opening:1221' => '76000.0000', 'total:cf_cash_opening' => '76000.0000',
            'closing:1211'         => '3800.0000', 'closing:1221' => '84300.0000', 'total:cf_cash_closing' => '88100.0000',
        ], array_diff_key($this->cashRows($props), array_flip(['3110'])));

        $previous = $this->cashRows($props, 'comparative');
        $this->assertSame('10000.0000', $previous['virtual:cf_net_profit']);
        $this->assertSame('2000.0000', $previous['1120']);
        $this->assertSame(['-33300.0000', '-22000.0000', '40000.0000', '3300.0000'], [$previous['1231'], $previous['1241'], $previous['2211'], $previous['2310']]);
        $this->assertSame(
            ['0.0000', '-24000.0000', '100000.0000', '76000.0000', '76000.0000', '0.0000', '76000.0000'],
            array_map(fn (string $key) => $previous[$key], ['total:cf_operating', 'total:cf_investing', 'total:cf_financing', 'result:cf_activities', 'result:cf_cash_change', 'total:cf_cash_opening', 'total:cf_cash_closing']),
        );
        $this->assertSame('100000.0000', $previous['3110']);

        $this->assertSame([
            'operating' => '8300.0000', 'investing' => '3800.0000', 'financing' => '0.0000', 'cash_change' => '12100.0000', 'cash_opening' => '76000.0000', 'cash_closing' => '88100.0000',
        ], $this->kpi($props['kpi']));
        $this->assertSame(['cf_cash_change' => 'ok', 'cf_unclassified_detail' => 'ok', 'cf_net_profit' => 'ok'], array_column($props['checks'], 'status', 'key'));
        // Laba bersih sama dengan Laba Rugi, dan saldo kas sama dengan Neraca.
        $this->assertSame($this->kpi($this->incomeStatement(self::FIRST_QUARTER)['kpi'])['net_profit'], '15800.0000');
        $sheet = $this->amounts($this->balanceSheet(['as_of' => '2026-03-31']));
        $this->assertSame(['3800.0000', '84300.0000'], [$sheet['1211'], $sheet['1221']]);
    }

    public function test_an_account_without_a_category_is_listed_as_the_unclassified_difference(): void {
        $this->categorize(['kosong' => ['1110'], 'investing' => []]);

        $props = $this->cashFlow(self::FIRST_QUARTER);
        $rows  = $this->cashRows($props);

        $this->assertSame(['0.0000', '4400.0000', '4400.0000', '7700.0000', '12100.0000'], [
            $rows['total:cf_investing'], $rows['1110'], $rows['total:cf_unclassified'], $rows['result:cf_activities'], $rows['result:cf_cash_change'],
        ]);
        $this->assertSame('4400.0000', $this->kpi($props['kpi'])['unclassified']);

        $check = collect($props['checks'])->firstWhere('key', 'cf_cash_change');
        $this->assertSame(['failed', '12100.0000', '7700.0000'], [$check['status'], $check['expected'], $check['actual']]);
        $this->assertStringContainsString(__('report.finance.check.cf_cash_change.accounts', ['accounts' => '1110']), $check['detail']);

        $notice = collect($props['notices'])->firstWhere('key', 'cash_flow_uncategorized');
        $this->assertStringContainsString('1110', $notice['message']);
        // Akun neraca belum berkategori tetap dilaporkan walau tidak bergerak; akun laba rugi dan induk tidak.
        $this->assertStringContainsString('2212', $notice['message']);
        $this->assertStringNotContainsString('4110', $notice['message']);
        $this->assertStringNotContainsString('1200', $notice['message']);
    }

    /**
     * Keputusan pemilik produk 17 Desember 2026: penyajian ulang pelepasan hanya bila akun aset yang bergerak sudah
     * berkategori; satu akun saja yang belum membuat jurnalnya tidak dicabut dan akunnya tetap menjadi penyebab.
     */
    public function test_the_disposal_is_only_moved_to_investing_when_its_accounts_are_categorized(): void {
        $this->categorize(['kosong' => ['1120'], 'non_cash_adjustment' => []]);

        $props = $this->cashFlow(self::FIRST_QUARTER);
        $rows  = $this->cashRows($props);

        $this->assertArrayNotHasKey('virtual:cf_disposal_proceeds', $rows);
        $this->assertArrayNotHasKey('virtual:cf_disposal_gain', $rows);
        $this->assertSame('4400.0000', $rows['1110']);
        $this->assertSame('-500.0000', $rows['1120']);
        $this->assertStringContainsString('1120', collect($props['notices'])->firstWhere('key', 'cash_flow_uncategorized')['message']);

        $this->categorize();
        $moved = $this->cashRows($this->cashFlow(self::FIRST_QUARTER));
        $this->assertSame(['3800.0000', '-400.0000'], [$moved['virtual:cf_disposal_proceeds'], $moved['virtual:cf_disposal_gain']]);
    }

    /** Per kolom: kolom utama disajikan ulang, kolom pembanding dilewati karena akun pelepasannya belum berkategori. */
    public function test_the_disposal_is_decided_per_column_when_comparing(): void {
        AssetCategoryAccount::factory()->create([
            'branch_id'                           => $this->branch->id,
            'fixed_asset_account_id'              => $this->coa['1241']->id,
            'accumulated_depreciation_account_id' => $this->coa['1120']->id,
            'gain_loss_disposal_account_id'       => $this->coa['4310']->id,
        ]);
        $this->journal('2025-06-01', ['1211' => 100, '1241' => -100], postingKey: 'asset:golden-3:disposal:3');
        $this->categorize(['kosong' => ['1241'], 'operating' => ['1231', '2211', '2310']]);

        $props = $this->cashFlow(self::FIRST_QUARTER + ['compare_from' => '2025-01-01', 'compare_to' => '2025-12-31']);

        $this->assertSame('3800.0000', $this->cashRows($props)['virtual:cf_disposal_proceeds']);
        $this->assertSame('0.0000', $this->cashRows($props, 'comparative')['virtual:cf_disposal_proceeds']);
    }

    public function test_an_account_set_to_none_is_shown_as_unclassified_but_not_as_uncategorized(): void {
        $this->categorize(['none' => ['1110'], 'investing' => []]);

        $props = $this->cashFlow(self::FIRST_QUARTER);

        $this->assertSame('4400.0000', $this->cashRows($props)['total:cf_unclassified']);
        $this->assertSame('failed', collect($props['checks'])->firstWhere('key', 'cf_cash_change')['status']);
        $this->assertStringNotContainsString('1110', collect($props['notices'])->firstWhere('key', 'cash_flow_uncategorized')['message']);
    }

    public function test_without_any_category_nothing_is_guessed_and_cash_accounts_are_only_suggested(): void {
        $props = $this->cashFlow(self::FIRST_QUARTER);
        $rows  = $this->cashRows($props);

        $this->assertSame(['15800.0000', '15800.0000', '0.0000', '-15800.0000', '0.0000'], [
            $rows['virtual:cf_net_profit'], $rows['result:cf_activities'], $rows['result:cf_cash_change'], $rows['total:cf_unclassified'], $rows['total:cf_cash_closing'],
        ]);
        // Akun kas yang belum berkategori ikut tampil sebagai penyebab, bukan dianggap kas.
        $this->assertSame(['-3800.0000', '-8300.0000'], [$rows['1211'], $rows['1221']]);
        $notices = collect($props['notices'])->keyBy('key');
        $this->assertSame(__('report.finance.notice.statement.cash_flow_no_cash_account'), $notices['cash_flow_no_cash_account']['message']);
        $this->assertStringContainsString('1211, 1212, 1221', $notices['cash_flow_cash_suggested']['message']);
        $this->assertStringContainsString(__('report.finance.check.cf_cash_change.no_cash_account'), collect($props['checks'])->firstWhere('key', 'cf_cash_change')['detail']);
        $this->assertSame(0, DB::table('accounts')->whereNotNull('cash_flow_category')->count());
    }

    public function test_the_income_statement_matches_the_hand_computed_figures(): void {
        $props = $this->incomeStatement(self::FIRST_QUARTER);

        // Akun bawaan yang tidak bergerak bernilai nol dan tidak dibandingkan satu per satu.
        $this->assertSame([
            '4000' => '44500.0000', '4100' => '44000.0000', '4110' => '50000.0000', '4120' => '-5000.0000', '4130' => '-1000.0000',
            '4300' => '500.0000', '4310' => '500.0000', 'total:revenue' => '44500.0000',
            // HPP berada di bawah akar Pendapatan, tampil sebagai beban tersendiri (Q-P5-3).
            '4200'                => '27900.0000', '4210' => '27900.0000', 'total:cogs' => '27900.0000',
            'result:gross_profit' => '16600.0000',
            '5000'                => '800.0000', '5100' => '200.0000', '5110' => '200.0000', '5200' => '500.0000', '5210' => '500.0000',
            '5300'                => '100.0000', '5310' => '100.0000', 'total:expense' => '800.0000',
            'result:net_profit'   => '15800.0000',
        ], array_filter($this->amounts($props), static fn (?string $amount): bool => (float) $amount !== 0.0));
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

    /**
     * Penyusutan pada penyesuaian non-kas Arus Kas = beban penyusutan pada Laba Rugi, pada kedua kolom: akumulasi yang
     * keluar saat pelepasan aset tidak ikut (ikut hasil pelepasan).
     */
    public function test_the_depreciation_adjustment_equals_the_depreciation_expense_on_the_income_statement(): void {
        $this->categorize();

        $cash   = $this->cashRows($this->cashFlow(self::FIRST_QUARTER + ['compare_from' => '2025-01-01', 'compare_to' => '2025-12-31']), 'amount');
        $profit = $this->incomeStatement(self::FIRST_QUARTER + ['compare_from' => '2025-01-01', 'compare_to' => '2025-12-31']);

        $this->assertSame('500.0000', $this->amounts($profit)['5210']);
        $this->assertSame($this->amounts($profit)['5210'], $cash['1120']);
        $this->assertSame($this->amounts($profit)['5210'], $cash['total:cf_non_cash']);
        $this->assertSame($this->amounts($profit, 'comparative')['5210'], $this->cashRows($this->cashFlow(self::FIRST_QUARTER + ['compare_from' => '2025-01-01', 'compare_to' => '2025-12-31']), 'comparative')['1120']);
    }

    /**
     * Aditivitas: Laba Rugi dan Arus Kas triwulan I = Januari + Februari + Maret (selain saldo kas awal dan akhir yang
     * bukan mutasi).
     */
    public function test_the_first_quarter_equals_the_sum_of_its_three_months(): void {
        $this->categorize();
        $months = [['2026-01-01', '2026-01-31'], ['2026-02-01', '2026-02-28'], ['2026-03-01', '2026-03-31']];
        $sum    = function (callable $report, array $keys) use ($months): array {
            $total = array_fill_keys($keys, '0.0000');
            foreach ($months as [$from, $to]) {
                $values = $this->kpi($report(['date_from' => $from, 'date_to' => $to])['kpi']);
                foreach ($keys as $key) {
                    $total[$key] = bcadd($total[$key], $values[$key] ?? '0.0000', 4);
                }
            }

            return $total;
        };

        $profitKeys = ['revenue', 'cogs', 'gross_profit', 'expense', 'net_profit'];
        $quarter    = $this->kpi($this->incomeStatement(self::FIRST_QUARTER)['kpi']);
        $this->assertSame(array_intersect_key($quarter, array_flip($profitKeys)), $sum(fn (array $range) => $this->incomeStatement($range), $profitKeys));

        $cashKeys = ['operating', 'investing', 'financing', 'cash_change'];
        $quarter  = $this->kpi($this->cashFlow(self::FIRST_QUARTER)['kpi']);
        $this->assertSame(array_intersect_key($quarter, array_flip($cashKeys)), $sum(fn (array $range) => $this->cashFlow($range), $cashKeys));
        $this->assertSame(['8300.0000', '3800.0000'], [$quarter['operating'], $quarter['investing']]);
    }

    /**
     * Jumlah laporan tiap cabang = laporan semua cabang (Laba Rugi, Neraca, dan Arus Kas, termasuk saldo kas awal dan
     * akhir), pada jurnal acak benih tetap yang memuat jurnal pelepasan aset dan revaluasi kas.
     */
    public function test_the_branch_reports_add_up_to_the_combined_report(): void {
        $this->categorize();
        $this->seedRandomJournals(new Randomizer(new Mt19937(77)), 50, [$this->north->id, $this->south->id, $this->branch->id]);
        $branches = [$this->branch->id, $this->north->id, $this->south->id];
        $range    = ['date_from' => '2026-01-10', 'date_to' => '2026-06-30'];

        $sum = function (callable $report, array $keys) use ($branches): array {
            $total = array_fill_keys($keys, '0.0000');
            foreach ($branches as $branchId) {
                $values = $this->kpi($report($branchId)['kpi']);
                foreach ($keys as $key) {
                    $total[$key] = bcadd($total[$key], $values[$key] ?? '0.0000', 4);
                }
            }

            return $total;
        };

        $profitKeys = ['revenue', 'cogs', 'gross_profit', 'expense', 'net_profit'];
        $combined   = $this->kpi($this->incomeStatement($range)['kpi']);
        $this->assertSame(array_intersect_key($combined, array_flip($profitKeys)), $sum(fn (string $id) => $this->incomeStatement($range + ['branch_id' => $id]), $profitKeys));

        $sheetKeys = ['assets', 'liabilities', 'equity'];
        $sheet     = ['as_of' => '2026-06-30'];
        $combined  = $this->kpi($this->balanceSheet($sheet)['kpi']);
        $this->assertSame(array_intersect_key($combined, array_flip($sheetKeys)), $sum(fn (string $id) => $this->balanceSheet($sheet + ['branch_id' => $id]), $sheetKeys));

        $cashKeys = ['operating', 'investing', 'financing', 'cash_change', 'cash_opening', 'cash_closing'];
        $combined = $this->cashFlow($range);
        $this->assertSame(array_intersect_key($this->kpi($combined['kpi']), array_flip($cashKeys)), $sum(fn (string $id) => $this->cashFlow($range + ['branch_id' => $id]), $cashKeys));
        $this->assertSame([], array_diff(array_column($combined['checks'], 'status'), ['ok']));
        // Pelepasan aset dan revaluasi kas memang ada pada data uji, jadi penyajian ulang ikut terjumlah.
        $ids = array_column($combined['rows'], 'id');
        $this->assertContains('virtual:cf_disposal_proceeds', $ids);
        $this->assertContains('result:cf_fx_effect', $ids);
    }

    /**
     * P-3 untuk Arus Kas: proyeksi `account_balances` memberi baris yang sama dengan agregasi langsung, termasuk
     * penyajian ulang jurnal pelepasan aset dan revaluasi kas (dibaca dari tabel dasar), pada dua kolom.
     */
    public function test_the_cash_flow_from_the_projection_equals_the_direct_aggregation(): void {
        $this->categorize();
        $this->seedRandomJournals(new Randomizer(new Mt19937(31)), 60, [$this->north->id, $this->south->id, $this->branch->id]);
        $query = ['date_from' => '2026-02-03', 'date_to' => '2026-07-17', 'compare_from' => '2025-05-13', 'compare_to' => '2026-01-31'];

        $direct = $this->cashFlow($query);
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $projected = $this->cashFlow($query);

        $this->assertNotContains('projection', array_column($projected['notices'], 'key'));
        $this->assertSame($direct['rows'], $projected['rows']);
        $this->assertSame([], array_diff(array_column($projected['checks'], 'status'), ['ok']));
        $this->assertContains('virtual:cf_disposal_proceeds', array_column($projected['rows'], 'id'));
        $this->assertContains('result:cf_fx_effect', array_column($projected['rows'], 'id'));
    }

    /**
     * Jurnal acak seimbang; tiap beberapa jurnal diberi kunci pelepasan aset (pada akun aset/akumulasi/laba rugi
     * pelepasan) atau penanda revaluasi (pada akun kas), dua jurnal pertama selalu begitu.
     *
     * @param  list<string>  $branchIds
     */
    private function seedRandomJournals(Randomizer $random, int $count, array $branchIds): void {
        $this->journal('2026-02-10', ['1211' => 123.45, '1110' => -123.45], $branchIds[0], 'asset:random:disposal:0');
        $this->journal('2026-02-11', ['1221' => 10, '4310' => -10], $branchIds[1], revaluation: true);
        $postable = ['1110', '1120', '1211', '1221', '1231', '1241', '2211', '2310', '3110', '4110', '4310', '5210', '5310'];
        for ($i = 0; $i < $count; $i++) {
            [$debit, $credit] = array_slice($random->shuffleArray($postable), 0, 2);
            $amount           = $random->getInt(1, 999_999) / 100;
            $date             = sprintf('202%d-%02d-%02d', $random->getInt(5, 6), $random->getInt(1, 12), $random->getInt(1, 28));
            $kind             = $random->getInt(0, 3);
            $this->journal(
                $date,
                [$debit => $amount, $credit => -$amount],
                $branchIds[$random->getInt(0, \count($branchIds) - 1)],
                $kind === 0 ? "asset:random:disposal:{$i}" : null,
                $kind === 1 && \in_array('1211', [$debit, $credit], true),
            );
        }
    }
}
