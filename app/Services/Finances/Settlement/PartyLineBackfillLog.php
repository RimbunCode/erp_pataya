<?php

namespace App\Services\Finances\Settlement;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Berkas catatan satu jalan nyata `finance:backfill-party-lines` (keputusan pemilik produk 3 Desember 2026): daftar baris
 * `general_ledgers` yang diberi pihak, cukup untuk membatalkan pengisian bila ternyata salah. Satu objek = satu berkas.
 *
 * Format JSON Lines (satu objek per baris):
 * - `{"id", "partyable_type", "partyable_id", "chunk"}`: satu baris GL yang diisi (nilai sebelumnya selalu NULL/NULL);
 * - `{"committed_chunk": n}`: transaksi kelompok `n` sudah disimpan.
 *
 * Urutan tulis: catatan baris ditulis DAN dipaksa ke disk (`fsync`) di dalam transaksi, sebelum UPDATE, sehingga tidak ada
 * baris yang berubah tanpa tercatat. Akibatnya catatan bisa berlebih (transaksi gagal sesudah dicatat); kelompok seperti
 * itu tidak punya penanda `committed_chunk` (penanda yang hilang juga mungkin terjadi bila proses mati tepat sesudah
 * transaksi disimpan, jadi periksa barisnya). Membatalkan selalu aman bila UPDATE-nya mensyaratkan pihak yang sama:
 * `UPDATE general_ledgers SET partyable_type = NULL, partyable_id = NULL WHERE id = ? AND partyable_type = ? AND partyable_id = ?`.
 *
 * Berkas hanya memuat id dan tipe pihak; tidak memuat nama, jumlah, atau data lain. Berkas baru dibuat saat ada baris yang
 * akan diubah (`--dry-run` dan jalan tanpa perubahan tidak menulis apa pun).
 */
class PartyLineBackfillLog {
    private readonly string $path;
    private bool $written = false;

    public function __construct(?string $directory = null) {
        $this->path = ($directory ?? storage_path('logs/finance')) . DIRECTORY_SEPARATOR
            . 'backfill-party-lines-' . now()->format('Ymd-His') . '-' . strtolower((string) Str::ulid()) . '.jsonl';
    }

    public function path(): string {
        return $this->path;
    }

    /** True bila berkas sudah berisi catatan. */
    public function hasEntries(): bool {
        return $this->written;
    }

    /**
     * @param  list<array{id: string, partyable_type: string, partyable_id: string}>  $rows
     *
     * @throws RuntimeException bila catatan tidak dapat ditulis utuh ke disk
     */
    public function recordRows(int $chunk, array $rows): void {
        $this->write(array_map(fn (array $row): array => [...$row, 'chunk' => $chunk], $rows));
    }

    /**
     * @throws RuntimeException bila catatan tidak dapat ditulis utuh ke disk
     */
    public function markCommitted(int $chunk): void {
        $this->write([['committed_chunk' => $chunk]]);
    }

    /**
     * @param  list<array<string, int|string>>  $entries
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
