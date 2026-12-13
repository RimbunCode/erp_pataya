<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jumlah reservasi stok yang benar-benar dilepas saat dokumen disetujui (satuan stok): `reservations` pada baris Delivery
 * Note dan `incomings` pada baris Purchase Receipt. Pengurangan reservasi terpotong di nol (mis. pengiriman melebihi
 * pesanan, atau gudang berbeda dari gudang reservasi), sehingga pembatalan harus mengembalikan persis jumlah ini.
 * Null = dokumen lama sebelum kolom ada (dipulihkan penuh, dibatasi sisa pesanan).
 */
return new class extends Migration
{
    public function up(): void {
        Schema::table('delivery_note_items', function (Blueprint $table): void {
            $table->decimal('reservation_released', 20, 6)->nullable();
        });
        Schema::table('purchase_receipt_items', function (Blueprint $table): void {
            $table->decimal('incoming_released', 20, 6)->nullable();
        });
    }

    public function down(): void {
        Schema::table('delivery_note_items', function (Blueprint $table): void {
            $table->dropColumn('reservation_released');
        });
        Schema::table('purchase_receipt_items', function (Blueprint $table): void {
            $table->dropColumn('incoming_released');
        });
    }
};
