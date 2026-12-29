<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tautan dokumen sumber header Internal Order (mis. Asset Service); sebelumnya dikirim form tetapi tidak punya kolom.
 */
return new class extends Migration
{
    public function up(): void {
        if (! Schema::hasColumn('internal_orders', 'referenceable_type')) {
            Schema::table('internal_orders', fn (Blueprint $table) => $table->nullableUlidMorphs('referenceable'));
        }
    }

    public function down(): void {
        if (Schema::hasColumn('internal_orders', 'referenceable_type')) {
            Schema::table('internal_orders', fn (Blueprint $table) => $table->dropMorphs('referenceable'));
        }
    }
};
