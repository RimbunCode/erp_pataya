<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cabang utama perusahaan tidak boleh dinonaktifkan (keputusan pemilik produk 13 Desember 2026). Cabang utama yang
 * sudah nonaktif di data lama diaktifkan kembali: memilih ini daripada menolak saat disimpan berikutnya, karena
 * cabang utama nonaktif membuat pengalih cabang dan penentuan pengguna cabang utama tidak selaras (SEC-19).
 */
return new class extends Migration
{
    public function up(): void {
        DB::table('branches')
            ->where('is_main_branch', true)
            ->whereNull('branchable_type')
            ->whereNull('branchable_id')
            ->where('is_disabled', true)
            ->update(['is_disabled' => false]);
    }

    public function down(): void {
        // Status nonaktif lama tidak dipulihkan: aturan baru melarangnya.
    }
};
