<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Services\Finances\Audit\BalanceSnapshotService;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AssertsAccountBalances;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 10.1 dan 10.2 (Requirement 10.1, 10.3, 10.4): `accounts.balance_amount` menjadi cermin yang
 * diperbarui `AccountBalanceProjector` dalam transaksi posting, bertanda menurut `balance_type`. `lockForUpdate` tidak
 * berefek di SQLite, jadi konkurensi tidak diuji di sini (pola penguncian dipakai ulang, bukan jalur baru).
 */
class BalanceMirrorTest extends TestCase {
    use AssertsAccountBalances, BuildsFinanceFixtures, RefreshDatabase;

    private Account $cash;
    private Account $revenue;
    private Account $expense;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, StockEntry::class, StockLedgerEntry::class]);
        $this->cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->expense = $this->makeAccount('5100', 'Beban', 'expense', 'debit');
        app(FiscalPeriodService::class)->generateYear(2026);
    }

    private function postEntry(float|string $amount, string $date = '2026-11-04 10:30:00', ?StockEntry $source = null, ?Account $debit = null, ?Account $credit = null): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft(($debit ?? $this->cash)->id, debit: $amount),
                new JournalLineDraft(($credit ?? $this->revenue)->id, credit: $amount),
            ],
            source: $source,
            branchId: $this->branch->id,
        ));
    }

    private function mirror(Account $account): float {
        return (float) DB::table('accounts')->where('id', $account->id)->value('balance_amount');
    }

    public function test_posting_updates_the_mirror_signed_by_balance_type(): void {
        $this->postEntry(100);
        $this->postEntry(25.5, debit: $this->expense, credit: $this->revenue);

        // Debit-normal: debit − kredit. Kredit-normal: kredit − debit, sehingga saldo normalnya positif.
        $this->assertEqualsWithDelta(100, $this->mirror($this->cash), 0.0001);
        $this->assertEqualsWithDelta(25.5, $this->mirror($this->expense), 0.0001);
        $this->assertEqualsWithDelta(125.5, $this->mirror($this->revenue), 0.0001);
        $this->assertEqualsWithDelta(100, Account::find($this->cash->id)->balance_amount, 0.0001, 'Model tetap membaca float.');
        $this->assertMirrorMatchesLedger();
    }

    public function test_an_account_without_balance_type_is_treated_as_debit_normal(): void {
        $odd = $this->makeAccount('9999', 'Tanpa Tipe', 'asset', null);
        $this->postEntry(40, debit: $odd);

        $this->assertEqualsWithDelta(40, $this->mirror($odd), 0.0001);
        $this->assertMirrorMatchesLedger();
    }

    public function test_the_mirror_follows_reversals_and_cancels_without_double_counting(): void {
        $entry   = $this->makeStockEntry();
        $other   = $this->makeStockEntry();
        $journal = $this->postEntry(100, source: $entry);
        $this->postEntry(30, source: $other);

        app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse('2026-12-02'));
        $this->assertEqualsWithDelta(30, $this->mirror($this->cash), 0.0001, 'Reversal menetralkan jurnal asal.');
        $this->assertMirrorMatchesLedger();

        $entry->fresh()->update(['status' => [FormStatus::CANCELED]]);
        $this->assertEqualsWithDelta(30, $this->mirror($this->cash), 0.0001, 'Void jurnal asal dan pembaliknya tidak mengurangi dua kali.');
        $this->assertEqualsWithDelta(30, $this->mirror($this->revenue), 0.0001);
        $this->assertMirrorMatchesLedger();

        $entry->fresh()->update(['status' => [FormStatus::CANCELED]]);
        $this->assertMirrorMatchesLedger('Menyimpan ulang dokumen batal idempoten.');

        $other->fresh()->update(['status' => [FormStatus::CANCELED]]);
        $this->assertEqualsWithDelta(0, $this->mirror($this->cash), 0.0001);
        $this->assertEqualsWithDelta(0, $this->mirror($this->revenue), 0.0001);
    }

    public function test_a_rolled_back_transaction_rolls_back_the_mirror(): void {
        $this->postEntry(10);

        try {
            DB::transaction(function (): void {
                $this->postEntry(100);
                $this->assertEqualsWithDelta(110, $this->mirror($this->cash), 0.0001);

                throw new RuntimeException('gulung');
            });
        } catch (RuntimeException) {
        }

        $this->assertEqualsWithDelta(10, $this->mirror($this->cash), 0.0001);
        $this->assertEqualsWithDelta(10, $this->mirror($this->revenue), 0.0001);
        $this->assertMirrorMatchesLedger();
    }

    public function test_a_failed_projection_write_leaves_the_mirror_untouched(): void {
        DB::statement('CREATE TRIGGER block_balances BEFORE INSERT ON account_balances BEGIN SELECT RAISE(ABORT, \'blocked\'); END');

        try {
            $this->postEntry(100);
            $this->fail('Posting harus gagal bila proyeksi gagal ditulis.');
        } catch (QueryException) {
        }

        $this->assertEqualsWithDelta(0, $this->mirror($this->cash), 0.0001);
        $this->assertEqualsWithDelta(0, $this->mirror($this->revenue), 0.0001);
    }

    public function test_changing_the_normal_balance_of_an_account_recomputes_its_mirror(): void {
        $this->postEntry(100);

        $this->cash->update(['balance_type' => 'credit']);
        $this->assertEqualsWithDelta(-100, $this->mirror($this->cash), 0.0001);

        $this->cash->update(['account_name' => 'Kas Besar']);
        $this->assertEqualsWithDelta(-100, $this->mirror($this->cash), 0.0001, 'Ubah lain tidak menyentuh cermin.');

        $this->cash->update(['balance_type' => null]);
        $this->assertEqualsWithDelta(100, $this->mirror($this->cash), 0.0001);
        $this->assertMirrorMatchesLedger();
    }

    public function test_totals_per_account_are_the_same_before_and_after_migration_except_the_reported_legacy_drift(): void {
        // "Sebelum" = konvensi lama (debit − kredit untuk semua akun, nilai yang ditulis StockEntryService); "sesudah" =
        // cermin yang dibangun ulang dari ledger. Drift lama dibuat dengan menyimpang pada dua akun.
        $this->postEntry(100);
        $this->postEntry(40, debit: $this->expense);
        $legacy = [
            $this->cash->id    => 100.0,
            $this->revenue->id => -140.0,
            $this->expense->id => 40.0,
        ];
        foreach ($legacy as $accountId => $value) {
            DB::table('accounts')->where('id', $accountId)->update(['balance_amount' => $value]);
        }
        DB::table('accounts')->where('id', $this->expense->id)->update(['balance_amount' => 15]); // drift lama
        $before = DB::table('accounts')->pluck('balance_amount', 'id')->map(fn ($value) => (float) $value)->all();

        $dry = app(AccountBalanceProjector::class)->rebuild(dryRun: true);
        $this->assertSame(2, $dry->mirrorDifferences, 'Selisih dilaporkan: drift pada Beban dan perubahan tanda pada akun kredit.');
        $this->assertSame(0, $dry->mirrorWritten);
        $this->assertSame($before, DB::table('accounts')->pluck('balance_amount', 'id')->map(fn ($value) => (float) $value)->all(), 'Dry-run tidak menulis.');

        $report = app(AccountBalanceProjector::class)->rebuild();
        $this->assertSame([2, 2], [$report->mirrorDifferences, $report->mirrorWritten]);

        $after = DB::table('accounts')->pluck('balance_amount', 'id')->map(fn ($value) => (float) $value)->all();
        $this->assertEqualsWithDelta($before[$this->cash->id], $after[$this->cash->id], 0.0001, 'Akun debit-normal tanpa drift tidak berubah.');
        $this->assertEqualsWithDelta(40, $after[$this->expense->id], 0.0001, 'Drift lama dikoreksi sesuai ledger.');
        $this->assertEqualsWithDelta(-$before[$this->revenue->id], $after[$this->revenue->id], 0.0001, 'Akun kredit-normal hanya berbalik tanda.');
        $this->assertMirrorMatchesLedger();

        $again = app(AccountBalanceProjector::class)->rebuild();
        $this->assertSame([0, 0], [$again->mirrorDifferences, $again->mirrorWritten], 'Idempoten.');
    }

    public function test_rebuild_with_a_date_range_still_repairs_the_mirror_over_the_whole_ledger(): void {
        $this->postEntry(100, '2026-02-01 10:00:00');
        $this->postEntry(5, '2026-11-04 10:00:00');
        DB::table('accounts')->where('id', $this->cash->id)->update(['balance_amount' => 1]);

        $this->artisan('finance:rebuild-balances', ['--from' => '2026-11-01', '--to' => '2026-11-30'])->assertSuccessful();

        $this->assertEqualsWithDelta(105, $this->mirror($this->cash), 0.0001);
    }

    public function test_rebuild_repairs_soft_deleted_accounts_and_accounts_without_ledger(): void {
        $this->postEntry(70);
        DB::table('accounts')->where('id', $this->cash->id)->update(['deleted_at' => now(), 'balance_amount' => 5]);
        DB::table('accounts')->where('id', $this->expense->id)->update(['balance_amount' => 9]);

        app(AccountBalanceProjector::class)->rebuild(chunk: 1);

        $this->assertEqualsWithDelta(70, $this->mirror($this->cash), 0.0001);
        $this->assertEqualsWithDelta(0, $this->mirror($this->expense), 0.0001);
    }

    public function test_reconcile_reports_a_stale_mirror_separately_without_failing_the_projection_status(): void {
        $this->postEntry(100);
        $status = app(BalanceProjectionStatus::class);

        $this->artisan('finance:reconcile-balances')->assertSuccessful();

        DB::table('accounts')->where('id', $this->cash->id)->update(['balance_amount' => 3]);

        $this->artisan('finance:reconcile-balances')->expectsOutputToContain($this->cash->id)->assertFailed();
        $this->assertSame(BalanceProjectionStatus::STATE_OK, $status->state('Asia/Jakarta'), 'Laporan tidak membaca cermin, jadi status proyeksi tetap hijau.');

        $this->artisan('finance:rebuild-balances')->assertSuccessful();
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
    }

    public function test_the_snapshot_command_compares_the_ledger_with_the_signed_mirror(): void {
        $this->postEntry(100);
        $this->postEntry(40, debit: $this->expense);

        $handle = fopen('php://temp', 'w+');
        (new BalanceSnapshotService)->write($handle);
        rewind($handle);
        $header = fgetcsv($handle, escape: '');
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            $row = array_combine($header, $line);
            $this->assertSame('0.0000', $row['difference'], "Akun {$row['account_number']} tidak boleh berselisih dengan cermin.");
        }
        fclose($handle);
    }
}
