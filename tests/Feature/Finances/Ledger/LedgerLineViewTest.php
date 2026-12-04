<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Models\Finances\Account;
use App\Models\Finances\AccountBalance;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Report\LedgerLineRow;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AssertsAccountBalances;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 2.1 dan 2.6: view `report_ledger_line_view` dan migration proyeksi (Requirement 1.1-1.3, 1.6).
 */
class LedgerLineViewTest extends TestCase {
    use AssertsAccountBalances, BuildsFinanceFixtures, RefreshDatabase;

    private Account $cash;
    private Account $revenue;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, StockEntry::class, StockLedgerEntry::class]);
        $this->cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        app(FiscalPeriodService::class)->generateYear(2026);
    }

    private function postEntry(float $amount, ?StockEntry $source = null): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-11-04 10:00:00'),
            lines: [new JournalLineDraft($this->cash->id, debit: $amount), new JournalLineDraft($this->revenue->id, credit: $amount)],
            source: $source,
            branchId: $this->branch->id,
            description: 'Uji view',
        ));
    }

    private function viewRows(): Collection {
        return DB::table('report_ledger_line_view')->orderBy('journal_code')->orderBy('line_no')->get();
    }

    public function test_view_exposes_line_journal_account_and_source_attributes(): void {
        $entry   = $this->makeStockEntry();
        $journal = $this->postEntry(100, $entry);

        $row = $this->viewRows()->first();

        $this->assertSame($journal->id, $row->journal_id);
        $this->assertSame($journal->code, $row->journal_code);
        $this->assertSame($journal->fiscal_period_id, $row->fiscal_period_id);
        $this->assertSame($this->branch->id, $row->branch_id);
        $this->assertSame(
            [$this->cash->id, '1100', 'Kas', 'asset', 'balance_sheet', 'debit', 'cash'],
            [$row->account_id, $row->account_number, $row->account_name, $row->root_type, $row->report_type, $row->balance_type, $row->account_type],
        );
        $this->assertSame([StockEntry::class, $entry->id], [$row->source_type, $row->source_id]);
        $this->assertEqualsWithDelta(100, (float) $row->debit, 0.00001);
        $this->assertSame('Uji view', $row->description);
        $this->assertSame([0, 0], [(int) $row->journal_missing, (int) $row->legacy_unbalanced]);
        foreach (['partyable_type', 'partyable_id', 'tax_rule_version_id', 'foreign_currency_code', 'foreign_debit', 'foreign_credit', 'exchange_rate'] as $column) {
            $this->assertTrue(property_exists($row, $column), "Kolom {$column} harus ada.");
        }
    }

    public function test_reversed_journals_stay_while_voided_journals_and_soft_deleted_lines_disappear(): void {
        $entry    = $this->makeStockEntry();
        $original = $this->postEntry(100, $entry);
        app(JournalReversalService::class)->reverse($original);
        $other = $this->postEntry(7);

        $this->assertCount(6, $this->viewRows(), 'Jurnal reversed dan pembaliknya tetap tampil.');

        $entry->fresh()->update(['status' => [FormStatus::CANCELED]]);
        $this->assertSame([$other->id], $this->viewRows()->pluck('journal_id')->unique()->values()->all());

        DB::table('general_ledgers')->where('journal_id', $other->id)->where('line_no', 1)->update(['deleted_at' => now()]);
        $this->assertSame([2], $this->viewRows()->pluck('line_no')->all(), 'Baris soft-deleted tidak tampil.');

        DB::table('journals')->where('id', $other->id)->update(['status' => 'voided']);
        $this->assertCount(0, $this->viewRows(), 'Baris aktif milik jurnal voided tidak tampil.');
    }

    public function test_lines_without_a_journal_stay_visible_and_are_projected_into_the_null_period(): void {
        $this->allowLegacyLedgerRows();
        $entry = $this->makeStockEntry();
        $this->makeBalancedPosting($entry, $this->cash, $this->revenue, 50, '2026-11-04 10:00:00');

        $rows = $this->viewRows();

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame(1, (int) $row->journal_missing);
            $this->assertNull($row->journal_id);
            $this->assertNull($row->fiscal_period_id);
            $this->assertSame([StockEntry::class, $entry->id], [$row->source_type, $row->source_id]);
        }

        app(AccountBalanceProjector::class)->rebuild();
        $this->assertProjectionMatchesLedger();
        $this->assertSame(2, DB::table('account_balances')->whereNull('fiscal_period_id')->count());

        // Pembatalan dokumen pra-backfill: baris tanpa jurnal juga dikurangkan.
        $entry->fresh()->update(['status' => [FormStatus::CANCELED]]);
        $this->assertCount(0, $this->viewRows());
        $this->assertProjectionMatchesLedger();
    }

    public function test_legacy_unbalanced_journals_are_flagged(): void {
        $journal = $this->postEntry(100);
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);

        $this->assertSame([1, 1], $this->viewRows()->map(fn (object $row) => (int) $row->legacy_unbalanced)->all());
    }

    public function test_migrations_can_run_again_and_roll_back(): void {
        $table = require database_path('migrations/2026_12_04_100010_create_account_balances_table.php');
        $view  = require database_path('migrations/2026_12_04_100011_create_report_ledger_line_view.php');
        $views = fn () => array_column(Schema::getViews(), 'name');

        $view->up();
        $view->up();
        $this->assertContains('report_ledger_line_view', $views());

        $view->down();
        $table->down();
        $this->assertNotContains('report_ledger_line_view', $views());
        $this->assertFalse(Schema::hasTable('account_balances'));

        $table->up();
        $table->up();
        $view->up();
        $this->postEntry(5);
        $this->assertSame(2, DB::table('account_balances')->count());
    }

    public function test_new_models_do_not_add_runtime_columns_or_permissions(): void {
        $columns     = Schema::getColumnListing('report_ledger_line_view');
        $permissions = DB::table('permissions')->count();

        LedgerLineRow::initPermissions();

        $this->assertSame($columns, Schema::getColumnListing('report_ledger_line_view'));
        $this->assertSame($permissions, DB::table('permissions')->count());
        $this->assertFalse(method_exists(AccountBalance::class, 'initPermissions'));

        $this->postEntry(5);
        $this->assertSame(2, LedgerLineRow::query()->count());
    }
}
