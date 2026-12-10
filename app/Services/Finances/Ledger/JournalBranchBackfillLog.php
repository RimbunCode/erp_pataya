<?php

namespace App\Services\Finances\Ledger;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Berkas catatan satu jalan nyata `finance:backfill-journal-branches` (Finance G1b, Requirement 5.11; mengikuti
 * `PartyLineBackfillLog`): daftar jurnal yang diberi cabang, cukup untuk membatalkan pengisian bila ternyata salah. Satu
 * objek = satu berkas.
 *
 * Format JSON Lines (satu objek per baris):
 * - `{"id", "source_type", "branch_id", "lines", "chunk"}`: satu jurnal yang diisi (nilai sebelumnya selalu NULL), beserta
 *   jumlah baris Buku Besarnya yang kosong dan ikut diisi;
 * - `{"committed_chunk": n}`: transaksi jendela `n` sudah disimpan.
 *
 * Urutan tulis: catatan jurnal ditulis DAN dipaksa ke disk (`fsync`) di dalam transaksi, sebelum UPDATE, sehingga tidak ada
 * jurnal yang berubah tanpa tercatat. Akibatnya catatan bisa berlebih (transaksi gagal sesudah dicatat); jendela seperti itu
 * tidak punya penanda `committed_chunk` (penanda yang hilang juga mungkin terjadi bila proses mati tepat sesudah transaksi
 * disimpan, jadi periksa barisnya). Membatalkan selalu aman bila UPDATE-nya mensyaratkan cabang yang sama:
 * `UPDATE journals SET branch_id = NULL WHERE id = ? AND branch_id = ?` dan `UPDATE general_ledgers SET branch_id = NULL
 * WHERE journal_id = ? AND branch_id = ?` (baris yang cabangnya memang sudah ada sebelum backfill tidak tercatat di sini
 * dan tidak ikut dibatalkan, karena backfill hanya menyentuh jurnal yang SEMUA barisnya kosong).
 *
 * Berkas hanya memuat id dan tipe sumber; tidak memuat nama, jumlah, atau data lain. Berkas baru dibuat saat ada jurnal yang
 * akan diubah (`--dry-run` dan jalan tanpa perubahan tidak menulis apa pun).
 */
class JournalBranchBackfillLog {
    private readonly string $path;
    private bool $written = false;

    public function __construct(?string $directory = null) {
        $this->path = ($directory ?? storage_path('logs/finance')) . DIRECTORY_SEPARATOR
            . 'backfill-journal-branches-' . now()->format('Ymd-His') . '-' . strtolower((string) Str::ulid()) . '.jsonl';
    }

    public function path(): string {
        return $this->path;
    }

    /** True bila berkas sudah berisi catatan. */
    public function hasEntries(): bool {
        return $this->written;
    }

    /**
     * @param  list<array{id: string, source_type: string|null, branch_id: string, lines: int}>  $journals
     *
     * @throws RuntimeException bila catatan tidak dapat ditulis utuh ke disk
     */
    public function recordJournals(int $chunk, array $journals): void {
        $this->write(array_map(fn (array $journal): array => [...$journal, 'chunk' => $chunk], $journals));
    }

    /**
     * @throws RuntimeException bila catatan tidak dapat ditulis utuh ke disk
     */
    public function markCommitted(int $chunk): void {
        $this->write([['committed_chunk' => $chunk]]);
    }

    /**
     * @param  list<array<string, int|string|null>>  $entries
     */
    private function write(array $entries): void {
        $directory = \dirname($this->path);
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException("Berkas log backfill tidak dapat dibuat: {$this->path}");
        }

        $payload = implode('', array_map(fn (array $entry): string => json_encode($entry, JSON_THROW_ON_ERROR) . "\n", $entries));
        $handle  = @fopen($this->path, 'ab');
        if ($handle === false) {
            throw new RuntimeException("Berkas log backfill tidak dapat dibuka: {$this->path}");
        }

        try {
            if (fwrite($handle, $payload) !== \strlen($payload) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException("Berkas log backfill tidak dapat ditulis: {$this->path}");
            }
        } finally {
            fclose($handle);
        }

        $this->written = true;
    }
}
