<?php

namespace App\Console\Commands\Finances;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Ledger\Branch\BranchResolution;
use App\Services\Finances\Ledger\JournalBranchBackfillLog;
use App\Services\Finances\Ledger\JournalBranchBackfillService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Backfill cabang (`branch_id`) pada jurnal dan baris Buku Besar lama yang masih kosong (Finance G1b, Requirement 5;
 * keputusan pemilik produk 10 Desember 2026, U-G1b-10). Cabang diambil dari dokumen sumber lewat penentu cabang yang sama
 * dengan posting baru; `debit`/`credit` tidak pernah diubah. Rincian kriteria ada pada `JournalBranchBackfillService`.
 *
 * Dijalankan sesudah deploy (bukan migration, karena kolom `branch_id` dokumen dibuat saat runtime) dan hanya dari konsol
 * server, tanpa rute HTTP (Requirement 8.4). Aman dijalankan ulang dan dapat dilanjutkan. Gunakan `--dry-run` lebih dulu dan
 * tinjau alasan cabang tak tentu. Jalan nyata menulis daftar jurnal yang diubah ke berkas log (`JournalBranchBackfillLog`);
 * simpan berkas itu sampai hasilnya diterima. Sesudahnya jalankan `finance:rebuild-balances` lalu `finance:reconcile-balances`.
 */
class BackfillJournalBranchesCommand extends Command {
    private const MAX_CHUNK = 10_000;
    private const MAX_LIMIT = 10_000_000;

    protected $signature = 'finance:backfill-journal-branches
        {--dry-run : Hitung dan laporkan saja tanpa menulis apa pun}
        {--chunk=500 : Jumlah jurnal yang dibaca per putaran, 1-10000 (satu transaksi per putaran)}
        {--limit= : Batas jumlah jurnal yang diisi (atau yang akan diisi pada --dry-run), 1-10000000}';
    protected $description = 'Mengisi cabang (branch_id) pada jurnal dan baris general_ledgers lama dari dokumen sumbernya (idempoten)';

    public function handle(JournalBranchBackfillService $service, JournalBranchBackfillLog $log): int {
        $chunk       = $this->positiveInteger($this->option('chunk'), self::MAX_CHUNK);
        $limitOption = $this->option('limit');
        $hasLimit    = $limitOption !== null && $limitOption !== '';
        $limit       = $hasLimit ? $this->positiveInteger($limitOption, self::MAX_LIMIT) : null;

        if ($chunk === null || ($hasLimit && $limit === null)) {
            $this->error(\sprintf('--chunk harus berupa bilangan bulat 1-%d dan --limit bilangan bulat 1-%d.', self::MAX_CHUNK, self::MAX_LIMIT));

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('Mode --dry-run: tidak ada data yang ditulis.');
        }

        try {
            $report = $service->run($dryRun, $chunk, $limit, $log);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if ($log->hasEntries()) {
                $this->warn("Sebagian jurnal mungkin sudah diubah; daftarnya: {$log->path()}");
            }

            return self::FAILURE;
        }

        $this->render($report);

        return self::SUCCESS;
    }

    /** Hanya digit, 1 sampai `$max`; selain itu null. */
    private function positiveInteger(mixed $value, int $max): ?int {
        $value = (string) $value;
        if (! ctype_digit($value)) {
            return null;
        }

        $number = (int) $value;

        return $number >= 1 && $number <= $max ? $number : null;
    }

