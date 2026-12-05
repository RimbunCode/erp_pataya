<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jejak pelaku kurs ketikan (Finance Fase 4, keputusan pemilik produk 5 Desember 2026, P1): pengguna berizin
     * `override_exchange_rate` yang mengetik atau menyimpan kurs Payment Entry selagi sakelar pelunasan nyala. Hanya
     * ditulis `PaymentEntryService`. Tanpa foreign key: ini catatan, dan menambah kolom ber-FK membangun ulang tabel
     * di SQLite (tes).
     */
    public function up(): void {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->ulid('exchange_rate_override_by_id')->nullable();
        });
    }

    public function down(): void {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->dropColumn('exchange_rate_override_by_id');
        });
    }
};
