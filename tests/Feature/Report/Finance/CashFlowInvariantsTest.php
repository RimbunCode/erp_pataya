<?php

namespace Tests\Feature\Report\Finance;

use App\Events\Asset\AssetSoldViaInvoice;
use App\Listeners\Asset\Rental\PostAssetDisposalGainLoss;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 6.4 dan 5.4 (keputusan pemilik produk 14 Desember 2026): invarian Arus Kas yang tidak dapat
 * dibuktikan oleh dataset golden berjurnal kas langsung: penjualan aset (jurnal pelepasan nyata dari
 * `AssetDisposalRule`; jurnal Sales Invoice dan pelunasan piutang disimulasikan lewat `JournalService`), rekonsiliasi ekuitas dengan setoran modal dan prive,
 * serta pengaruh kurs terhadap kas (IAS 7 par. 28) dari jurnal revaluasi.
 */
class CashFlowInvariantsTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, BuildsLedgerReports, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpReportContext([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class]);
    }

    /**
     * @param  array<string, int|float>  $lines  nomor akun => nilai; positif debit, negatif kredit
     */
    private function journal(string $date, array $lines, bool $revaluation = false): Journal {
        $drafts = [];
        foreach ($lines as $number => $amount) {
            $drafts[] = new JournalLineDraft($this->coa[$number]->id, debit: max($amount, 0), credit: max(-$amount, 0));
        }

        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse("{$date} 05:00:00"),
            lines: $drafts,
            branchId: $this->branch->id,
            isRevaluation: $revaluation,
        ));
    }

    /**
     * @param  array<string, string>  $categories  nomor akun => kategori arus kas
     */
    private function categorize(array $categories): void {
        foreach ($categories as $number => $category) {
            DB::table('accounts')->where('account_number', $number)->update(['cash_flow_category' => $category]);
        }
    }

    /**
     * @param  array<string, mixed>  $range
     * @return array<string, string|null> id baris => jumlah
     */
    private function cashFlow(array $range): array {
        $props = $this->actingWithAccess([GeneralLedger::class])->reportProps('reports.cashFlow', $range + ['compare_from' => '', 'compare_to' => '']);
        // P-9: jumlah ketiga aktivitas dan pengaruh kurs = perubahan kas, tanpa selisih belum terklasifikasi.
        $this->assertSame(['cf_cash_change' => 'ok', 'cf_unclassified_detail' => 'ok', 'cf_net_profit' => 'ok'], array_column($props['checks'], 'status', 'key'));

        return array_column($props['rows'], 'amount', 'id');
    }

    /**
     * Menjual aset: HANYA jurnal pelepasan yang nyata (dibuat `AssetDisposalRule` lewat listener, dengan kunci posting dan
     * akun kategori aset sungguhan). Jurnal Sales Invoice (piutang/pendapatan) dan pelunasannya (kas/piutang) disimulasikan
     * lewat `JournalService`, bukan posting Sales Invoice atau Payment Entry.
     *
     * @return array{proceeds: float, cost: float, gain: float}
     */
    private function sellAnAsset(string $saleDate, ?string $paymentDate): array {
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $revenue    = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $capital    = $this->makeAccount('3000', 'Modal', 'equity', 'credit');
        $this->enableEnginePosting(['receivable' => $receivable, 'revenue' => $revenue]);
        ['asset' => $asset, 'fixed' => $fixed, 'accum' => $accum, 'gainLoss' => $gainLoss] = $this->makeAssetWithAccounts();
        foreach ([$receivable, $revenue, $cash, $capital] as $account) {
            $this->coa[$account->account_number] = $account;
        }
        $this->coa['1500'] = $fixed;
        $this->coa['1590'] = $accum;
        $this->coa['7100'] = $gainLoss;
        $this->categorize(['1100' => 'cash', '1200' => 'operating', '1500' => 'investing', '1590' => 'non_cash_adjustment', '3000' => 'financing']);

        $cost = (float) $asset->total_asset_cost;
        $this->journal('2026-01-02', ['1100' => $cost, '3000' => -$cost]);
        $this->journal('2026-01-03', ['1500' => $cost, '1100' => -$cost]);

        $item = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 1500]);
        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($item, CarbonImmutable::parse("{$saleDate} 05:00:00")));

        $lines    = DB::table('general_ledgers as gl')->join('journals as j', 'j.id', '=', 'gl.journal_id')->where('j.posting_key', 'like', '%:disposal:%')->get(['gl.account_id', 'gl.debit', 'gl.credit']);
        $debited  = fn (string $id): float => (float) $lines->firstWhere('account_id', $id)?->debit;
        $credited = fn (string $id): float => (float) $lines->firstWhere('account_id', $id)?->credit;
        $proceeds = $debited($revenue->id);
        $gain     = $credited($gainLoss->id) - $debited($gainLoss->id);
        $this->assertGreaterThan(0, $proceeds);

        // Jurnal Sales Invoice (tidak diubah pelepasan) dan pelunasan piutangnya.
        $this->journal($saleDate, ['1200' => $proceeds, '4000' => -$proceeds]);
        if ($paymentDate !== null) {
            $this->journal($paymentDate, ['1100' => $proceeds, '1200' => -$proceeds]);
        }

        return ['proceeds' => $proceeds, 'cost' => $credited($fixed->id), 'gain' => $gain];
    }

    /** Hasil penjualan aset (harga jual) menjadi investasi, bukan harga perolehan dan bukan laba di operasi. */
    public function test_a_real_asset_sale_is_reported_as_investing_proceeds_once_paid(): void {
        ['proceeds' => $proceeds, 'cost' => $cost, 'gain' => $gain] = $this->sellAnAsset('2026-03-10', '2026-03-20');

        $rows = $this->cashFlow(['date_from' => '2026-01-01', 'date_to' => '2026-03-31']);

        $number = fn (float $amount): string => number_format($amount, 4, '.', '');
        // Laba bersih memuat laba pelepasan, lalu dikeluarkan dari operasi; pembelian aset 1.000 dan hasil jual terpisah.
        $this->assertSame($number($gain), $rows['virtual:cf_net_profit']);
        $this->assertSame($number(-$gain), $rows['virtual:cf_disposal_gain']);
        $this->assertSame($number($proceeds), $rows['virtual:cf_disposal_proceeds']);
        $this->assertSame($number($proceeds - $cost), $rows['total:cf_investing']);
        $this->assertSame('0.0000', $rows['total:cf_operating']);
        $this->assertSame($rows['result:cf_activities'], $rows['result:cf_cash_change']);
        $this->assertSame($number($proceeds), $rows['result:cf_cash_change']);
        $this->assertArrayNotHasKey('total:cf_unclassified', $rows);
    }

    /** Piutang penjualan aset belum dilunasi: investasi melebihi uang diterima, operasi lebih kecil sebesar piutang. */
    public function test_an_unpaid_asset_sale_shows_the_receivable_in_operating_activities(): void {
        ['proceeds' => $proceeds] = $this->sellAnAsset('2026-03-10', null);

        $rows = $this->cashFlow(['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);

        $number = fn (float $amount): string => number_format($amount, 4, '.', '');
        $this->assertSame($number($proceeds), $rows['virtual:cf_disposal_proceeds']);
        $this->assertSame($number(-$proceeds), $rows['total:cf_working_capital']);
        $this->assertSame($number(-$proceeds), $rows['total:cf_operating']);
        $this->assertSame('0.0000', $rows['result:cf_cash_change']);
        $this->assertSame('0.0000', $rows['result:cf_activities']);
    }

    /** Penjualan lintas bulan: bulan penjualan dan bulan pelunasan sama-sama konsisten, dan jumlahnya sama dengan gabungan. */
    public function test_a_sale_paid_in_a_later_month_adds_up_over_the_months(): void {
        $this->sellAnAsset('2026-03-10', '2026-04-05');

        $march = $this->cashFlow(['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
        $april = $this->cashFlow(['date_from' => '2026-04-01', 'date_to' => '2026-04-30']);
        $both  = $this->cashFlow(['date_from' => '2026-03-01', 'date_to' => '2026-04-30']);

        foreach (['total:cf_operating', 'total:cf_investing', 'total:cf_financing', 'result:cf_cash_change', 'virtual:cf_disposal_proceeds'] as $key) {
            $this->assertSame(
                (string) bcadd($march[$key] ?? '0', $april[$key] ?? '0', 4),
                $both[$key] ?? '0.0000',
                $key,
            );
        }
        $this->assertSame($march['virtual:cf_disposal_proceeds'], $both['virtual:cf_disposal_proceeds']);
        $this->assertArrayNotHasKey('virtual:cf_disposal_proceeds', $april);
    }

    /**
     * Perubahan ekuitas pada Neraca = laba bersih + setoran modal - prive pada rentang (P-5 diperluas), dan Arus Kas
     * mencatat setoran dan prive sebagai pendanaan.
     */
    public function test_the_change_in_equity_equals_profit_plus_contributions_less_drawings(): void {
        $this->account('1100', 'Kas', null, 'asset', 'debit');
        $this->account('3000', 'Modal', null, 'equity', 'credit');
        $this->account('3200', 'Prive', null, 'equity', 'debit');
        $this->account('4100', 'Penjualan', null, 'income', 'credit');
        $this->account('5100', 'Beban', null, 'expense', 'debit');
        $this->categorize(['1100' => 'cash', '3000' => 'financing', '3200' => 'financing']);

        $this->journal('2025-12-01', ['1100' => 700, '3000' => -700]);
        $this->journal('2026-01-05', ['1100' => 1000, '3000' => -1000]);
        $this->journal('2026-01-20', ['1100' => 500, '4100' => -500]);
        $this->journal('2026-02-10', ['5100' => 120, '1100' => -120]);
        $this->journal('2026-02-25', ['3200' => 150, '1100' => -150]);
        $this->journal('2026-03-15', ['1100' => 300, '3000' => -300]);
        $this->journal('2026-03-20', ['3200' => 50, '1100' => -50]);

        $equity = function (string $asOf): string {
            $props = $this->actingWithAccess([GeneralLedger::class])->reportProps('reports.balanceSheet', ['as_of' => $asOf, 'compare_as_of' => '', 'fiscal_period_id' => '']);

            return array_column($props['kpi'], 'value', 'key')['equity'];
        };
        $profit = array_column($this->actingWithAccess([GeneralLedger::class])->reportProps('reports.incomeStatement', ['date_from' => '2026-01-01', 'date_to' => '2026-03-31', 'compare_from' => '', 'compare_to' => ''])['kpi'], 'value', 'key')['net_profit'];

        // Laba 500 - 120 = 380; setoran 1.000 + 300; prive 150 + 50: perubahan ekuitas 380 + 1.300 - 200.
        $this->assertSame('380.0000', $profit);
        $this->assertSame('1480.0000', bcsub($equity('2026-03-31'), $equity('2025-12-31'), 4));

        $rows = $this->cashFlow(['date_from' => '2026-01-01', 'date_to' => '2026-03-31']);
        $this->assertSame('1100.0000', $rows['total:cf_financing']);
        $this->assertSame(bcadd($profit, '1100', 4), $rows['result:cf_cash_change']);
    }

    /**
     * Revaluasi kas valas (IAS 7 par. 28): selisih kurs belum terealisasi pada akun kas dikeluarkan dari operasi dan
     * tampil sebagai baris tersendiri di luar tiga aktivitas; pembaliknya pada bulan berikutnya sebaliknya. Revaluasi
     * piutang tidak disentuh. Jumlah tiga aktivitas ditambah pengaruh kurs tetap sama dengan perubahan kas (P-9).
     */
    public function test_the_revaluation_of_foreign_cash_is_shown_as_the_effect_of_exchange_rates_on_cash(): void {
        $this->account('1100', 'Kas USD', null, 'asset', 'debit');
        $this->account('1200', 'Piutang USD', null, 'asset', 'debit');
        $this->account('3000', 'Modal', null, 'equity', 'credit');
        $this->account('4100', 'Penjualan', null, 'income', 'credit');
        $this->account('4900', 'Selisih Kurs Belum Terealisasi', null, 'income', 'credit');
        $this->categorize(['1100' => 'cash', '1200' => 'operating', '3000' => 'financing']);

        $this->journal('2026-01-02', ['1100' => 1000, '3000' => -1000]);
        $this->journal('2026-01-10', ['1200' => 400, '4100' => -400]);
        $revaluation = $this->journal('2026-01-31', ['1100' => 60, '1200' => 30, '4900' => -90], revaluation: true);
        app(JournalReversalService::class)->reverse($revaluation, CarbonImmutable::parse('2026-02-01 05:00:00'), allowSoftClosed: true);
        $this->journal('2026-02-15', ['1100' => 400, '1200' => -400]);

        $january = $this->cashFlow(['date_from' => '2026-01-01', 'date_to' => '2026-01-31']);
        // Laba 400 + 90 (selisih kurs), dikurangi 60 yang berupa kas valas; piutang +30 netral terhadap labanya.
        $this->assertSame(['490.0000', '-60.0000', '60.0000', '-430.0000', '0.0000'], [
            $january['virtual:cf_net_profit'], $january['virtual:cf_fx_adjustment'], $january['result:cf_fx_effect'], $january['total:cf_working_capital'], $january['total:cf_operating'],
        ]);
        $this->assertSame('1060.0000', $january['result:cf_cash_change']);
        $this->assertSame('1000.0000', $january['result:cf_activities']);

        $kpi = fn (string $from, string $to): array => array_column($this->actingWithAccess([GeneralLedger::class])->reportProps('reports.cashFlow', ['date_from' => $from, 'date_to' => $to, 'compare_from' => '', 'compare_to' => ''])['kpi'], 'value', 'key');
        $this->assertSame('60.0000', $kpi('2026-01-01', '2026-01-31')['fx_effect']);
        $this->assertArrayNotHasKey('fx_effect', $kpi('2026-01-01', '2026-02-28'));
        // Label KPI terpasang (bukan kunci mentah) pada CSV, id dan en.
        $csv = $this->downloadCsv('cash_flow', ['date_from' => '2026-01-01', 'date_to' => '2026-01-31']);
        $this->assertStringContainsString(__('report.finance.cash_flow.kpi.fx_effect'), $csv);
        $this->assertStringNotContainsString('report.finance.cash_flow.kpi.fx_effect', $csv);
        $this->assertSame('Effect of Exchange Rates on Cash', __('report.finance.cash_flow.kpi.fx_effect', [], 'en'));

        $february = $this->cashFlow(['date_from' => '2026-02-01', 'date_to' => '2026-02-28']);
        $this->assertSame(['-90.0000', '60.0000', '-60.0000', '400.0000', '340.0000'], [
            $february['virtual:cf_net_profit'], $february['virtual:cf_fx_adjustment'], $february['result:cf_fx_effect'], $february['total:cf_operating'], $february['result:cf_cash_change'],
        ]);

        // Kedua bulan sekaligus: revaluasi dan pembaliknya saling meniadakan, tanpa baris pengaruh kurs.
        $both = $this->cashFlow(['date_from' => '2026-01-01', 'date_to' => '2026-02-28']);
        $this->assertArrayNotHasKey('result:cf_fx_effect', $both);
        $this->assertArrayNotHasKey('virtual:cf_fx_adjustment', $both);
        $this->assertSame($both['result:cf_cash_change'], $both['result:cf_activities']);
    }
}