    /**
     * Peringatan (bukan penolakan): pengisian cabang mengubah `updated_at` jurnal dan memindahkan baris antar-kelompok cabang, sehingga
     * hasil pemeriksaan tutup buku yang sudah ada tidak lagi berlaku. Usulan reviewer yang menunggu konfirmasi pemilik produk
     * (apakah perlu menolak jalan bila ada periode soft close atau putaran cek yang berjalan); sementara hanya mencetak peringatan.
     *
     * @param  array<string, mixed>  $report
     */
    private function renderCloseNotice(array $report): void {
        if ($report['filled_journals'] === 0) {
            return;
        }

        $this->warn('Hasil pemeriksaan tutup buku (putaran cek) yang sudah ada menjadi kedaluwarsa dan harus diulang sesudah finance:rebuild-balances; pemeriksaan proyeksi saldo gagal sampai saldo dibangun ulang.');
        $softClosed = DB::table('fiscal_periods')->where('status', FiscalPeriod::STATUS_SOFT_CLOSED)->count();
        if ($softClosed > 0) {
            $this->warn("Ada {$softClosed} periode berstatus soft close; tutup permanennya harus menunggu rebuild dan putaran cek baru.");
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function render(array $report): void {
        $verb = $report['dry_run'] ? 'akan diisi' : 'diisi';

        $this->newLine();
        $this->info('Ringkasan backfill cabang jurnal');
        $this->table(['Item', 'Jumlah'], [
            ['Jurnal diperiksa', $report['examined']],
            ["Jurnal {$verb}", $report['filled_journals']],
            ["Baris Buku Besar {$verb}", $report['filled_lines']],
            ['Dilewati: sudah bercabang (tidak ditimpa)', $report['already_assigned']],
            ['Dilewati: keburu diisi proses lain', $report['concurrent']],
            ['Dilewati: tidak konsisten (header dan baris tidak sejalan; tidak diisi)', $report['inconsistent']],
            ['Baris Buku Besar tanpa jurnal (tidak disentuh)', $report['lines_without_journal']],
        ]);

        if ($report['filled_by_source'] !== []) {
            $this->line("Jurnal {$verb} per jenis sumber:");
            foreach ($report['filled_by_source'] as $type => $count) {
                $this->line("  {$type}: {$count} jurnal, {$report['filled_lines_by_source'][$type]} baris");
            }
        }

        $this->table(['Cabang tak tentu (tidak diisi)', 'Jurnal'], [
            ['Dokumen sumber tidak ditemukan', $report['unresolved'][BranchResolution::DOCUMENT_MISSING]],
            ['Dokumen tanpa cabang (periksa log peringatan bila kolom branch_id dokumen tidak ada)', $report['unresolved'][BranchResolution::DOCUMENT_WITHOUT_BRANCH]],
            ['Cabang bukan cabang perusahaan atau sudah tidak ada', $report['unresolved'][BranchResolution::NOT_COMPANY_BRANCH]],
            ['Aset tanpa lokasi', $report['unresolved'][BranchResolution::ASSET_WITHOUT_LOCATION]],
            ['Riwayat lokasi aset tidak cukup atau tidak jelas', $report['unresolved'][BranchResolution::ASSET_HISTORY_UNCLEAR]],
            ['Gudang campuran (dokumen stok tanpa cabang)', $report['unresolved'][BranchResolution::MIXED_WAREHOUSES]],
            ['Jurnal manual tanpa voucher', $report['unresolved'][BranchResolution::MANUAL_WITHOUT_SOURCE]],
            ['Jurnal penutup tahun (disengaja)', $report['unresolved'][BranchResolution::CLOSING]],
            ['Revaluasi (tidak diisi)', $report['unresolved'][BranchResolution::REVALUATION]],
            ['Sumber tidak dikenal', $report['unresolved'][BranchResolution::UNKNOWN_SOURCE]],
            ['Total', $report['unresolved_total']],
        ]);

        $this->table(['Catatan', 'Jumlah'], [
            ['Pelepasan aset: cabang faktur berbeda dari cabang lokasi aset', $report['notes'][BranchResolution::NOTE_DISPOSAL_BRANCH_DIFFERS]],
            ['Dokumen stok tanpa cabang yang memakai cabang gudang', $report['notes'][BranchResolution::NOTE_WAREHOUSE_FALLBACK]],
            ['Alokasi pembayaran lintas cabang (aktif)', $report['notes']['cross_branch_allocations']],
        ]);

        if ($report['limit_reached']) {
            $this->warn('Batas --limit tercapai; jalankan ulang untuk melanjutkan (jumlah cabang tak tentu belum lengkap).');
        }

        if ($report['unresolved_total'] > 0 || $report['inconsistent'] > 0) {
            $this->warn('Jurnal cabang tak tentu dan tidak konsisten tidak diisi dan tetap masuk kelompok "tanpa cabang"; tinjau bersama akuntan.');
        }

        if (! $report['dry_run']) {
            $this->info('Kolom debit/credit tidak diubah; hanya branch_id dan updated_at.');
            $this->line($report['log_path'] === null
                ? 'Tidak ada jurnal yang diubah; berkas log tidak dibuat.'
                : "Daftar jurnal yang diubah: {$report['log_path']}");

            if ($report['filled_journals'] > 0) {
                $this->warn('Status proyeksi saldo dihapus: laporan memakai agregasi langsung sampai proyeksi dibangun ulang.');
            }
            $this->renderCloseNotice($report);
            $this->line('Langkah berikutnya: php artisan finance:rebuild-balances, lalu php artisan finance:reconcile-balances (proyeksi dipakai lagi hanya bila rekonsiliasi hijau).');
        }
    }
}
