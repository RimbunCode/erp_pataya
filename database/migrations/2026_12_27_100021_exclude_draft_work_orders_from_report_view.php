<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Work Order draf tidak masuk Monitoring Work Order (keputusan pemilik produk 26 Desember 2026, butir 5). SUMBER DEFINISI
 * TERBARU view `report_work_orders` ada di sini.
 */
return new class extends Migration
{
    public function up(): void {
        $draft = DB::getDriverName() === 'sqlite'
            ? "EXISTS (SELECT 1 FROM json_each(svc.status) WHERE json_each.value = 'draft')"
            : "JSON_CONTAINS(svc.status, '\"draft\"')";

        DB::statement('DROP VIEW IF EXISTS report_work_orders');
        DB::statement(<<<SQL
            CREATE VIEW report_work_orders AS
            SELECT
                svc.id AS id,
                svc.code AS code,
                svc.type AS service_type,
                svc.asset_id AS asset_id,
                a.asset_name AS asset_name,
                svc.failure_date AS transaction_date,
                svc.start_date AS start_date,
                svc.completion_date AS completion_date,
                CASE WHEN svc.completion_date IS NULL THEN 'berjalan' ELSE 'selesai' END AS progress_status
            FROM asset_services svc
            LEFT JOIN assets a ON a.id = svc.asset_id
            WHERE svc.deleted_at IS NULL AND (svc.status IS NULL OR NOT {$draft})
            SQL);
    }

    public function down(): void {
        (require __DIR__ . '/2026_10_15_100600_create_report_work_order_view.php')->up();
    }
};
