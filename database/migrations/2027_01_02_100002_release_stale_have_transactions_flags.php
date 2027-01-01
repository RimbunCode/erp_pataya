<?php

use App\Services\Core\HaveTransactionsSyncService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda "sudah dipakai" dulu tidak pernah dilepas, dan menghapus desk meninggalkan dashboard beserta widgetnya.
 * Penanda master yang sudah tidak dirujuk dilepas.
 */
return new class extends Migration
{
    public function up(): void {
        $orphans = DB::table('desks')->whereNotNull('deleted_at')->whereNotNull('dashboard_id')
            ->whereNotIn('dashboard_id', DB::table('desks')->whereNull('deleted_at')->whereNotNull('dashboard_id')->select('dashboard_id'))
            ->pluck('dashboard_id');
        DB::table('dashboard_widgets')->whereIn('dashboard_id', $orphans)->whereNull('deleted_at')->update(['deleted_at' => now()]);
        DB::table('dashboards')->whereIn('id', $orphans)->whereNull('deleted_at')->update(['deleted_at' => now()]);

        foreach (['warehouses', 'taxes', 'roles', 'number_cards', 'charts'] as $table) {
            // Hanya melepas penanda tanpa rujukan; tidak ada penanda baru.
            if (Schema::hasColumn($table, 'have_transactions')) {
                app(HaveTransactionsSyncService::class)->releaseIds($table, DB::table($table)->where('have_transactions', true)->pluck('id'));
            }
        }
    }

    /** Tidak dikembalikan: penanda lama keliru. */
    public function down(): void {}
};
