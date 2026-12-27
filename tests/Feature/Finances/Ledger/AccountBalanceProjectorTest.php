<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Models\Finances\Account;
use App\Models\Finances\AccountBalance;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalBackfillService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\AssertsAccountBalances;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 2.5: proyeksi saldo (P-3, P-7, P-8; Requirement 3.1-3.8). `lockForUpdate` tidak berefek di
 * SQLite, jadi konkurensi tidak diuji di sini.
 */
class AccountBalanceProjectorTest extends TestCase {
    use AssertsAccountBalances, BuildsFinanceFixtures, RefreshDatabase;

    private Account $cash;
    private Account $revenue;
    private Account $tax;
    private Account $expense;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, StockEntry::class, StockLedgerEntry::class]);
        $this->cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->tax     = $this->makeAccount('2100', 'Utang Pajak', 'liability', 'credit');
        $this->expense = $this->makeAccount('5100', 'Beban', 'expense', 'debit');
        app(FiscalPeriodService::class)->generateYear(2026);
    }

    private function postEntry(float|string $amount, string $date = '2026-11-04 10:30:00', ?string $branchId = null, ?StockEntry $source = null, ?Account $debit = null, ?Account $credit = null, ?string $key = null): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft(($debit ?? $this->cash)->id, debit: $amount),
                new JournalLineDraft(($credit ?? $this->revenue)->id, credit: $amount),
            ],
            source: $source,
            postingKey: $key,
            branchId: $branchId,
        ));
    }

    private function cancel(StockEntry $entry): void {
        $entry->fresh()->update(['status' => [FormStatus::CANCELED]]);
    }

    private function balance(Account $account, ?string $periodName = '2026-11', ?string $branchId = null): ?object {
        $periodId = $periodName === null ? null : FiscalPeriod::query()->where('name', $periodName)->value('id');

        return DB::table('account_balances')
            ->where('account_id', $account->id)
            ->where('fiscal_period_id', $periodId)
            ->where('branch_id', $branchId)
            ->first();
    }

    /** @return list<array<string, mixed>> */
    private function dumpBalances(): array {
        return DB::table('account_balances')->orderBy('balance_key')->get()->map(fn (object $row) => (array) $row)->all();
    }

    public function test_posting_adds_to_the_projection_of_its_account_period_and_branch(): void {
        $this->postEntry('100.10', branchId: $this->branch->id);
        $second = $this->postEntry('0.20', branchId: $this->branch->id);

        $cash = $this->balance($this->cash, '2026-11', $this->branch->id);
        $this->assertEqualsWithDelta(100.30, (float) $cash->debit_total, 0.00001);
        $this->assertEqualsWithDelta(0, (float) $cash->credit_total, 0.00001);
        $this->assertSame($second->posted_at->format('Y-m-d H:i:s'), substr((string) $cash->last_journal_at, 0, 19));
        $this->assertSame('100.3000', AccountBalance::query()->where('account_id', $this->revenue->id)->firstOrFail()->credit_total);
        $this->assertSame(2, DB::table('account_balances')->count());
        $this->assertProjectionMatchesLedger();
    }

    public function test_several_lines_of_one_account_are_summed_into_one_group(): void {
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-11-04'),
            lines: [
                new JournalLineDraft($this->cash->id, debit: 111),
                new JournalLineDraft($this->revenue->id, credit: 60),
                new JournalLineDraft($this->revenue->id, credit: 40),
                new JournalLineDraft($this->tax->id, credit: 11),
            ],
        ));

        $this->assertEqualsWithDelta(100, (float) $this->balance($this->revenue)->credit_total, 0.00001);
        $this->assertProjectionMatchesLedger();
    }

    public function test_lines_without_period_or_branch_are_grouped_once(): void {
        $this->postEntry(10, date: '2031-03-01 00:00:00');
        $this->postEntry(15, date: '2032-04-01 00:00:00');

        $this->assertEqualsWithDelta(25, (float) $this->balance($this->cash, null)->debit_total, 0.00001);
        $this->assertSame(1, DB::table('account_balances')->where('account_id', $this->cash->id)->count());
        $this->assertProjectionMatchesLedger();
    }

    public function test_a_duplicate_null_group_is_rejected_by_the_database(): void {
        $this->postEntry(10, date: '2031-03-01 00:00:00');
        $row = (array) DB::table('account_balances')->where('account_id', $this->cash->id)->first();

        $this->expectException(QueryException::class);
        DB::table('account_balances')->insert([...$row, 'id' => strtolower((string) Str::ulid())]);
    }

    public function test_a_failed_posting_leaves_no_projection(): void {
        $this->postEntry(100, key: 'same-key');
        $before = $this->dumpBalances();

        try {
            $this->postEntry(50, key: 'same-key');
            $this->fail('Kunci posting ganda harus ditolak.');
        } catch (DuplicatePostingException) {
        }

        try {
            DB::transaction(function (): void {
                $this->postEntry(70);

                throw new RuntimeException('batal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame($before, $this->dumpBalances());
        $this->assertProjectionMatchesLedger();
    }

    public function test_posting_fails_entirely_when_the_projection_cannot_be_written(): void {
        DB::statement('CREATE TRIGGER block_balances BEFORE INSERT ON account_balances BEGIN SELECT RAISE(ABORT, \'blocked\'); END');

        try {
            $this->postEntry(100);
            $this->fail('Posting harus gagal bila proyeksi gagal ditulis.');
        } catch (QueryException) {
        }

        $this->assertSame(0, Journal::query()->count());
        $this->assertSame(0, DB::table('general_ledgers')->count());
    }

    public function test_posting_costs_exactly_one_projection_upsert_and_one_mirror_update_per_account(): void {
        $this->postEntry(1);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->postEntry(2);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        // Satu upsert proyeksi, lalu satu UPDATE cermin `accounts.balance_amount` per akun jurnal (Task 10.1; jurnal ini
        // dua akun); tanpa pembacaan tambahan.
        $projection = array_filter($log, fn (array $query) => str_contains($query['query'], 'account_balances'));
        $mirror     = array_filter($log, fn (array $query) => str_starts_with(strtolower($query['query']), 'update "accounts"'));
        $this->assertCount(1, $projection, 'Overhead posting: satu upsert, tanpa pembacaan tambahan.');
        $this->assertCount(2, $mirror, 'Overhead posting: satu UPDATE cermin balance_amount per akun jurnal.');
    }

    public function test_the_mysql_upsert_adds_to_the_existing_totals(): void {
        // Tanpa koneksi: hanya menyusun SQL dengan grammar MySQL (closure PDO melempar bila ada yang mencoba terhubung).
        $connection = new MySqlConnection(fn () => throw new LogicException('Tidak boleh terhubung ke MySQL.'), 'fake', '', ['driver' => 'mysql']);
        $expression = new ReflectionMethod(AccountBalanceProjector::class, 'incrementExpressions');
        $update     = $expression->invoke(app(AccountBalanceProjector::class), $connection);

        $sql = $connection->getQueryGrammar()->compileUpsert($connection->table('account_balances'), [['balance_key' => 'a', 'debit_total' => '1', 'credit_total' => '0']], ['balance_key'], $update);

        $this->assertStringContainsString('on duplicate key update', $sql);
        $this->assertStringContainsString('`debit_total` = ROUND(`account_balances`.`debit_total` + values(`debit_total`), 4)', $sql);
        $this->assertStringContainsString('`credit_total` = ROUND(`account_balances`.`credit_total` + values(`credit_total`), 4)', $sql);
    }

    public function test_a_reversal_adds_to_the_projection_like_any_journal(): void {
        $journal = $this->postEntry(100);
        app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse('2026-12-02'));

        $this->assertEqualsWithDelta(100, (float) $this->balance($this->cash, '2026-11')->debit_total, 0.00001);
        $this->assertEqualsWithDelta(100, (float) $this->balance($this->cash, '2026-12')->credit_total, 0.00001);
        $this->assertProjectionMatchesLedger();
    }

    public function test_canceling_a_document_withdraws_its_journals_from_the_projection(): void {
        $entry = $this->makeStockEntry();
        $other = $this->makeStockEntry();
        $first = $this->postEntry(100, source: $entry, branchId: $this->branch->id);
        $this->postEntry(7, date: '2031-01-01', source: $entry, debit: $this->expense, credit: $this->tax);
        app(JournalReversalService::class)->reverse($first, CarbonImmutable::parse('2026-12-02'));
        $this->postEntry(40, source: $entry, branchId: $this->branch->id);
        $this->postEntry(55, source: $other, branchId: $this->branch->id);

        $this->cancel($entry);

        $this->assertEqualsWithDelta(55, (float) $this->balance($this->cash, '2026-11', $this->branch->id)->debit_total, 0.00001);
        $this->assertEqualsWithDelta(0, (float) $this->balance($this->cash, '2026-12', $this->branch->id)->credit_total, 0.00001);
        $this->assertSame(4, DB::table('journals')->where('status', 'voided')->count(), 'Semua jurnal milik dokumen, termasuk pembaliknya.');
        $this->assertProjectionMatchesLedger();

        // Idempoten: menyimpan ulang dokumen batal tidak mengurangi dua kali.
        $this->cancel($entry);
        $this->assertProjectionMatchesLedger();
    }

    /**
     * SQLite mengabaikan `FOR UPDATE`, jadi yang dapat dibuktikan di sini hanya URUTAN dan isi pernyataan pengunci:
     * semua jurnal (termasuk jurnal pemilik baris yang bukan jurnal yang di-void) lebih dulu, lalu semua akun sekali.
     */
    public function test_a_cancel_locks_every_involved_journal_before_the_accounts(): void {
        $voided = $this->postEntry(100);
        $owner  = $this->postEntry(7, debit: $this->expense, credit: $this->tax);

        $locks = $this->recordLocks(fn () => $this->voidWithExtraLines(fn () => [$voided->id], $voided, $owner));

        $this->assertSame(['journals', 'accounts'], array_column($locks, 'table'));
        $this->assertEqualsCanonicalizing([$voided->id, $owner->id], $locks[0]['ids']);
        $this->assertEqualsCanonicalizing([$this->cash->id, $this->revenue->id, $this->expense->id, $this->tax->id], $locks[1]['ids']);
        $this->assertProjectionMatchesLedger();
    }

    public function test_a_cancel_repeats_locking_when_the_set_grows_before_the_current_read(): void {
        $first = $this->postEntry(100);
        $late  = $this->postEntry(7, debit: $this->expense, credit: $this->tax);
        $calls = 0;

        // Panggilan pertama (pembacaan awal) belum melihat jurnal kedua; pembacaan berikutnya melihatnya.
        $locks = $this->recordLocks(fn () => $this->voidJournals(function () use (&$calls, $first, $late): array {
            return $calls++ === 0 ? [$first->id] : [$first->id, $late->id];
        }, [$first->id, $late->id]));

        $this->assertSame(['journals', 'accounts', 'journals', 'accounts'], array_column($locks, 'table'));
        $this->assertSame([$late->id], $locks[2]['ids']);
        $this->assertEqualsCanonicalizing([$this->expense->id, $this->tax->id], $locks[3]['ids']);
        $this->assertSame(2, Journal::query()->where('status', 'voided')->count());
        $this->assertProjectionMatchesLedger();
    }

    /** Himpunan yang tetap tepat pada pembacaan ulang terakhir yang diizinkan tidak boleh menggagalkan pembatalan. */
    public function test_a_cancel_whose_set_settles_on_the_last_pass_succeeds(): void {
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[] = $this->postEntry($i)->id;
        }
        $calls = 0;

        $this->voidJournals(function () use (&$calls, $ids): array {
            return array_slice($ids, 0, min(++$calls, count($ids)));
        }, $ids);

        $this->assertSame(6, Journal::query()->where('status', 'voided')->count());
        $this->assertProjectionMatchesLedger();
    }

    public function test_a_cancel_whose_set_never_settles_changes_nothing(): void {
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $this->postEntry($i)->id;
        }
        $before = $this->dumpBalances();
        $calls  = 0;

        try {
            $this->voidJournals(function () use (&$calls, $ids): array {
                return array_slice($ids, 0, ++$calls);
            }, $ids);
            $this->fail('Pembatalan harus gagal bila himpunan yang dikunci terus berubah.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Journal::query()->where('status', 'voided')->count());
        $this->assertSame($before, $this->dumpBalances());
        $this->assertProjectionMatchesLedger();
    }

    /**
     * @param  Closure(): list<string>  $journalIds  dipanggil tiap kali projector membaca himpunan jurnal
     * @param  list<string>  $mutated  jurnal yang benar-benar dibatalkan
     */
    private function voidJournals(Closure $journalIds, array $mutated): void {
        app(AccountBalanceProjector::class)->void(
            fn () => Journal::query()->whereIn('id', $journalIds()),
            null,
            function () use ($mutated): void {
                DB::table('general_ledgers')->whereIn('journal_id', $mutated)->update(['deleted_at' => now()]);
                DB::table('journals')->whereIn('id', $mutated)->update(['status' => 'voided']);
            },
        );
    }

    /** Membatalkan `$voided`, sekaligus men-soft-delete baris jurnal `$owner` yang jurnalnya tidak di-void. */
    private function voidWithExtraLines(Closure $journalIds, Journal $voided, Journal $owner): void {
        app(AccountBalanceProjector::class)->void(
            fn () => Journal::query()->whereIn('id', $journalIds()),
            fn () => GeneralLedger::query()->where('journal_id', $owner->id),
            function () use ($voided, $owner): void {
                DB::table('general_ledgers')->whereIn('journal_id', [$voided->id, $owner->id])->update(['deleted_at' => now()]);
                DB::table('journals')->where('id', $voided->id)->update(['status' => 'voided']);
            },
        );
    }

    /**
     * Pernyataan pengunci projector (`select "id" ... where "id" in (...) order by "id"`) menurut urutan jalannya.
     *
     * @return list<array{table: string, ids: list<string>}>
     */
    private function recordLocks(Closure $run): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $locks = [];
        foreach ($log as $query) {
            if (preg_match('/^select "id" from "(journals|accounts)" where "id" in \([?, ]+\) order by "id" asc$/', $query['query'], $matches) === 1) {
                $locks[] = ['table' => $matches[1], 'ids' => array_values($query['bindings'])];
            }
        }

        return $locks;
    }

    public function test_canceling_a_document_without_ledger_does_not_touch_the_projection(): void {
        $this->postEntry(10);
        $before = $this->dumpBalances();

        $this->cancel($this->makeStockEntry());

        $this->assertSame($before, $this->dumpBalances());
    }

    public function test_a_failed_cancel_keeps_ledger_and_projection_together(): void {
        $entry = $this->makeStockEntry();
        $this->postEntry(100, source: $entry);
        $before = $this->dumpBalances();
        DB::statement('CREATE TRIGGER block_balances BEFORE UPDATE ON account_balances BEGIN SELECT RAISE(ABORT, \'blocked\'); END');

        try {
            $this->cancel($entry);
            $this->fail('Pembatalan harus gagal bila proyeksi gagal diperbarui.');
        } catch (QueryException) {
        }

        $this->assertSame($before, $this->dumpBalances());
        $this->assertSame(0, DB::table('general_ledgers')->whereNotNull('deleted_at')->count());
        $this->assertSame(0, DB::table('journals')->where('status', 'voided')->count());
    }

    /**
     * P-3: urutan acak (seed tetap) posting, reversal, dan void legacy. Pengacaknya sendiri, bukan `mt_rand` global,
     * supaya urutan skenario tidak bergantung pada pemakai lain keadaan global itu (mis. factory) atau test sebelumnya.
     */
    public function test_projection_equals_the_ledger_for_random_activity(): void {
        $random    = new Randomizer(new Mt19937(20261204));
        $pick      = fn (array $items) => $items[$random->pickArrayKeys($items, 1)[0]];
        $accounts  = [$this->cash, $this->revenue, $this->tax, $this->expense];
        $branches  = [null, $this->branch->id];
        $dates     = ['2026-01-15 08:00:00', '2026-11-30 17:30:00', '2026-12-31 23:00:00', '2025-06-01 00:00:00', '2027-02-02 12:00:00'];
        $entries   = [];
        $journals  = [];
        $reversals = $cancels = 0;

        for ($step = 0; $step < 120; $step++) {
            $roll = $random->getInt(0, 99);
            if ($roll < 70 || $journals === []) {
                if ($entries === [] || $random->getInt(0, 3) === 0) {
                    $entries[] = $this->makeStockEntry();
                }
                [$debit, $credit] = $random->pickArrayKeys($accounts, 2);
                $journals[]       = $this->postEntry(
                    number_format($random->getInt(1, 5_000_000) / 100, 2, '.', ''),
                    $pick($dates),
                    $pick($branches),
                    // Sebagian tanpa dokumen: jurnal milik dokumen tidak dapat dibalik manual (26 Desember 2026, no. 7).
                    $random->getInt(0, 2) === 0 ? null : $pick($entries),
                    $accounts[$debit],
                    $accounts[$credit],
                );
            } elseif ($roll < 85) {
                $candidate = Journal::query()->withoutGlobalScopes()->find($pick($journals)->id);
                if (app(JournalReversalService::class)->canReverse($candidate)) {
                    $journals[] = app(JournalReversalService::class)->reverse($candidate, CarbonImmutable::parse($pick($dates)));
                    $reversals++;
                }
            } elseif ($entries !== []) {
                $index = $random->pickArrayKeys($entries, 1)[0];
                $this->cancel($entries[$index]);
                unset($entries[$index]);
                $cancels++;
            }

            if ($step % 20 === 19) {
                $this->assertProjectionMatchesLedger("Langkah {$step}");
                $this->assertMirrorMatchesLedger("Langkah {$step}");
            }
        }

        $this->assertProjectionMatchesLedger();
        $this->assertMirrorMatchesLedger();
        // Dihitung per kejadian: jurnal yang dibalik dapat ikut menjadi `voided` bila dokumennya lalu dibatalkan.
        $this->assertGreaterThan(0, $reversals, 'Skenario harus memuat reversal.');
        $this->assertGreaterThan(0, $cancels, 'Skenario harus memuat pembatalan.');
        $this->assertGreaterThan(0, DB::table('journals')->where('status', 'voided')->count(), 'Skenario harus memuat void.');
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
    }

    public function test_rebuild_from_an_empty_projection_equals_the_ledger_and_is_idempotent(): void {
        $this->postEntry(100, branchId: $this->branch->id);
        $this->postEntry(30, date: '2031-01-01');
        $this->postEntry(20, date: '2026-02-01');
        DB::table('account_balances')->delete();

        $report = app(AccountBalanceProjector::class)->rebuild(chunk: 1);

        $this->assertSame(6, $report->written);
        $this->assertSame(6, $report->differences);
        $this->assertSame(2, $report->linesWithoutPeriod);
        $this->assertProjectionMatchesLedger();

        $first  = $this->dumpBalances();
        $second = app(AccountBalanceProjector::class)->rebuild(chunk: 3);

        $this->assertSame([0, 0, 0], [$second->written, $second->removed, $second->differences]);
        $this->assertSame($first, $this->dumpBalances(), 'P-8: rebuild kedua tidak mengubah apa pun.');
    }

    public function test_rebuild_repairs_wrong_missing_extra_and_duplicated_rows(): void {
        $this->postEntry(100, date: '2031-01-01');
        $this->postEntry(40);
        DB::table('account_balances')->where('account_id', $this->cash->id)->whereNull('fiscal_period_id')->update(['debit_total' => 999]);
        DB::table('account_balances')->where('account_id', $this->revenue->id)->whereNotNull('fiscal_period_id')->delete();
        $row = (array) DB::table('account_balances')->where('account_id', $this->revenue->id)->whereNull('fiscal_period_id')->first();
        DB::table('account_balances')->insert([...$row, 'id' => strtolower((string) Str::ulid()), 'balance_key' => 'kunci-basi']);
        DB::table('account_balances')->insert([...$row, 'id' => strtolower((string) Str::ulid()), 'account_id' => $this->expense->id, 'balance_key' => 'tanpa-ledger']);

        app(AccountBalanceProjector::class)->rebuild();

        $this->assertProjectionMatchesLedger();
        $this->assertSame(4, DB::table('account_balances')->count());
    }

    public function test_dry_run_reports_differences_without_writing(): void {
        $this->postEntry(100);
        DB::table('account_balances')->delete();

        $report = app(AccountBalanceProjector::class)->rebuild(dryRun: true);

        $this->assertSame([2, 0, 0], [$report->differences, $report->written, $report->removed]);
        $this->assertSame(0, DB::table('account_balances')->count());
        $this->artisan('finance:rebuild-balances', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('account_balances')->count());
    }

    public function test_rebuild_with_a_date_range_only_touches_overlapping_periods_and_the_null_bucket(): void {
        $this->postEntry(10, date: '2026-02-10');
        $this->postEntry(20, date: '2026-11-10');
        $this->postEntry(30, date: '2031-01-01');
        DB::table('account_balances')->delete();

        $this->artisan('finance:rebuild-balances', ['--from' => '2026-11-15', '--to' => '2026-12-15'])->assertSuccessful();

        $this->assertNull($this->balance($this->cash, '2026-02'));
        $this->assertEqualsWithDelta(20, (float) $this->balance($this->cash, '2026-11')->debit_total, 0.00001);
        $this->assertEqualsWithDelta(30, (float) $this->balance($this->cash, null)->debit_total, 0.00001);
    }

    public function test_rebuild_command_rejects_invalid_dates(): void {
        $this->artisan('finance:rebuild-balances', ['--from' => '2026-02-30'])->assertExitCode(2);
        $this->artisan('finance:rebuild-balances', ['--from' => '2026-03-01', '--to' => '2026-02-01'])->assertExitCode(2);
    }

    public function test_reconcile_records_a_green_or_red_status_and_exits_accordingly(): void {
        $this->postEntry(100);
        $status = app(BalanceProjectionStatus::class);
        $this->assertSame(BalanceProjectionStatus::STATE_UNKNOWN, $status->state('Asia/Jakarta'));

        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $this->assertSame(BalanceProjectionStatus::STATE_OK, $status->state('Asia/Jakarta'));
        $this->assertSame(BalanceProjectionStatus::STATE_STALE_TIMEZONE, $status->state('UTC'));

        DB::table('account_balances')->where('account_id', $this->cash->id)->update(['debit_total' => 100.0001]);

        $this->artisan('finance:reconcile-balances')->expectsOutputToContain($this->cash->id)->assertFailed();
        $this->assertSame(BalanceProjectionStatus::STATE_FAILED, $status->state('Asia/Jakarta'));
        $this->assertSame(1, $status->current()['mismatches']);
    }

    public function test_reconcile_is_scheduled_daily(): void {
        $this->artisan('schedule:list')->expectsOutputToContain('finance:reconcile-balances')->assertSuccessful();
    }

    public function test_backfill_invalidates_the_reconcile_status(): void {
        $this->postEntry(100);
        $this->artisan('finance:reconcile-balances')->assertSuccessful();

        app(JournalBackfillService::class)->run(dryRun: true);
        $this->assertNotNull(app(BalanceProjectionStatus::class)->current());

        app(JournalBackfillService::class)->run();
        $this->assertNull(app(BalanceProjectionStatus::class)->current());
    }
}
