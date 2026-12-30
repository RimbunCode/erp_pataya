<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Servis perawatan lama tanpa cabang diisi cabang lokasi asetnya (keputusan pemilik produk 29 Desember 2026); tanpa
 * cabang, pengguna cabang mendapat 404. Aset tanpa lokasi tetap kosong. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void {
        DB::statement(<<<'SQL'
            UPDATE asset_services SET branch_id = (
                SELECT locations.branch_id
                FROM asset_maintenance_tasks tasks
                INNER JOIN asset_maintenances maintenances ON maintenances.id = tasks.asset_maintenance_id
                INNER JOIN assets ON assets.id = maintenances.asset_id
                INNER JOIN asset_locations locations ON locations.id = assets.asset_location_id
                WHERE tasks.id = asset_services.asset_maintenance_task_id
            )
            WHERE type = 'maintenance_task' AND branch_id IS NULL
            SQL);
    }

    /** Tidak dikembalikan: cabang hasil pengisian tidak bisa dibedakan dari yang diisi sesudahnya. */
    public function down(): void {}
};
