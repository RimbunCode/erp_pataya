<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Report\Finance\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Membangun ulang proyeksi saldo akun dari ledger (Finance Fase 5, Task 2.4, Requirement 3.4). Idempoten dan per
 * potongan akun; aman dijalankan saat aplikasi berjalan (akun potongan yang sedang dikerjakan dikunci sebentar).
 */
class RebuildBalancesCommand extends Command {
    protected $signature = 'finance:rebuild-balances
        {--from= : Hanya periode fiskal yang bersinggungan sejak tanggal ini (Y-m-d)}
        {--to= : Hanya periode fiskal yang bersinggungan sampai tanggal ini (Y-m-d)}
        {--dry-run : Hitung kelompok yang berbeda tanpa menulis}
        {--chunk=50 : Jumlah akun per transaksi}';
    protected $description = 'Membangun ulang proyeksi saldo akun (account_balances) dari baris jurnal';

    public function handle(AccountBalanceProjector $projector): int {
        $from = $this->date('from');
        $to   = $this->date('to');
        if ($from === false || $to === false) {
            $this->error('Tanggal harus berformat Y-m-d.');

            return self::INVALID;
        }
        if ($from !== null && $to !== null && $from->greaterThan($to)) {
            $this->error('--from tidak boleh sesudah --to.');

            return self::INVALID;
        }

        $report = $projector->rebuild($from, $to, (bool) $this->option('dry-run'), max(1, (int) $this->option('chunk')));

        $this->table(['Item', 'Jumlah'], [
            ['Akun diperiksa', $report->accounts],
            ['Kelompok yang berbeda dari ledger', $report->differences],
            ['Kelompok ditulis', $report->written],
            ['Kelompok tanpa baris ledger dibuang', $report->removed],
            ['Baris ledger tanpa periode fiskal (seluruh ledger)', $report->linesWithoutPeriod],
            ['Akun dengan cermin balance_amount berbeda dari ledger', $report->mirrorDifferences],
            ['Akun dengan cermin balance_amount ditulis ulang', $report->mirrorWritten],
        ]);

        $this->info($report->dryRun
            ? 'Dry-run: tidak ada yang diubah.'
            : 'Selesai. Jalankan "php artisan finance:reconcile-balances" agar laporan kembali memakai proyeksi.');

        return self::SUCCESS;
    }

    /**
     * @return CarbonImmutable|false|null null bila opsi kosong, false bila formatnya salah
     */
    private function date(string $option): CarbonImmutable|false|null {
        $value = $this->option($option);
        if ($value === null || $value === '') {
            return null;
        }

        return DateRange::isDay((string) $value) ? CarbonImmutable::parse((string) $value) : false;
    }
}
