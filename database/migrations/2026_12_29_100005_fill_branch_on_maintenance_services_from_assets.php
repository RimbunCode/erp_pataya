<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Servis perawatan tanpa cabang diisi cabang asetnya, termasuk aset tanpa lokasi yang bercabang dokumen pembelian
 * (keputusan pemilik produk 29 Desember 2026). Servis yang sudah bercabang tidak diubah. Aman dijalankan berulang.
 */
return new class extends Migration
{
    public function up(): void {
        DB::statement(<<<'SQL'
            UPDATE asset_services SET branch_id = (
                SELECT assets.branch_id
                FROM asset_maintenance_tasks tasks
                INNER JOIN asset_maintenances maintenances ON maintenances.id = tasks.asset_maintenance_id
                INNER JOIN assets ON assets.id = maintenances.asset_id
                WHERE tasks.id = asset_services.asset_maintenance_task_id
            )
            WHERE type = 'maintenance_task' AND branch_id IS NULL
            SQL);
    }

    /** Tidak dikembalikan: cabang hasil pengisian tidak bisa dibedakan dari yang diisi sesudahnya. */
    public function down(): void {}
};
