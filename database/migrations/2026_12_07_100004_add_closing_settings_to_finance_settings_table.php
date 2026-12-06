<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Setting penutupan periode (Finance Fase 6, Task 2.4): `finance_close_sequential` (D-23, disetujui 4 Desember
     * 2026: periode ditutup berurutan; default true) dan `finance_pending_doc_check_types` (jenis dokumen yang
     * diperiksa `PendingDocumentsCheck`, Task 4; null = bawaan). `finance_enforce_fiscal_period` tidak berubah dan
     * tetap false secara bawaan.
     */
    public function up(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->boolean('close_sequential')->default(true);
            $table->json('pending_doc_check_types')->nullable();
        });
    }

    public function down(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->dropColumn(['close_sequential', 'pending_doc_check_types']);
        });
    }
};
