<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Settlement\SubledgerReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Rekonsiliasi sub-ledger piutang/utang (Finance Fase 4, Task 9.2; Requirement 9). Read-only. Dijadwalkan harian di
 * `routes/console.php`. Keluar non-nol dan mencatat satu peringatan (hanya jumlah) bila ada pelanggaran.
 *
 * Saldo pihak dari jurnal di luar sub-ledger selalu informasi (U-9-2).
 *
 * Selagi sakelar jurnal pelunasan mati, pemeriksaan (a)-(d) tetap dijalankan dan tetap menggagalkan perintah; (e) hanya
 * informasi (Requirement 9.1(e)). Keluaran dan peringatannya menjelaskan bahwa sebelum aktivasi pelanggaran dapat
 * memang diharapkan.
 */
class ReconcileSubledgerCommand extends Command {
    private const MAX_LIMIT = 10_000;

    protected $signature = 'finance:reconcile-subledger
        {--as-of= : Tanggal (Y-m-d) untuk pemeriksaan saldo; default hari ini. Pemeriksaan dokumen dan retur selalu keadaan sekarang}
        {--limit=100 : Maksimum contoh yang ditampilkan per pemeriksaan, 1-10000}';
    protected $description = 'Memeriksa sub-ledger piutang/utang terhadap buku besar, alokasi, dan retur (read-only)';

    public function handle(SubledgerReconciliationService $service): int {
        $asOf = $this->option('as-of');
        if ($asOf !== null && (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $asOf, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
            $this->error('--as-of harus berupa tanggal Y-m-d.');

            return self::INVALID;
        }
        $limit = (string) $this->option('limit');
        if (! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > self::MAX_LIMIT) {
            $this->error(\sprintf('--limit harus berupa bilangan bulat 1-%d.', self::MAX_LIMIT));

            return self::INVALID;
        }

        $report = $service->run($asOf === null ? null : (string) $asOf, limit: (int) $limit);

        $this->line(\sprintf('Saldo diperiksa per %s; sakelar jurnal pelunasan %s.', $report['as_of'], $report['switch_on'] ? 'NYALA' : 'MATI'));
        $rows = [];
        foreach ($report['checks'] as $check => $result) {
            $rows[] = [__("finances/paymentAllocation.reconciliation.checks.{$check}"), $result['count'], $result['count'] > 0 ? 'PELANGGARAN' : 'OK'];
        }
        $blocking = $report['returns']['blocking']['count'];
        $rows[]   = [
            __('finances/paymentAllocation.reconciliation.checks.returns'),
            $blocking,
            match (true) {
                $blocking === 0      => 'OK',
                $report['switch_on'] => 'PELANGGARAN',
                default              => 'INFO (menghalangi aktivasi)',
            },
        ];
        $rows[] = [__('finances/paymentAllocation.reconciliation.checks.outside_subledger'), $report['outside']['count'], 'INFO'];
        $rows[] = [__('finances/paymentAllocation.reconciliation.checks.impossible_returns'), $report['returns']['impossible']['count'], 'INFO'];
        $rows[] = [__('finances/paymentAllocation.reconciliation.checks.unposted_returns'), $report['returns']['not_posted']['count'], 'INFO'];
        $this->table(['Pemeriksaan', 'Jumlah', 'Status'], $rows);

        foreach ([...array_values($report['checks']), $report['outside'], ...array_values($report['returns'])] as $result) {
            foreach ($result['samples'] as $sample) {
                $this->line($sample);
            }
            if ($result['count'] > \count($result['samples'])) {
                $this->line(__('finances/paymentAllocation.activation.more', ['count' => $result['count'] - \count($result['samples'])]));
            }
        }

        if (! $report['failed']) {
            $this->info('Sub-ledger cocok.');

            return self::SUCCESS;
        }

        $expected = $report['switch_on'] ? '' : ' Sakelar jurnal pelunasan masih mati: sebelum backfill dan pembatalan pembayaran beriwayat campuran selesai, pelanggaran dapat memang diharapkan.';
        Log::warning('finance:reconcile-subledger menemukan pelanggaran sub-ledger.' . $expected, [
            'as_of'      => $report['as_of'],
            'switch_on'  => $report['switch_on'],
            'violations' => collect($report['checks'])->map(fn (array $check): int => $check['count'])->all(),
            'returns'    => collect($report['returns'])->map(fn (array $result): int => $result['count'])->all(),
        ]);
        if ($expected !== '') {
            $this->warn(trim($expected) . ' Urutan perintahnya ada pada design.md Fase 4, bagian Rollout.');
        }
        $this->error('Ditemukan pelanggaran sub-ledger.');

        return self::FAILURE;
    }
}
