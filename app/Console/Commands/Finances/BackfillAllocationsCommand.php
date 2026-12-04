<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Settlement\AllocationBackfillService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Pemindahan pembayaran dan retur lama ke alokasi (Finance Fase 4, Task 9.1; Requirement 10.1-10.3, 10.5). Tanpa
 * restatement: total terbayar, jadwal, dan jurnal historis tidak diubah; satu-satunya jurnal baru adalah selisih kurs
 * nota kredit retur (R1). Berlaku pada kedua posisi sakelar. Idempoten dan aman diulang sesudah gagal di tengah.
 *
 * Data yang tidak dapat dipindahkan dilaporkan dan tidak membuat perintah gagal; yang masih menghalangi aktivasi
 * sakelar ditunjukkan `finance:reconcile-subledger` dan `finance:payment-allocation status`.
 */
class BackfillAllocationsCommand extends Command {
    private const MAX_CHUNK = 10_000;

    protected $signature = 'finance:backfill-allocations
        {--dry-run : Hitung dan laporkan saja tanpa menulis apa pun}
        {--chunk=500 : Jumlah dokumen atau retur yang dibaca per putaran, 1-10000}
        {--restore-reversed-credits : Pasang lagi nota kredit retur yang pernah dibalik ke faktur asalnya}';
    protected $description = 'Memindahkan pembayaran lama menjadi alokasi dan retur lama menjadi nota kredit (idempoten)';

    public function handle(AllocationBackfillService $service): int {
        $chunk = (string) $this->option('chunk');
        if (! ctype_digit($chunk) || (int) $chunk < 1 || (int) $chunk > self::MAX_CHUNK) {
            $this->error(\sprintf('--chunk harus berupa bilangan bulat 1-%d.', self::MAX_CHUNK));

            return self::INVALID;
        }

        $dryRun  = (bool) $this->option('dry-run');
        $restore = (bool) $this->option('restore-reversed-credits');
        if ($dryRun) {
            $this->warn('Mode --dry-run: tidak ada data yang ditulis. Hasilnya perkiraan atas keadaan sekarang.');
        }
        if ($restore) {
            $this->warn('--restore-reversed-credits: nota kredit retur yang pernah dibalik akan dipasang lagi.');
        }

        try {
            $summary = $service->run($dryRun, $restore, (int) $chunk, fn (string $line) => $this->line($line));
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            $this->warn('Yang sudah tersimpan tetap tersimpan; perbaiki penyebabnya lalu jalankan ulang.');

            return self::FAILURE;
        }

        $moved = $dryRun ? 'akan dipindahkan' : 'dipindahkan';
        $this->newLine();
        $this->info('Ringkasan backfill alokasi');
        $this->table(['Item', 'Jumlah'], [
            ["Pembayaran lama {$moved}", $summary['payments']['moved']],
            ['  di antaranya dengan peringatan', $summary['payments']['with_warnings']],
            ['Pembayaran lama TIDAK dapat dipindahkan', $summary['payments']['skipped']],
            [$dryRun ? 'Jurnal alokasi akan ditautkan' : 'Jurnal alokasi ditautkan', $summary['journals']['linked']],
            ['Jurnal alokasi tidak dapat ditautkan', $summary['journals']['unlinked']],
            ["Retur {$moved} menjadi nota kredit", $summary['returns']['moved']],
            ['Retur belum dapat dipindahkan (menghalangi aktivasi)', $summary['returns']['blocked']],
            ['Retur tidak mungkin mengurangi faktur asal (tidak menghalangi)', $summary['returns']['impossible']],
            ['Retur belum terposting di buku besar', $summary['returns']['not_posted']],
            ['Retur yang faktur asalnya tidak bersisa', $summary['returns']['nothing']],
        ]);

        if ($summary['payments']['skipped'] > 0 || $summary['returns']['blocked'] > 0) {
            $this->warn('Masih ada data yang menghalangi aktivasi sakelar; lihat alasannya di atas.');
        }

        return self::SUCCESS;
    }
}
