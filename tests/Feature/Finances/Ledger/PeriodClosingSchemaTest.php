<?php

namespace Tests\Feature\Finances\Ledger;

use App\Models\Core\Currency;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\Finances\YearEndClosing;
use App\Models\User\Permission;
use App\Services\Core\Setting\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 2: skema aditif penutupan periode dan revaluasi (Requirement 1.1, 1.3, 1.4, 10.2, 10.3) dan
 * setting `finance_close_sequential`/`finance_pending_doc_check_types`. Sengaja memakai `RefreshDatabase` polos
 * (bukan `setUpFinanceFixtures`, yang menambah `is_example` ke semua tabel lebih dulu dan menyembunyikan kolom yang
 * hilang), seperti `PostingSchemaTest`.
 */
class PeriodClosingSchemaTest extends TestCase {
    use RefreshDatabase;

    private const MIGRATIONS = [
        '2026_12_07_100001_add_closing_columns_to_fiscal_periods_and_years',
        '2026_12_07_100002_add_closing_flags_to_journals_table',
        '2026_12_07_100003_create_period_closing_tables',
        '2026_12_07_100004_add_closing_settings_to_finance_settings_table',
        '2026_12_08_100001_add_is_closing_to_report_ledger_line_view',
    ];

    /**
     * @return array{columns: array<string, array<string, mixed>>, indexes: array<string, array<string, mixed>>}
     */
    private function snapshot(string $table): array {
        $columns = [];
        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = ['type' => $column['type'], 'nullable' => $column['nullable'], 'default' => $column['default']];
        }
        ksort($columns);

        $indexes = [];
        foreach (Schema::getIndexes($table) as $index) {
            $indexes[$index['name']] = ['columns' => $index['columns'], 'unique' => $index['unique'], 'primary' => $index['primary']];
        }
        ksort($indexes);

