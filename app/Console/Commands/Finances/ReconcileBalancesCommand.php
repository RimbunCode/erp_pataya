<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Ledger\AccountBalanceReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Membandingkan proyeksi saldo dengan agregasi langsung ledger (Finance Fase 5, Task 2.4, Requirement 3.6-3.8).
 * Dijadwalkan harian di `routes/console.php`. Hasilnya menentukan apakah pembaca saldo boleh memakai proyeksi; keluar
 * non-nol dan mencatat peringatan bila ada selisih.
 */
class ReconcileBalancesCommand extends Command {
    protected $signature = 'finance:reconcile-balances
        {--limit=20 : Maksimum contoh selisih}
        {--chunk=200 : Jumlah akun per potongan}';
    protected $description = 'Memeriksa proyeksi saldo akun (account_balances) terhadap baris jurnal';

    public function handle(AccountBalanceReconciler $reconciler): int {
        $report = $reconciler->run(max(1, (int) $this->option('limit')), max(1, (int) $this->option('chunk')));

        $this->table(['Pemeriksaan', 'Jumlah'], [
            ['Kelompok (akun, periode, cabang) diperiksa', $report['groups']],
            ['Kelompok berselisih', $report['mismatches']],
            ['Akun dengan cermin balance_amount berselisih', $report['mirror_mismatches']],
            ['Baris ledger tanpa periode fiskal', $report['lines_without_period']],
            ['Baris ledger tanpa jurnal', $report['lines_without_journal']],
            ['Baris bertanggal di luar periodenya', $report['misaligned_lines']],
        ]);

        foreach ($report['samples'] as $sample) {
            $this->line(json_encode($sample, JSON_UNESCAPED_SLASHES));
        }

        foreach ($report['mirror_samples'] as $sample) {
            $this->line(json_encode($sample, JSON_UNESCAPED_SLASHES));
        }

        if ($report['mirror_failed']) {
            Log::warning('finance:reconcile-balances menemukan cermin accounts.balance_amount yang berbeda dari ledger.', ['mismatches' => $report['mirror_mismatches']]);
        }

        if ($report['failed']) {
            Log::warning('finance:reconcile-balances menemukan selisih proyeksi saldo.', ['mismatches' => $report['mismatches']]);
            $this->error('Proyeksi saldo berbeda dari ledger. Laporan memakai agregasi langsung sampai "finance:rebuild-balances" dijalankan dan rekonsiliasi hijau.');

            return self::FAILURE;
        }

        if ($report['mirror_failed']) {
            $this->error('Cermin accounts.balance_amount berbeda dari ledger. Jalankan "finance:rebuild-balances"; laporan tidak terpengaruh karena tidak membaca cermin.');

            return self::FAILURE;
        }

        $this->info('Proyeksi saldo dan cermin balance_amount sama dengan ledger.');

        return self::SUCCESS;
    }
}
