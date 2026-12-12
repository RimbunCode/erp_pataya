<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jejak penerapan tagihan saat retur Sales/Purchase Invoice disetujui (spek finance-p4-ar-ap-fx, B-2, keputusan pemilik
     * produk 12 Desember 2026): satu baris per baris retur yang menyimpan jalur (baris SO/PO, baris Purchase Receipt, atau
     * tidak ada) dan selisih `billed_quantity` yang benar-benar diterapkan, supaya pembatalan retur membalik persis itu dan
     * tidak menebak ulang dari keadaan saat pembatalan. Retur tanpa baris di tabel ini (data lama) memakai perilaku lama.
     *
     * Hanya service retur (`ReturnedQuantityRestorer`) yang menulis tabel ini. Tanpa FK karena `return_type` polimorfik
     * (Sales atau Purchase Invoice); baris tidak pernah diubah sesudah ditulis.
     */
    public function up(): void {
        Schema::create('return_billing_applications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('return_type', 120);
            $table->ulid('return_id');
            $table->ulid('return_item_id');
            $table->string('target_type', 16);
            $table->ulid('target_id')->nullable();
            $table->double('requested_quantity')->default(0);
            $table->double('applied_quantity')->default(0);
            $table->timestamps();

            $table->index(['return_type', 'return_id'], 'return_billing_applications_return_index');
        });
    }

    public function down(): void {
        Schema::dropIfExists('return_billing_applications');
    }
};