        return ['columns' => $columns, 'indexes' => $indexes];
    }

    public function test_init_permissions_is_a_noop_on_the_new_datatable_table(): void {
        $table  = (new FxRevaluation)->getTable();
        $before = $this->snapshot($table);

        FxRevaluation::initPermissions();

        $this->assertSame($before, $this->snapshot($table), 'initPermissions() mengubah skema fx_revaluations.');
        $this->assertSame(['is_example'], $before['indexes']['fx_revaluations_is_example_index']['columns']);
        $this->assertArrayHasKey('have_transactions', $before['columns']);
        foreach (['code', 'submitted_at', 'canceled_at', 'parent_id', 'lft', 'rgt', 'depth'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $before['columns']);
        }
    }

    public function test_year_end_closing_init_permissions_does_not_change_the_shared_fiscal_years_table(): void {
        $before = $this->snapshot('fiscal_years');

        YearEndClosing::initPermissions();
        YearEndClosing::initPermissions();

        $this->assertSame($before, $this->snapshot('fiscal_years'), 'initPermissions() mengubah skema fiscal_years (tabel dipakai bersama FiscalYear).');
        foreach (['closing_journal_id', 'closed_at', 'closed_by_id'] as $column) {
            $this->assertArrayHasKey($column, $before['columns']);
        }
        foreach (['code', 'submitted_at', 'canceled_at', 'parent_id', 'lft', 'rgt', 'depth'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $before['columns']);
        }
    }

    public function test_child_and_history_tables_do_not_use_datatable_columns(): void {
        foreach (['period_close_runs', 'period_close_run_items', 'fiscal_period_transitions', 'fx_revaluation_lines'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertFalse(Schema::hasColumn($table, 'is_example'), "{$table} tidak memakai DataTable.");
        }
    }

    public function test_new_tables_have_the_columns_of_the_design(): void {
        $expected = [
            'fiscal_period_transitions' => ['fiscal_period_id', 'from_status', 'to_status', 'user_id', 'reason', 'period_close_run_id', 'created_at'],
            'period_close_runs'         => ['fiscal_period_id', 'started_at', 'finished_at', 'status', 'triggered_by_id', 'stale'],
            'period_close_run_items'    => ['period_close_run_id', 'check_key', 'severity', 'status', 'message', 'details', 'overridden', 'override_reason', 'overridden_by_id'],
            'fx_revaluations'           => ['fiscal_period_id', 'as_of_date', 'rate_type', 'scope', 'status', 'journal_id', 'reversal_journal_id', 'reverse_on', 'total_gain', 'total_loss', 'created_by_id'],
            'fx_revaluation_lines'      => ['fx_revaluation_id', 'account_id', 'party_type', 'party_id', 'document_type', 'document_id', 'currency_code', 'foreign_amount', 'carrying_base', 'target_base', 'adjustment', 'rate', 'rate_date'],
            'fiscal_periods'            => ['soft_closed_at', 'soft_closed_by_id', 'hard_closed_at', 'hard_closed_by_id', 'reopened_at', 'reopened_by_id', 'reopen_reason'],
            'fiscal_years'              => ['closing_journal_id', 'closed_at', 'closed_by_id'],
            'journals'                  => ['is_closing', 'is_revaluation', 'posted_in_soft_closed', 'posted_in_reopened_period'],
        ];

        foreach ($expected as $table => $columns) {
            $this->assertTrue(Schema::hasColumns($table, $columns), "{$table} kekurangan kolom.");
        }

        $this->assertTrue($this->snapshot('period_close_run_items')['indexes']['period_close_run_items_run_check_unique']['unique']);
        $this->assertTrue($this->snapshot('fiscal_period_transitions')['columns']['period_close_run_id']['nullable']);
        $this->assertTrue($this->snapshot('fiscal_years')['columns']['closing_journal_id']['nullable']);
    }

    public function test_journal_flags_default_to_false_and_are_indexed(): void {
        $snapshot = $this->snapshot('journals');

        foreach (['is_closing', 'is_revaluation', 'posted_in_soft_closed', 'posted_in_reopened_period'] as $column) {
            $this->assertFalse($snapshot['columns'][$column]['nullable'], $column);
            $this->assertContains((string) $snapshot['columns'][$column]['default'], ['0', "'0'", 'false'], "{$column} default false.");
        }
        $this->assertSame(['is_closing'], $snapshot['indexes']['journals_is_closing_index']['columns']);
        $this->assertSame(['fiscal_period_id', 'is_revaluation'], $snapshot['indexes']['journals_period_revaluation_index']['columns']);

        $guarded = (new Journal)->getGuarded();
        foreach (['is_closing', 'is_revaluation', 'posted_in_soft_closed', 'posted_in_reopened_period'] as $column) {
            $this->assertContains($column, $guarded, "{$column} tidak boleh diisi lewat mass assignment.");
        }
    }

    public function test_closed_status_migrates_to_hard_closed_and_back_reversibly(): void {
        $year = FiscalYear::forceCreate(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
        $make = fn (string $name, string $status, ?string $closedAt = null) => FiscalPeriod::forceCreate([
            'fiscal_year_id' => $year->id, 'name' => $name, 'start_date' => "{$name}-01", 'end_date' => "{$name}-28", 'status' => $status, 'closed_at' => $closedAt,
        ]);
        $make('2026-01', 'hard_closed', '2026-02-01 00:00:00');
        $make('2026-02', 'soft_closed', '2026-03-01 00:00:00');
        $make('2026-03', 'open');

        // SQLite membangun ulang tabel saat kolom berkunci asing dibuang. Di dalam transaksi tes `PRAGMA foreign_keys` tidak
        // dapat dimatikan, jadi pemeriksaan kunci asing ditunda sampai commit (yang tidak pernah terjadi pada tes).
        DB::statement('PRAGMA defer_foreign_keys = ON');

        // Mundur ke keadaan Fase 1: hard dan soft close sama-sama menjadi `closed` (yang lebih ketat, bukan lebih longgar).
        $this->runMigrations('down');
        $this->assertSame(['2026-01' => 'closed', '2026-02' => 'closed', '2026-03' => 'open'], DB::table('fiscal_periods')->orderBy('name')->pluck('status', 'name')->all());
        $this->assertFalse(Schema::hasColumn('fiscal_periods', 'hard_closed_at'));
        $this->assertFalse(Schema::hasColumn('journals', 'is_closing'));
        $this->assertFalse(Schema::hasColumn('report_ledger_line_view', 'is_closing'), 'Mundur memulihkan view tanpa kolom is_closing.');
        $this->assertTrue(Schema::hasColumn('report_ledger_line_view', 'legacy_unbalanced'));
        $this->assertFalse(Schema::hasTable('fx_revaluations'));
        $this->assertFalse(Schema::hasColumn('finance_settings', 'close_sequential'));

        // Maju lagi: status `closed` Fase 1 menjadi `hard_closed` dengan jejak waktu disalin.
        $this->runMigrations('up');
        $periods = DB::table('fiscal_periods')->orderBy('name')->get()->keyBy('name');
        $this->assertSame('hard_closed', $periods['2026-01']->status);
        $this->assertSame('hard_closed', $periods['2026-02']->status);
        $this->assertSame('2026-02-01 00:00:00', $periods['2026-01']->hard_closed_at);
        $this->assertSame('open', $periods['2026-03']->status);
        $this->assertTrue(Schema::hasColumns('journals', ['is_closing', 'is_revaluation', 'posted_in_soft_closed', 'posted_in_reopened_period']));
        $this->assertTrue(Schema::hasColumn('report_ledger_line_view', 'is_closing'), 'Maju menambahkan kolom is_closing pada view.');
        $this->assertTrue(Schema::hasTable('fx_revaluation_lines'));
        $this->assertTrue(Schema::hasColumns('finance_settings', ['close_sequential', 'pending_doc_check_types']));
    }

    /**
     * @param  'up'|'down'  $direction
     */
    private function runMigrations(string $direction): void {
        $names = $direction === 'up' ? self::MIGRATIONS : array_reverse(self::MIGRATIONS);
        foreach ($names as $name) {
            $migration = require database_path("migrations/{$name}.php");
            $migration->{$direction}();
        }
    }

    public function test_fiscal_period_permissions_include_the_closing_actions(): void {
        FiscalPeriod::initPermissions();
        FxRevaluation::initPermissions();

        $period = Permission::where('model', FiscalPeriod::class)->firstOrFail();
        foreach (['select', 'read', 'write', 'close_period', 'hard_close_period', 'reopen_period', 'post_in_soft_closed', 'override_close_warning'] as $action) {
            $this->assertContains($action, $period->permissions, "FiscalPeriod harus memiliki izin {$action}.");
        }

        $revaluation = Permission::where('model', FxRevaluation::class)->firstOrFail();
        foreach (['select', 'read', 'post'] as $action) {
            $this->assertContains($action, $revaluation->permissions, "FxRevaluation harus memiliki izin {$action}.");
        }
        foreach (['create', 'write', 'delete'] as $action) {
            $this->assertNotContains($action, $revaluation->permissions, "FxRevaluation tidak boleh memiliki izin {$action}.");
        }
    }

    public function test_closing_settings_default_and_validate(): void {
        $settings = app(SettingsService::class);
        $current  = $settings->get(FinanceSetting::class);

        $this->assertTrue((bool) $current->close_sequential, 'D-23: berurutan secara bawaan.');
        $this->assertNull($current->pending_doc_check_types);
        $this->assertFalse((bool) $current->enforce_fiscal_period, 'Penegakan periode tetap nonaktif secara bawaan.');

        $settings->update(FinanceSetting::class, ['close_sequential' => false, 'pending_doc_check_types' => ['sales_invoice', 'purchase_invoice']]);
        $fresh = $settings->get(FinanceSetting::class)->refresh();
        $this->assertFalse((bool) $fresh->close_sequential);
        $this->assertSame(['sales_invoice', 'purchase_invoice'], $fresh->pending_doc_check_types);

        // Jenis tak dikenal dan elemen yang bukan string (termasuk array bertingkat) ditolak dengan galat validasi (422),
        // bukan galat konversi.
        foreach ([['bukan_jenis_dokumen'], [['sales_invoice']], [[['sales_invoice']]], [1], [null], [true]] as $invalid) {
            try {
                $settings->update(FinanceSetting::class, ['pending_doc_check_types' => $invalid]);
                $this->fail('Nilai tidak sah harus ditolak: ' . json_encode($invalid));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('pending_doc_check_types', $e->errors());
            }
        }
        $this->assertSame(['sales_invoice', 'purchase_invoice'], $settings->get(FinanceSetting::class)->refresh()->pending_doc_check_types);
    }

    public function test_currencies_table_is_still_referenced_by_revaluation_lines(): void {
        // Baris revaluasi memakai kode mata uang asing yang sah (FK ke currencies.code).
        $this->assertTrue(Schema::hasTable((new Currency)->getTable()));
        $this->assertTrue(collect(Schema::getForeignKeys('fx_revaluation_lines'))->contains(fn (array $fk) => $fk['foreign_table'] === 'currencies'));
    }
}
