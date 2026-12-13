<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jejak penerapan retur Delivery Note dan Purchase Receipt (spek finance-p4-ar-ap-fx, keputusan pemilik produk 13 Desember
     * 2026): satu baris per baris retur yang menyimpan persis efek yang diterapkan saat persetujuan (kuantitas stok, kuantitas
     * yang menambah `returned_quantity` baris asal, kuantitas yang mengubah baris Sales/Purchase Order, layer FIFO yang dipindah,
     * dan efek tambahan seperti substitusi), supaya pembatalan retur membalik persis itu tanpa menebak ulang dari keadaan saat
     * pembatalan. Pola yang sama dengan `return_billing_applications` (B-2).
     *
     * Hanya service retur yang menulis tabel ini. Tanpa FK karena `return_type` polimorfik (Delivery Note atau Purchase
     * Receipt). `reversed_at` terisi saat retur dibatalkan: baris itu tidak dihitung lagi sebagai pemakai kapasitas layer
     * dokumen asal dan tidak dibalik dua kali.
     */
    public function up(): void {
        Schema::create('stock_return_applications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('return_type', 120);
            $table->ulid('return_id');
            $table->ulid('return_item_id');
            $table->ulid('origin_item_id')->nullable();
            $table->ulid('stock_id')->nullable();
            $table->double('stock_quantity')->default(0);
            $table->double('origin_quantity')->default(0);
            $table->double('source_quantity')->default(0);
            $table->json('layers')->nullable();
            $table->json('effects')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['return_type', 'return_id'], 'stock_return_applications_return_index');
            $table->index(['return_type', 'origin_item_id'], 'stock_return_applications_origin_index');
        });
    }

    public function down(): void {
        Schema::dropIfExists('stock_return_applications');
    }
};
