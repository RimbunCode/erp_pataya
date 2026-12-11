<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Riwayat Faktur Pajak Keluaran (spek finance-tax-invoice-issue, Requirement 1.4, 3.2, 4.2, 4.5): semua nomor yang pernah
     * dicatat pada Sales Invoice, termasuk yang dibatalkan atau diganti, supaya nomor tidak dipakai ulang dan jejaknya
     * tetap ada. Kolom `tax_invoice_*` faktur menyimpan salinan baris berstatus `active` (dibaca Rekap Pajak).
     *
     * Hanya service Faktur Pajak yang menulis tabel ini. Tidak memakai `DataTable`, jadi tanpa kolom runtime
     * (`is_example`, `have_transactions`). Nilai uang bertipe `double` agar sama persis dengan kolom faktur yang
     * disalin. Satu baris `active` per faktur dijaga service di dalam kunci baris faktur (indeks unik parsial tidak
     * tersedia di kedua mesin).
     */
    public function up(): void {
        Schema::create('sales_invoice_tax_invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('sales_invoice_id')->references('id')->on('sales_invoices')->restrictOnDelete();
            $table->string('serial_number', 32)->unique();
            $table->string('transaction_code', 2);
            $table->date('tax_invoice_date');
            $table->string('kind', 16)->default('normal');
            $table->string('status', 16)->default('active');
            $table->foreignUlid('replaces_id')->nullable()->references('id')->on('sales_invoice_tax_invoices')->restrictOnDelete();
            $table->double('dpp_amount')->default(0);
            $table->double('ppn_amount')->default(0);
            $table->text('reason')->nullable();
            $table->foreignUlid('recorded_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();
            $table->foreignUlid('status_changed_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();

            $table->index(['sales_invoice_id', 'status'], 'sales_invoice_tax_invoices_invoice_status_index');
        });
    }

    public function down(): void {
        Schema::dropIfExists('sales_invoice_tax_invoices');
    }
};
