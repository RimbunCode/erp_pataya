<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('asset_services', function (Blueprint $table) {
            $table->boolean('generated_by_schedule')->default(false);
        });
    }

    public function down(): void {
        Schema::table('asset_services', function (Blueprint $table) {
            $table->dropColumn('generated_by_schedule');
        });
    }
};
