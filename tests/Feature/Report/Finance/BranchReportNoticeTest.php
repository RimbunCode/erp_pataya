<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Peringatan bahwa laporan keuangan per cabang belum memuat jurnal otomatis (Finance Fase 5, keputusan 6 Desember
 * 2026; kebenaran pernyataannya diuji `AutomaticJournalBranchTest`).
 */
class BranchReportNoticeTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const RANGE = ['date_from' => '2026-01-01', 'date_to' => '2026-03-31'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpLedgerReports();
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

    #[DataProvider('reports')]
    public function test_a_branch_report_warns_on_the_page_and_in_the_pdf_that_automatic_journals_are_missing(string $route, string $export): void {
        $warning = __('report.finance.notice.branch_incomplete');
        foreach (['faktur', 'pembayaran', 'pengiriman dan penerimaan barang', 'stok', 'aset', 'reklasifikasi alokasi', 'gabungan'] as $words) {
            $this->assertStringContainsString($words, $warning);
        }
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        foreach ([[$this->north->id, true], ['', false]] as [$branch, $expected]) {
            $query   = $this->query($export) + ['branch_id' => $branch];
            $notices = array_column($this->actingWithAccess()->reportProps($route, $query)['notices'], 'message', 'key');
            $this->actingWithAccess()->get(route('reports.export', ['report' => $export, 'format' => 'pdf'] + $query))->assertOk();

            $this->assertSame($expected ? $warning : null, $notices['branch_incomplete'] ?? null);
            $this->assertSame($expected, \in_array($warning, $data['notes'], true));
        }
    }

    /** Pengguna yang cabang aktifnya bukan cabang utama selalu melihat laporan per cabang. */
    public function test_a_user_limited_to_a_branch_sees_the_warning_without_choosing_a_branch(): void {
        $props = $this->actingWithAccess([GeneralLedger::class], $this->north, [$this->north])->reportProps('reports.trialBalance', self::RANGE);

        $this->assertContains('branch_incomplete', array_column($props['notices'], 'key'));
    }

    /** Hanya CSV Arus Kas yang sudah punya baris keterangan; susunan CSV laporan lain tidak berubah. */
    #[DataProvider('reports')]
    public function test_only_the_cash_flow_csv_carries_the_warning(string $route, string $export): void {
        $warning = [__('report.finance.notice.branch_incomplete')];
        $branch  = $this->csvRows($this->actingWithAccess()->downloadCsv($export, $this->query($export) + ['branch_id' => $this->north->id]));
        $all     = $this->csvRows($this->actingWithAccess()->downloadCsv($export, $this->query($export) + ['branch_id' => '']));

        $this->assertSame($export === 'cash_flow', \in_array($warning, $branch, true));
        $this->assertNotContains($warning, $all);
        // Baris kosong pemisah sesudah keterangan tetap pada tempatnya: filter, (keterangan), kosong.
        if ($export !== 'cash_flow') {
            $this->assertSame([null], $branch[3]);
        }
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
}
