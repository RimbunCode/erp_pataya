<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cabang perpindahan dan penyesuaian nilai aset = cabang asetnya (Aturan Cabang); sebelumnya kosong sehingga pengguna
 * cabang tidak melihatnya. Perpindahan memakai cabang ASAL: cabang lokasi asal baris, atau cabang aset bila baris tanpa
 * lokasi asal (aset sekarang sudah di tujuan). Lebih dari satu cabang asal dibiarkan kosong. Aman dijalankan berulang.
 *
 * Batas: penyesuaian nilai tidak menyimpan lokasi, jadi memakai cabang aset saat migrasi dijalankan; untuk aset yang
 * sudah pindah cabang sesudah penyesuaian, itu cabang barunya.
 */
return new class extends Migration
{
    public function up(): void {
        DB::statement(<<<'SQL'
            UPDATE asset_value_adjustments SET branch_id = (
                SELECT assets.branch_id FROM assets WHERE assets.id = asset_value_adjustments.asset_id
            )
            WHERE branch_id IS NULL
            SQL);

        DB::statement(<<<'SQL'
            UPDATE asset_movements SET branch_id = (
                SELECT MIN(CASE WHEN items.source_location_id IS NULL THEN assets.branch_id ELSE locations.branch_id END)
                FROM asset_movement_items items
                INNER JOIN assets ON assets.id = items.asset_id
                LEFT JOIN asset_locations locations ON locations.id = items.source_location_id
                WHERE items.asset_movement_id = asset_movements.id
                HAVING COUNT(DISTINCT CASE WHEN items.source_location_id IS NULL THEN assets.branch_id ELSE locations.branch_id END) = 1
                    AND COUNT(*) = COUNT(CASE WHEN items.source_location_id IS NULL THEN assets.branch_id ELSE locations.branch_id END)
            )
            WHERE branch_id IS NULL
            SQL);
    }

    public function down(): void {}
};
