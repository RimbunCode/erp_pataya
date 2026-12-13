<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu Desk memakai satu Dashboard dan sebaliknya (`Desk::resolveDashboard()`).
 * Indeks unik pada `desks.dashboard_id` menjaga aturan itu di tingkat database.
 *
 * Bila ada beberapa Desk yang menunjuk Dashboard yang sama (data lama), Desk
 * dengan id terkecil tetap memakainya dan Desk lain dilepas (`dashboard_id`
 * dikosongkan; Dashboard kosong baru dibuat saat Desk itu dibuka). Baris
 * Dashboard dan widget-nya tidak dihapus.
 */
return new class extends Migration
{
    public function up(): void {
        $duplicates = DB::table('desks')
            ->select('dashboard_id')
            ->whereNotNull('dashboard_id')
            ->groupBy('dashboard_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('dashboard_id');

        foreach ($duplicates as $dashboardId) {
            $keepId = DB::table('desks')->where('dashboard_id', $dashboardId)->min('id');

            DB::table('desks')
                ->where('dashboard_id', $dashboardId)
                ->where('id', '!=', $keepId)
                ->update(['dashboard_id' => null]);
        }

        Schema::table('desks', function (Blueprint $table) {
            $table->unique('dashboard_id', 'desks_dashboard_id_unique');
        });
    }

    public function down(): void {
        // Di MySQL FK `dashboard_id` bisa memakai indeks unik ini, dan indeks implisit FK dibuang saat indeks unik dibuat.
        // Pulihkan indeks biasa dengan nama bawaan FK lebih dulu, baru buang indeks unik.
        Schema::table('desks', function (Blueprint $table) {
            $table->index('dashboard_id', 'desks_dashboard_id_foreign');
        });
        Schema::table('desks', function (Blueprint $table) {
            $table->dropUnique('desks_dashboard_id_unique');
        });
    }
};
