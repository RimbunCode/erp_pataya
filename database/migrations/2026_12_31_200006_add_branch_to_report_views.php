<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan mengikuti cabang dokumennya (spec modul-laporan, 31 Desember 2026): tujuh view laporan mendapat kolom
 * `branch_id` di atas definisi terbarunya. Definisi di bawahnya tidak berubah; SQL-nya diambil dari migrasi sumbernya,
 * bukan disalin. SUMBER DEFINISI TERBARU view ada di sini, kecuali
 * `report_sparepart_usages` dan `report_team_activities` (2027_01_01_000004).
 */
return new class extends Migration
{
    private const array SOURCES = [
        '2026_12_31_200003_report_views_base_currency_returns_and_units.php',
        '2026_12_27_100022_exclude_inactive_services_from_sparepart_report_view.php',
        '2026_10_15_100800_create_report_team_activity_view.php',
    ];

    /** View => join dari baris `b` ke dokumen `d` yang membawa cabangnya. */
    private const array VIEWS = [
        'report_sales'             => 'INNER JOIN sales_orders d ON d.id = b.id',
        'report_purchases'         => 'INNER JOIN purchase_orders d ON d.id = b.id',
        'report_sales_invoices'    => 'INNER JOIN sales_invoices d ON d.id = b.id',
        'report_purchase_invoices' => 'INNER JOIN purchase_invoices d ON d.id = b.id',
        'report_work_orders'       => 'INNER JOIN asset_services d ON d.id = b.id',
        'report_sparepart_usages'  => 'INNER JOIN asset_service_consumed_items c ON c.id = b.id INNER JOIN asset_services d ON d.id = c.asset_service_id',
        'report_team_activities'   => 'INNER JOIN asset_services d ON d.id = b.asset_service_id',
    ];

    public function up(): void {
        // `migrate --pretend`: perekaman di bawah tidak bisa bersarang (sesudahnya pernyataan benar-benar dijalankan).
        if (DB::connection()->pretending()) {
            return;
        }

        $definitions = $this->sourceDefinitions();
        $this->dropViews();

        // Seperti `status`, kolom `branch_id` dokumen biasanya baru dibuat saat izin model diinisialisasi (trait
        // DataTable), sesudah migrasi; pada database baru view tidak dapat dibuat tanpanya.
        foreach (['sales_orders', 'purchase_orders', 'sales_invoices', 'purchase_invoices'] as $table) {
            if (! Schema::hasColumn($table, 'branch_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->foreignUlid('branch_id')->nullable()->references('id')->on('branches')->nullOnDelete();
                });
            }
        }

        foreach (self::VIEWS as $view => $join) {
            $select = preg_replace('/^\s*CREATE VIEW\s+\S+\s+AS\s+/i', '', $definitions[$view]);
            DB::statement("CREATE VIEW {$view} AS SELECT b.*, d.branch_id AS branch_id FROM ({$select}) b {$join}");
        }
    }

    public function down(): void {
        // `migrate --pretend`: perekaman di bawah tidak bisa bersarang (sesudahnya pernyataan benar-benar dijalankan).
        if (DB::connection()->pretending()) {
            return;
        }

        $definitions = $this->sourceDefinitions();
        $this->dropViews();

        foreach (array_keys(self::VIEWS) as $view) {
            DB::statement($definitions[$view]);
        }
    }

    private function dropViews(): void {
        foreach (array_keys(self::VIEWS) as $view) {
            DB::statement("DROP VIEW IF EXISTS {$view}");
        }
    }

    /**
     * Pernyataan `CREATE VIEW` milik migrasi sumber, direkam tanpa dijalankan.
     *
     * @return array<string, string>
     */
    private function sourceDefinitions(): array {
        $definitions = [];
        foreach (self::SOURCES as $source) {
            foreach (DB::pretend(fn () => (require __DIR__ . '/' . $source)->up()) as $statement) {
                if (preg_match('/^\s*CREATE VIEW\s+(\w+)/i', $statement['query'], $match) === 1) {
                    $definitions[$match[1]] = $statement['query'];
                }
            }
        }

        return $definitions;
    }
};
