<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal perawatan mengikuti Aturan Cabang: cabang = cabang lokasi asetnya (keputusan pemilik produk 29 Desember 2026).
 * Aset tanpa lokasi tetap tanpa cabang. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void {
        if (! Schema::hasColumn('asset_maintenances', 'branch_id')) {
            Schema::table('asset_maintenances', function (Blueprint $table) {
                $table->foreignUlid('branch_id')->nullable()->references('id')->on('branches')->nullOnDelete();
            });
        }

        DB::statement(<<<'SQL'
            UPDATE asset_maintenances SET branch_id = (
                SELECT locations.branch_id
                FROM assets
                INNER JOIN asset_locations locations ON locations.id = assets.asset_location_id
                WHERE assets.id = asset_maintenances.asset_id
            )
            SQL);
    }

    public function down(): void {
        Schema::table('asset_maintenances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
