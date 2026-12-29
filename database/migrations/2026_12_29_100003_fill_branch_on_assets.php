<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cabang aset = cabang lokasi asetnya (keputusan pemilik produk 29 Desember 2026); sebelumnya `assets.branch_id` kosong
 * sehingga pengguna cabang tidak melihat aset apa pun. Aset tanpa lokasi tetap kosong. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void {
        // Di MySQL kolom ini sudah ada (ditambahkan otomatis untuk model submitable).
        if (! Schema::hasColumn('assets', 'branch_id')) {
            Schema::table('assets', function (Blueprint $table) {
                $column = $table->foreignUlid('branch_id')->nullable();
                // SQLite (test): menambah foreign key membangun ulang tabel, yang gagal karena view laporan merujuk `assets`.
                if (DB::getDriverName() !== 'sqlite') {
                    $column->references('id')->on('branches')->nullOnDelete();
                }
            });
        }

        DB::statement(<<<'SQL'
            UPDATE assets SET branch_id = (
                SELECT locations.branch_id FROM asset_locations locations WHERE locations.id = assets.asset_location_id
            )
            SQL);
    }

    /** Tidak dikembalikan: kolomnya bisa sudah ada sebelum migrasi ini. */
    public function down(): void {}
};
