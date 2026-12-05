<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Isian antarmuka alokasi pada draft Payment Entry (Finance Fase 4, Task 10):
     *
     * - `allocation_lines`: baris alokasi yang diminta pada pembayaran tanpa `paymentable`. Hanya permintaan; baris
     *   `payment_allocations` baru dibuat saat disetujui (Requirement 5.7) dan divalidasi ulang di sana.
     * - `exchange_rate_override_reason`: alasan kurs yang diketik berbeda dari master (Requirement 3.5, 11.2).
     */
    public function up(): void {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->json('allocation_lines')->nullable();
            $table->string('exchange_rate_override_reason', 500)->nullable();
        });
    }

    public function down(): void {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->dropColumn(['allocation_lines', 'exchange_rate_override_reason']);
        });
    }
};
