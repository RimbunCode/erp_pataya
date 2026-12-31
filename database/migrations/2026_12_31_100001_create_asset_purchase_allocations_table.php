<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit baris faktur yang dialokasikan ke baris penerimaan untuk penilaian aset (keputusan pemilik produk 31 Desember 2026).
 * Disimpan, bukan disimpulkan dari tautan aset: aset hanya menyimpan satu faktur. Tidak dipakai untuk `billed_quantity`
 * (itu milik `return_billing_applications`).
 */
return new class extends Migration
{
    public function up(): void {
        Schema::create('asset_purchase_allocations', function (Blueprint $table): void {
            $table->id();
            $table->ulid('purchase_invoice_item_id');
            $table->ulid('purchase_receipt_item_id')->index();
            // Satuan stok.
            $table->double('units');
            $table->timestamps();
            $table->unique(['purchase_invoice_item_id', 'purchase_receipt_item_id'], 'asset_purchase_allocations_line_row_unique');
        });
    }

    public function down(): void {
        Schema::dropIfExists('asset_purchase_allocations');
    }
};
