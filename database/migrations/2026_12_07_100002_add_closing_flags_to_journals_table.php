<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Penanda jurnal Fase 6 (Requirement 1.4, 4.5, 6.3, 7.5): `is_closing` (jurnal penutup tahun, Task 8),
     * `is_revaluation` (jurnal revaluasi FX, Task 6), `posted_in_soft_closed` (diposting pada periode soft close oleh
     * pengguna ber-izin), `posted_in_reopened_period` (diposting pada periode yang pernah dibuka kembali). Semua
     * default false; jurnal yang sudah ada tidak berubah. View `report_ledger_line_view` memilih kolom eksplisit,
     * jadi tidak terpengaruh (kolom `is_closing` dimasukkan ke view pada Task 9).
     */
    public function up(): void {
        Schema::table('journals', function (Blueprint $table) {
            $table->boolean('is_closing')->default(false);
            $table->boolean('is_revaluation')->default(false);
            $table->boolean('posted_in_soft_closed')->default(false);
            $table->boolean('posted_in_reopened_period')->default(false);

            $table->index('is_closing', 'journals_is_closing_index');
            $table->index(['fiscal_period_id', 'is_revaluation'], 'journals_period_revaluation_index');
        });
    }

    public function down(): void {
        Schema::table('journals', function (Blueprint $table) {
            $table->dropIndex('journals_is_closing_index');
            $table->dropIndex('journals_period_revaluation_index');
            $table->dropColumn(['is_closing', 'is_revaluation', 'posted_in_soft_closed', 'posted_in_reopened_period']);
        });
    }
};
