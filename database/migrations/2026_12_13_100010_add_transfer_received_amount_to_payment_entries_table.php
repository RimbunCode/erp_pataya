<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jumlah yang diterima rekening tujuan, dalam mata uang rekening tujuan (T-4a, keputusan pemilik produk
     * 13 Desember 2026). Hanya diisi Payment Entry `internal_transfer` bila mata uang rekening tujuan berbeda dari mata
     * uang rekening asal (mata uang pembayaran); kosong pada semua kasus lain.
     */
    public function up(): void {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->double('transfer_received_amount')->nullable();
        });
    }

    public function down(): void {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->dropColumn('transfer_received_amount');
        });
    }
};
