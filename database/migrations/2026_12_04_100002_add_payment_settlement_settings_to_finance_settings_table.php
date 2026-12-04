<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Setting jurnal pelunasan (Finance Fase 4, Requirement 7.8 dan 12.1). Nama kolom tanpa awalan modul, mengikuti kolom
     * `finance_settings` yang ada:
     *
     * - `payment_allocation_enabled` (`finance_payment_allocation_enabled`): sakelar rule `payment_settlement`; default mati.
     * - `payment_tolerance` (`finance_payment_tolerance`, D-17): selisih kecil (mata uang dasar) yang boleh dialihkan ke
     *   peran `payment_difference`; 0 = tidak aktif.
     */
    public function up(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->boolean('payment_allocation_enabled')->default(false);
            $table->decimal('payment_tolerance', 20, 4)->default(0);
        });
    }

    public function down(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->dropColumn(['payment_allocation_enabled', 'payment_tolerance']);
        });
    }
};
