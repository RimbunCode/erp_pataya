<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 3.1 dan 3.3: `BalanceReader` (Requirement 2.1-2.2, 2.6). Hasil jalur proyeksi dan jalur view
 * dibandingkan dengan hitungan mandiri dari tabel dasar (hari kalender zona perusahaan).
 */
class BalanceReaderTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private const RANGES = [
        [null, null],
        ['2026-01-01', '2026-12-31'],
        ['2026-01-01', '2026-01-31'],
        ['2026-02-10', '2026-11-30'],
        ['2026-12-01', '2026-12-01'],
        ['2025-12-31', '2026-01-01'],
        [null, '2025-12-31'],
        [null, '2026-11-15'],
        ['2027-01-01', '2027-12-31'],
        ['2024-01-01', '2024-12-31'],
        ['2026-03-01', null],
        ['2030-01-01', null],
    ];

    /** @var list<Account> */
    private array $accounts;

    private Branch $otherBranch;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, StockEntry::class, StockLedgerEntry::class]);
        $this->otherBranch = Branch::create(['name' => 'Cabang Dua', 'code' => 'C2']);
        $this->accounts    = [
            $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash'),
            $this->makeAccount('4100', 'Penjualan', 'income', 'credit'),
            $this->makeAccount('2100', 'Utang Pajak', 'liability', 'credit'),
        ];
        app(FiscalPeriodService::class)->generateYear(2025);
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->seedJournals();
    }

    private function seedJournals(): void {
        // Pengacak sendiri agar datanya tidak bergantung pada keadaan `mt_rand` global.
        $random = new Randomizer(new Mt19937(5));
        $dates  = [
            '2024-05-05 03:00:00', // tanpa periode
            '2025-03-10 02:00:00',
            '2025-12-31 16:59:59', // 23.59 WIB: masih 2025-12
            '2025-12-31 17:00:00', // 00.00 WIB: sudah 2026-01
            '2026-02-09 17:00:00', // 00.00 WIB 10 Februari
            '2026-02-15 09:00:00',
            '2026-11-30 17:30:00', // 00.30 WIB 1 Desember
            '2026-12-15 08:00:00',
            '2027-01-10 08:00:00', // diposting sebelum tahun 2027 dibuat: tanpa periode
        ];
        foreach ($dates as $date) {
            foreach ([null, $this->branch->id, $this->otherBranch->id] as $branchId) {
                $this->postEntry($random->getInt(1, 900_000) / 100, $date, $branchId, $random->getInt(0, 2), $random->getInt(0, 1));
            }
        }
        app(FiscalPeriodService::class)->generateYear(2027);
        $this->postEntry(123.45, '2027-01-20 08:00:00', $this->branch->id);
    }

    private function postEntry(float $amount, string $date, ?string $branchId, int $debit = 0, int $offset = 0, ?StockEntry $source = null): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->accounts[$debit]->id, debit: number_format($amount, 2, '.', '')),
                new JournalLineDraft($this->accounts[($debit + 1 + $offset) % 3]->id, credit: number_format($amount, 2, '.', '')),
            ],
            source: $source,
            branchId: $branchId,
        ));
    }

    /**
     * Hitungan mandiri dari tabel dasar.
     *
     * @return array<string, array<string, string>>
     */
    private function expected(?string $from, ?string $to, ?string $branchId, bool $includeLegacy = true, string $timezone = 'Asia/Jakarta'): array {
        $rows = DB::table('general_ledgers as gl')
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->when($branchId !== null, fn ($query) => $query->where('gl.branch_id', $branchId))
            ->when(! $includeLegacy, fn ($query) => $query->where('j.legacy_unbalanced', false))
            ->get(['gl.account_id', 'gl.debit', 'gl.credit', 'gl.transaction_date']);

        $sums = [];
        foreach ($rows as $row) {
            $day = CarbonImmutable::parse($row->transaction_date, 'UTC')->setTimezone($timezone)->toDateString();
            if ($to !== null && $day > $to) {
                continue;
            }
            $side = $from !== null && $day < $from ? 'opening' : 'movement';
            $sums[$row->account_id][$side] ??= new AccountBalanceBucket($row->account_id, null, null);
            $sums[$row->account_id][$side]->add($row->debit, $row->credit);
        }

        $result = [];
        foreach ($sums as $accountId => $sides) {
            $zero     = new AccountBalanceBucket($accountId, null, null);
            $opening  = $sides['opening'] ?? $zero;
            $movement = $sides['movement'] ?? $zero;
            if ($opening->debit->isZero() && $opening->credit->isZero() && $movement->debit->isZero() && $movement->credit->isZero()) {
                continue;
            }
            $balance            = $opening->debit->minus($opening->credit);
            $result[$accountId] = [
                'account_id'      => $accountId,
                'opening_debit'   => (string) $opening->debit,
                'opening_credit'  => (string) $opening->credit,
                'opening_balance' => (string) $balance,
                'debit'           => (string) $movement->debit,
                'credit'          => (string) $movement->credit,
                'closing_balance' => (string) $balance->plus($movement->debit)->minus($movement->credit),
            ];
        }
        ksort($result);

        return $result;
    }

    private function assertReaderMatches(bool $includeLegacy = true, string $timezone = 'Asia/Jakarta'): void {
        $reader = app(BalanceReader::class);
        foreach (self::RANGES as [$from, $to]) {
            foreach ([null, $this->branch->id, $this->otherBranch->id] as $branchId) {
                $this->assertSame(
                    $this->expected($from, $to, $branchId, $includeLegacy, $timezone),
                    $reader->trialBalance(new DateRange($from, $to), $branchId, $includeLegacy),
                    'Rentang ' . ($from ?? '-') . ' s.d. ' . ($to ?? '-') . ', cabang ' . ($branchId ?? 'semua'),
                );
            }
        }
    }

    private function reconcile(): void {
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
    }

    public function test_without_a_green_reconcile_the_view_answers(): void {
        $this->assertFalse(app(BalanceReader::class)->usesProjection());
        $this->assertSame(BalanceProjectionStatus::STATE_UNKNOWN, app(BalanceReader::class)->projectionState());
        $this->assertReaderMatches();
    }

    public function test_the_projection_path_returns_identical_results_including_partial_periods(): void {
        $this->reconcile();

        $this->assertTrue(app(BalanceReader::class)->usesProjection());
        $this->assertReaderMatches();
    }

    public function test_the_projection_is_really_read_for_whole_periods(): void {
        $this->reconcile();
        $periodId = FiscalPeriod::query()->where('name', '2026-02')->value('id');
        DB::table('account_balances')->where('fiscal_period_id', $periodId)->increment('debit_total', 1000);

        $this->assertNotSame(
            $this->expected('2026-01-01', '2026-12-31', null),
            app(BalanceReader::class)->trialBalance(new DateRange('2026-01-01', '2026-12-31'), null),
        );
        // Periode yang terpotong rentang dibaca dari view, jadi tidak terpengaruh.
        $this->assertSame(
            $this->expected('2026-02-10', '2026-02-20', null)[$this->accounts[0]->id]['debit'] ?? null,
            app(BalanceReader::class)->trialBalance(new DateRange('2026-02-10', '2026-02-20'), null)[$this->accounts[0]->id]['debit'] ?? null,
        );
    }

    public function test_a_failed_reconcile_falls_back_to_the_view(): void {
        $this->reconcile();
        DB::table('account_balances')->increment('debit_total', 5);
        $this->artisan('finance:reconcile-balances')->assertFailed();

        $this->assertSame(BalanceProjectionStatus::STATE_FAILED, app(BalanceReader::class)->projectionState());
        $this->assertReaderMatches();
    }

    public function test_results_stay_identical_after_further_posting_reversal_and_void(): void {
        $entry = $this->makeStockEntry();
        $this->postEntry(500, '2026-02-15 09:00:00', $this->branch->id, source: $entry);
        $this->reconcile();

        $journal = $this->postEntry(75.25, '2026-12-15 08:00:00', $this->otherBranch->id);
        $this->postEntry(10, '2031-01-01 00:00:00', null);
        app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse('2026-02-11'));
        $entry->fresh()->update(['status' => [FormStatus::CANCELED]]);

        $this->assertTrue(app(BalanceReader::class)->usesProjection());
        $this->assertReaderMatches();
    }

    public function test_a_timezone_change_disables_the_projection_and_misaligned_periods_are_read_from_the_view(): void {
        $this->reconcile();
        // Zona waktu tidak lagi dapat diubah lewat SettingsService::update setelah ada jurnal (keputusan 17 Desember 2026), jadi
        // perubahan data lama (mis. migrasi atau koreksi langsung di DB) ditiru dengan menulis kolomnya langsung.
        CoreSetting::query()->update(['timezone' => 'UTC']);
        app(SettingsService::class)->forget(CoreSetting::class);

        $this->assertSame(BalanceProjectionStatus::STATE_STALE_TIMEZONE, app(BalanceReader::class)->projectionState());
        $this->assertReaderMatches(timezone: 'UTC');

        $this->reconcile();
        $this->assertNotEmpty(app(BalanceProjectionStatus::class)->current()['misaligned_periods']);
        $this->assertTrue(app(BalanceReader::class)->usesProjection());
        $this->assertReaderMatches(timezone: 'UTC');
    }

    public function test_excluding_legacy_unbalanced_journals(): void {
        $journal = $this->postEntry(999, '2026-02-15 09:00:00', $this->branch->id);
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);
        $this->reconcile();

        $this->assertReaderMatches();
        $this->assertReaderMatches(includeLegacy: false);
    }

    public function test_closing_balance_covers_the_whole_company_day(): void {
        $account = $this->accounts[0]->id;
        $this->reconcile();

        // 17.30 UTC tanggal 31 Desember sudah 1 Januari di zona perusahaan.
        $this->assertSame(
            $this->expected(null, '2026-01-01', null)[$account]['closing_balance'],
            app(BalanceReader::class)->closingBalance($account, CarbonImmutable::parse('2025-12-31 17:30:00', 'UTC'), null),
        );
        $this->assertSame('0.0000', app(BalanceReader::class)->closingBalance($account, CarbonImmutable::parse('2020-01-01'), null));
    }
}
