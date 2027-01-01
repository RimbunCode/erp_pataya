<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Aktivitas Tim dan Pemakaian Sparepart: servis perawatan tidak menyimpan `asset_id`, asetnya dibaca dari
 * jadwalnya, sama dengan Monitoring Work Order (QA W5C-A17). SQL diambil dari migrasi sumbernya, bukan disalin.
 * SUMBER DEFINISI TERBARU kedua view ada di sini.
 */
return new class extends Migration
{
    private const array SOURCES = [
        'report_sparepart_usages' => '2026_12_27_100022_exclude_inactive_services_from_sparepart_report_view.php',
        'report_team_activities'  => '2026_10_15_100800_create_report_team_activity_view.php',
    ];
    private const array SCHEDULE_ASSET = [
        'svc.asset_id AS asset_id'                  => 'a.id AS asset_id',
        'LEFT JOIN assets a ON a.id = svc.asset_id' => 'LEFT JOIN asset_maintenance_tasks mt ON mt.id = svc.asset_maintenance_task_id '
            . 'LEFT JOIN asset_maintenances m ON m.id = mt.asset_maintenance_id '
            . 'LEFT JOIN assets a ON a.id = COALESCE(svc.asset_id, m.asset_id)',
    ];

    public function up(): void {
        $this->recreate(self::SCHEDULE_ASSET);
    }

    public function down(): void {
        $this->recreate([]);
    }

    /** @param array<string, string> $changes */
    private function recreate(array $changes): void {
        // `migrate --pretend`: perekaman di bawah tidak bisa bersarang (sesudahnya pernyataan benar-benar dijalankan).
        if (DB::connection()->pretending()) {
            return;
        }

        foreach (self::SOURCES as $view => $source) {
            $statements = array_column(DB::pretend(fn () => (require __DIR__ . '/' . $source)->up()), 'query');
            $create     = collect($statements)->first(fn (string $sql): bool => preg_match('/^\s*CREATE VIEW/i', $sql) === 1);
            DB::statement("DROP VIEW IF EXISTS {$view}");
            // Cabang baris = cabang dokumen servisnya (migrasi 2026_12_31_200006).
            DB::statement(strtr($create, [...$changes, 'svc.code AS code,' => 'svc.code AS code, svc.branch_id AS branch_id,']));
        }
    }
};
