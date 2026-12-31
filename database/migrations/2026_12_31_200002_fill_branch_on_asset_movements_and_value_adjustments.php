<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cabang perpindahan dan penyesuaian nilai aset = cabang asetnya (Aturan Cabang); sebelumnya kosong sehingga pengguna
 * cabang tidak melihatnya. Perpindahan berisi aset dari beberapa cabang dibiarkan kosong. Aman dijalankan berulang.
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
                SELECT MIN(assets.branch_id) FROM asset_movement_items items
                INNER JOIN assets ON assets.id = items.asset_id
                WHERE items.asset_movement_id = asset_movements.id
                HAVING COUNT(DISTINCT assets.branch_id) = 1 AND COUNT(*) = COUNT(assets.branch_id)
            )
            WHERE branch_id IS NULL
            SQL);
    }

    public function down(): void {}
};
