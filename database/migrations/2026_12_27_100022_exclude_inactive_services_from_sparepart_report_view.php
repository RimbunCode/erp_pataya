<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pemakaian Sparepart tidak memuat servis draf, menunggu persetujuan, ditolak, dan batal, sama dengan laporan lain
 * (keputusan pemilik produk 26 Desember 2026, butir 39). SUMBER DEFINISI TERBARU view `report_sparepart_usages` ada di sini.
 */
return new class extends Migration
{
    public function up(): void {
        $previous  = require __DIR__ . '/2026_12_24_100001_exclude_draft_and_canceled_from_report_views.php';
        $countable = (new ReflectionMethod($previous, 'countable'))->invoke($previous, 'svc');

        DB::statement('DROP VIEW IF EXISTS report_sparepart_usages');
        DB::statement(<<<SQL
            CREATE VIEW report_sparepart_usages AS
            SELECT
                ci.id AS id,
                svc.code AS code,
                svc.asset_id AS asset_id,
                a.asset_name AS asset_name,
                COALESCE(svc.start_date, svc.failure_date) AS transaction_date,
                ci.item_id AS item_variant_id,
                iv.code AS item_code,
                iv.item_name AS item_name,
                u.name AS unit_name,
                ci.quantity AS quantity,
                ci.valuation_rate AS unit_price,
                ci.total_value AS total_value
            FROM asset_service_consumed_items ci
            INNER JOIN asset_services svc ON svc.id = ci.asset_service_id AND svc.deleted_at IS NULL AND {$countable}
            INNER JOIN item_variants iv ON iv.id = ci.item_id
            LEFT JOIN item_units iu ON iu.id = ci.item_unit_id
            LEFT JOIN units u ON u.id = iu.unit_id
            LEFT JOIN assets a ON a.id = svc.asset_id
            WHERE ci.deleted_at IS NULL
            SQL);
    }

    public function down(): void {
        (require __DIR__ . '/2026_10_15_100700_create_report_sparepart_usage_view.php')->up();
    }
};
