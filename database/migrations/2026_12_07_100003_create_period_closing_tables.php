<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tabel penutupan periode dan revaluasi FX (Finance Fase 6, Requirement 1.3, 2.1, 4.1, 10.2).
     *
     * `fx_revaluations` memakai `DataTable` (izin `select`/`read`/`post`), sehingga `is_example` (+ indeks) dan
     * `have_transactions` dideklarasikan eksplisit (F-12): `initPermissions()` no-op pada tabel ini. Tabel lain tidak
     * memakai `DataTable` (pola `PostingProfileAccount`), jadi tanpa kolom itu. `period_close_runs` dibuat lebih dulu
     * karena dirujuk `fiscal_period_transitions`.
     */
    public function up(): void {
        Schema::create('period_close_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('fiscal_period_id')->references('id')->on('fiscal_periods')->restrictOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->string('status', 16)->nullable();
            $table->foreignUlid('triggered_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->boolean('stale')->default(false);
            $table->timestamps();

            $table->index(['fiscal_period_id', 'started_at'], 'period_close_runs_period_started_index');
        });

        Schema::create('period_close_run_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('period_close_run_id')->references('id')->on('period_close_runs')->cascadeOnDelete();
            $table->string('check_key', 64);
            $table->string('severity', 16);
            $table->string('status', 16);
            $table->text('message')->nullable();
            $table->json('details')->nullable();
            $table->boolean('overridden')->default(false);
            $table->text('override_reason')->nullable();
            $table->foreignUlid('overridden_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['period_close_run_id', 'check_key'], 'period_close_run_items_run_check_unique');
        });

        Schema::create('fiscal_period_transitions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('fiscal_period_id')->references('id')->on('fiscal_periods')->restrictOnDelete();
            $table->string('from_status', 16);
            $table->string('to_status', 16);
            $table->foreignUlid('user_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->foreignUlid('period_close_run_id')->nullable()->references('id')->on('period_close_runs')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['fiscal_period_id', 'created_at'], 'fiscal_period_transitions_period_created_index');
        });

        Schema::create('fx_revaluations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('fiscal_period_id')->references('id')->on('fiscal_periods')->restrictOnDelete();
            $table->date('as_of_date');
            $table->string('rate_type', 16)->default('closing');
            $table->string('scope', 32)->default('all');
            $table->string('status', 16)->default('posted');
            $table->foreignUlid('journal_id')->references('id')->on('journals')->restrictOnDelete();
            $table->foreignUlid('reversal_journal_id')->nullable()->references('id')->on('journals')->restrictOnDelete();
            $table->date('reverse_on')->nullable();
            $table->decimal('total_gain', 20, 4)->default(0);
            $table->decimal('total_loss', 20, 4)->default(0);
            $table->foreignUlid('created_by_id')->nullable()->references('id')->on('users')->nullOnDelete();
            $table->timestamps();
            $table->boolean('is_example')->default(false);
            $table->index('is_example');
            $table->boolean('have_transactions')->default(false);

            $table->index(['fiscal_period_id', 'scope', 'status'], 'fx_revaluations_period_scope_status_index');
            $table->index(['status', 'reverse_on'], 'fx_revaluations_status_reverse_on_index');
        });

        Schema::create('fx_revaluation_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('fx_revaluation_id')->references('id')->on('fx_revaluations')->cascadeOnDelete();
            $table->foreignUlid('account_id')->references('id')->on('accounts')->restrictOnDelete();
            $table->string('party_type')->nullable();
            $table->string('party_id', 36)->nullable();
            $table->string('document_type')->nullable();
            $table->string('document_id', 36)->nullable();
            $table->string('currency_code', 10);
            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->decimal('foreign_amount', 20, 4);
            $table->decimal('carrying_base', 20, 4);
            $table->decimal('target_base', 20, 4);
            $table->decimal('adjustment', 20, 4);
            $table->decimal('rate', 20, 8);
            $table->date('rate_date')->nullable();
            $table->timestamps();

            $table->index(['party_type', 'party_id'], 'fx_revaluation_lines_party_index');
            $table->index(['document_type', 'document_id'], 'fx_revaluation_lines_document_index');
        });
    }

    public function down(): void {
        Schema::dropIfExists('fx_revaluation_lines');
        Schema::dropIfExists('fx_revaluations');
        Schema::dropIfExists('fiscal_period_transitions');
        Schema::dropIfExists('period_close_run_items');
        Schema::dropIfExists('period_close_runs');
    }
};
