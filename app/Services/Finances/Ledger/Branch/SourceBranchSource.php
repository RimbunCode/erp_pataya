<?php

namespace App\Services\Finances\Ledger\Branch;

/**
 * Aturan penentuan cabang untuk satu kelompok jenis sumber jurnal (Finance G1b, Requirement 1.1). Tidak pernah melempar
 * karena data tidak lengkap: hasilnya selalu `BranchResolution` (cabang atau alasan). Tidak membaca sesi, cabang aktif,
 * atau input pengguna (Requirement 1.2, 8.3).
 */
interface SourceBranchSource {
    /**
     * @return list<string> morph class sumber jurnal yang ditangani
     */
    public function sourceTypes(): array;

    /**
     * Petunjuk kinerja untuk backfill: memuat dokumen banyak subjek sekaligus. Hasil `resolve()` tidak boleh berbeda
     * dengan atau tanpa pemanggilan ini.
     *
     * @param  list<BranchSubject>  $subjects
     */
    public function preload(array $subjects): void;

    public function resolve(BranchSubject $subject): BranchResolution;

    /**
     * Membuang cache dalam memori (data yang sudah dimuat). Dipanggil backfill sesudah tiap jendela.
     */
    public function flush(): void;
}
