<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proyeksi saldo akun (Finance Fase 5, Task 2.1, Requirement 3.1): agregat debit/kredit per akun, periode fiskal, dan
 * cabang. Cache turunan dari ledger, bukan sumber kebenaran; selalu dapat dibangun ulang dengan
 * `finance:rebuild-balances`.
 *
 * `balance_key` ("akun|periode|cabang", `-` untuk NULL) menjadi kunci unik yang sebenarnya: indeks unik pada kolom
 * nullable tidak mencegah baris NULL ganda, baik di MySQL maupun SQLite. Indeks unik tiga kolom tetap dibuat sesuai
 * spec.
 *
 * Aman dijalankan ulang: DDL MySQL tidak dapat digulung, sehingga tabel sisa migrasi yang terhenti di tengah dibuang
 * lalu dibuat lagi (isinya cache).
 */
return new class extends Migration
{
    public function up(): void {
        Schema::dropIfExists('account_balances');

        Schema::create('account_balances', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('account_id')->references('id')->on('accounts')->restrictOnDelete();
            $table->foreignUlid('fiscal_period_id')->nullable()->references('id')->on('fiscal_periods')->restrictOnDelete();
            $table->foreignUlid('branch_id')->nullable()->references('id')->on('branches')->nullOnDelete();
            $table->string('balance_key', 100);
            $table->decimal('debit_total', 20, 4)->default(0);
            $table->decimal('credit_total', 20, 4)->default(0);
            $table->dateTime('last_journal_at')->nullable();
            $table->timestamps();

            $table->unique('balance_key', 'account_balances_key_unique');
            $table->unique(['account_id', 'fiscal_period_id', 'branch_id'], 'account_balances_dimension_unique');
            $table->index('fiscal_period_id', 'account_balances_period_index');
        });
    }

    public function down(): void {
        Schema::dropIfExists('account_balances');
    }
};
