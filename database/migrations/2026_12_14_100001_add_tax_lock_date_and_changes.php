<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kunci masa pajak PPN (Finance Fase 6, Task 12, Requirement 11): `finance_settings.tax_lock_date` (null = tidak ada
     * kunci) dan riwayat perubahannya di `tax_lock_changes` (siapa, kapan, nilai lama dan baru, alasan). Riwayat hanya
     * ditulis `TaxPeriodLockService`; tanpa `updated_at` karena tidak pernah diubah.
     */
    public function up(): void {
        Schema::table('finance_settings', function (Blueprint $table) {
            $table->date('tax_lock_date')->nullable();
        });

        Schema::create('tax_lock_changes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->date('old_date')->nullable();
            $table->date('new_date')->nullable();
            $table->text('reason')->nullable();
            $table->foreignUlid('changed_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void {
        Schema::dropIfExists('tax_lock_changes');

        Schema::table('finance_settings', function (Blueprint $table) {
            $table->dropColumn('tax_lock_date');
        });
    }
};
