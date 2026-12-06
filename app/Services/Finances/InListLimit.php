<?php

namespace App\Services\Finances;

/**
 * Batas panjang daftar `IN (...)` per query pada pembacaan laporan keuangan (Task 9.1).
 *
 * Dua batas sengaja berbeda. `PRIMARY_KEY` berlaku untuk pembacaan menurut kunci utama (`whereIn('id', ...)`): pada daftar
 * yang lebih panjang MySQL melepas pembacaan rentang karena `range_optimizer_max_mem_size` (bawaan 8 MB; terukur mulai sekitar
 * 2.000 id) dan membaca seluruh tabel. `OTHER` berlaku untuk kolom selain kunci utama; angka itu adalah nilai lama yang
 * belum diukur ulang, jadi tidak diubah tanpa pengukuran.
 */
final class InListLimit {
    /** Pembacaan menurut kunci utama. */
    public const PRIMARY_KEY = 1000;

    /** Kolom selain kunci utama (belum diukur ulang). */
    public const OTHER = 5000;
}
