<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Alokasi pembayaran (Finance Fase 4, Requirement 5.1; design.md "Alokasi, retur, uang muka"): satu baris per bagian
     * pembayaran yang dipakai melunasi satu dokumen. Baris tidak diubah selain `active` menjadi `reversed`.
     *
     * `allocated_at`/`reversed_at` adalah tanggal efektif (keputusan K2) agar `openItems` benar untuk `asOf` di masa
     * lalu. `journal_id` menunjuk jurnal pelunasan (diisi mulai Task 7/9). FK memakai `restrictOnDelete`: Payment Entry
     * atau jurnal yang punya alokasi tidak dapat dihapus permanen.
     *
     * `is_example` (+ indeks) dan `have_transactions` dideklarasikan eksplisit (F-12, Requirement 12.3) sehingga
     * `DataTable::initPermissions()` no-op pada tabel ini. Nama indeks diberikan pendek karena batas 64 karakter MySQL.
     */
    public function up(): void {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('payment_entry_id');
            $table->string('allocatable_type');
            $table->ulid('allocatable_id');
            $table->string('kind', 32);
            $table->decimal('allocated_amount', 20, 4);
            $table->decimal('payment_amount', 20, 4);
            $table->decimal('invoice_rate', 20, 8)->nullable();
            $table->decimal('payment_rate', 20, 8)->nullable();
            $table->decimal('base_at_invoice_rate', 20, 4);
            $table->decimal('base_at_payment_rate', 20, 4);
            $table->decimal('realized_fx', 20, 4);
            $table->string('status', 16)->default('active');
            $table->date('allocated_at');
            $table->date('reversed_at')->nullable();
            $table->boolean('legacy')->default(false);
            $table->foreignUlid('journal_id')->nullable();
            $table->timestamps();
            $table->boolean('is_example')->default(false);
            $table->index('is_example');
            $table->boolean('have_transactions')->default(false);

            $table->index(['allocatable_type', 'allocatable_id', 'status'], 'payment_allocations_allocatable_status_index');
            $table->index(['payment_entry_id', 'status'], 'payment_allocations_payment_entry_index');
            $table->foreign('payment_entry_id', 'payment_allocations_payment_entry_foreign')->references('id')->on('payment_entries')->restrictOnDelete();
            $table->foreign('journal_id', 'payment_allocations_journal_foreign')->references('id')->on('journals')->restrictOnDelete();
        });
    }

    public function down(): void {
        Schema::dropIfExists('payment_allocations');
    }
};
