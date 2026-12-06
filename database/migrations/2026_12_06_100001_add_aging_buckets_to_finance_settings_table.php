<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Setting `finance_aging_buckets` (Finance Fase 5, Requirement 7.1): tiga batas hari umur piutang/utang, mis.
     * `[30, 60, 90]`. Null = nilai bawaan itu.
     */
    public function up(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->json('aging_buckets')->nullable();
        });
    }

    public function down(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->dropColumn('aging_buckets');
        });
    }
};
