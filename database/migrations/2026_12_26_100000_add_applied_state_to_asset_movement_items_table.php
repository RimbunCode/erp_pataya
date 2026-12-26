<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `applied_state`: lokasi, pemegang, dan status `issued` aset sebelum dan sesudah perpindahan disetujui
     * (`{before: {...}, after: {...}}`), dipakai pembatalan. Null = belum disetujui, atau disetujui sebelum kolom ini ada.
     */
    public function up(): void {
        Schema::table('asset_movement_items', function (Blueprint $table) {
            $table->json('applied_state')->nullable();
        });
    }

    public function down(): void {
        Schema::table('asset_movement_items', function (Blueprint $table) {
            $table->dropColumn('applied_state');
        });
    }
};
