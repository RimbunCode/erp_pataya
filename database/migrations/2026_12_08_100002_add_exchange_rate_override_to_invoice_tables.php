<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Alasan dan pelaku kurs ketikan Sales Invoice dan Purchase Invoice (Finance Fase 4, tugas lanjutan U-10-2),
     * sama dengan kolom milik `payment_entries`. Hanya ditulis service faktur. Tanpa foreign key: ini catatan, dan
     * menambah kolom ber-FK membangun ulang tabel di SQLite (tes). Kolom aditif dan nullable, aman untuk data lama.
     */
    public function up(): void {
        foreach (['sales_invoices', 'purchase_invoices'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('exchange_rate_override_reason', 500)->nullable();
                $table->ulid('exchange_rate_override_by_id')->nullable();
            });
        }
    }

    public function down(): void {
        foreach (['sales_invoices', 'purchase_invoices'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['exchange_rate_override_reason', 'exchange_rate_override_by_id']);
            });
        }
    }
};
