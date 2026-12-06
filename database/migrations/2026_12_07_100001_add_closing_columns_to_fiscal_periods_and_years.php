<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Siklus status periode tiga nilai (Finance Fase 6, Requirement 1.1 dan 1.3): `open`, `soft_closed`,
     * `hard_closed`. Kolom `status` sudah `string(16)` sejak Fase 1, jadi nilai baru tidak butuh perubahan tipe.
     *
     * Migrasi data (aditif, dapat dibalik): status `closed` Fase 1 menjadi `hard_closed`; `closed_at` dan
     * `closed_by_id` disalin ke `hard_closed_at`/`hard_closed_by_id`. Kolom `closed_at`/`closed_by_id` lama
     * dipertahankan sebagai "penutupan terakhir" (soft atau hard) supaya daftar periode tetap terbaca.
     *
     * `down()`: status `hard_closed` dan `soft_closed` kembali menjadi `closed` SEBELUM kolom baru dibuang
     * (`soft_closed` menjadi `closed` karena itu pilihan yang lebih ketat, bukan lebih longgar, dari keadaannya
     * semula). Kolom `closing_journal_id` pada `fiscal_years` hanya diisi Task 8; tahun `closed` tetap `closed`.
     */
    public function up(): void {
        Schema::table('fiscal_periods', function (Blueprint $table) {
            $table->timestamp('soft_closed_at')->nullable();
            $table->foreignUlid('soft_closed_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamp('hard_closed_at')->nullable();
            $table->foreignUlid('hard_closed_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignUlid('reopened_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->text('reopen_reason')->nullable();
        });

        DB::table('fiscal_periods')->where('status', 'closed')->update([
            'status'            => 'hard_closed',
            'hard_closed_at'    => DB::raw('closed_at'),
            'hard_closed_by_id' => DB::raw('closed_by_id'),
        ]);

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->foreignUlid('closing_journal_id')->nullable()->references('id')->on('journals')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignUlid('closed_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void {
        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->dropForeign(['closing_journal_id']);
            $table->dropForeign(['closed_by_id']);
            $table->dropColumn(['closing_journal_id', 'closed_at', 'closed_by_id']);
        });

        DB::table('fiscal_periods')->whereIn('status', ['hard_closed', 'soft_closed'])->update([
            'status'       => 'closed',
            'closed_at'    => DB::raw('COALESCE(closed_at, hard_closed_at, soft_closed_at)'),
            'closed_by_id' => DB::raw('COALESCE(closed_by_id, hard_closed_by_id, soft_closed_by_id)'),
        ]);

        Schema::table('fiscal_periods', function (Blueprint $table) {
            $table->dropForeign(['soft_closed_by_id']);
            $table->dropForeign(['hard_closed_by_id']);
            $table->dropForeign(['reopened_by_id']);
            $table->dropColumn([
                'soft_closed_at', 'soft_closed_by_id', 'hard_closed_at', 'hard_closed_by_id',
                'reopened_at', 'reopened_by_id', 'reopen_reason',
            ]);
        });
    }
};
