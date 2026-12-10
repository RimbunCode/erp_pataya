<?php

namespace Tests\Feature\Finances\Closing;

use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Exceptions\Finances\InvalidJournalException;
use App\Models\Core\Branch;
use App\Models\Core\Log;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\YearEndClosing;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Finances\Closing\ClosingPreview;
use App\Services\Finances\Closing\Exceptions\YearClosingException;
use App\Services\Finances\Closing\YearEndClosingService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 8.1-8.4: pratinjau, penutupan, dan pembukaan kembali tahun buku. Golden G4 (penutupan dengan laba
 * dan dengan rugi) dan G5 (buka kembali lalu tutup ulang); P-7 (saldo laba rugi tahun itu nol sesudah penutupan, Neraca
 * seimbang, Laba Rugi tidak berubah, tidak bocor lintas tahun), P-8 (idempoten, buka kembali dan tutup ulang), dan P-9
 * (atomik: injeksi kegagalan).
 */
class YearEndClosingServiceTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private YearEndClosingService $service;
    private FiscalPeriodService $periods;
    private Account $cash;
    private Account $revenue;
    private Account $expense;
    private Account $retained;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, PostingProfile::class, YearEndClosing::class]);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));

        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4000', 'Pendapatan', 'income', 'credit');
        $this->expense  = $this->makeAccount('5000', 'Beban', 'expense', 'debit');
        $this->retained = $this->makeAccount('3100', 'Laba Ditahan', 'equity', 'credit');

        $this->enableEnginePosting(['retained_earnings' => $this->retained]);
        $this->periods = app(FiscalPeriodService::class);
        $this->periods->generateYear(2026);
        $this->switchPeriodEnforcement(true);
        $this->grantModelPermissions($this->user, YearEndClosing::class, ['select', 'read', 'close', 'reopen']);
        $this->service = app(YearEndClosingService::class);
    }

    private function year(string $name = '2026'): FiscalYear {
        return FiscalYear::query()->where('name', $name)->firstOrFail();
    }

    private function book(string $date, Account $debit, Account $credit, string $amount): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse($date . ' 12:00:00', 'UTC'),
            [new JournalLineDraft($debit->id, debit: $amount), new JournalLineDraft($credit->id, credit: $amount)],
        ));
    }

    /** Laba 1.100: pendapatan 1.500 (dua jurnal), beban 400. */
    private function bookProfitYear(string $year = '2026'): void {
        $this->book("{$year}-03-15", $this->cash, $this->revenue, '1000');
        $this->book("{$year}-12-10", $this->cash, $this->revenue, '500');
        $this->book("{$year}-06-01", $this->expense, $this->cash, '400');
    }

    /** Menutup lunak semua periode tahun itu (D-23 dimatikan sementara), lalu putaran pemeriksaan segar pada periode terakhir. */
    private function softCloseAll(string $name = '2026'): void {
        $this->setCloseSequential(false);
        foreach ($this->year($name)->periods as $period) {
            if ($period->fresh()->isOpen()) {
                $this->softClosePeriodForTest($period);
            }
        }
        $this->setCloseSequential(true);
        $this->givePassingCheckRun($this->lastPeriod($name));
    }

    private function lastPeriod(string $name = '2026'): FiscalPeriod {
        return $this->year($name)->periods()->reorder('end_date', 'desc')->firstOrFail();
    }

    /** @return array<string, string> nomor akun => saldo (debit - kredit) akun laba rugi pada rentang tanggal */
    private function profitAndLoss(string $from, string $to, bool $includeClosing): array {
        $rows = DB::table('report_ledger_line_view')
            ->where('report_type', 'profit_and_loss')
            ->where('transaction_date', '>=', "{$from} 00:00:00")->where('transaction_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString() . ' 00:00:00')
            ->when(! $includeClosing, fn ($query) => $query->where('is_closing', 0))
            ->selectRaw('account_number, SUM(debit) as debit, SUM(credit) as credit')->groupBy('account_number')->orderBy('account_number')->get();
        $result = [];
        foreach ($rows as $row) {
            $result[$row->account_number] = number_format((float) $row->debit - (float) $row->credit, 2, '.', '');
        }

        return $result;
    }

    /** @return list<array{0: string, 1: string, 2: string}> nomor akun, debit, kredit */
    private function lines(Journal $journal): array {
        return DB::table('general_ledgers as gl')->join('accounts as a', 'a.id', '=', 'gl.account_id')->where('gl.journal_id', $journal->id)->orderBy('a.account_number')
            ->get(['a.account_number', 'gl.debit', 'gl.credit'])
            ->map(fn (object $row): array => [(string) $row->account_number, number_format((float) $row->debit, 2, '.', ''), number_format((float) $row->credit, 2, '.', '')])->all();
    }

    private function blockerCodes(ClosingPreview $preview): array {
        return array_column($preview->blockers, 'code');
    }

    // ------------------------------------------------------------------ 8.1 pratinjau

    public function test_preview_lists_the_profit_and_loss_balances_of_that_year_only(): void {
        $this->periods->generateYear(2025);
        $this->book('2025-05-05', $this->cash, $this->revenue, '9000');
        $this->bookProfitYear();

        $preview = $this->service->preview($this->year());

        $this->assertSame([['4000', '1500.00'], ['5000', '400.00']], array_map(fn (array $row): array => [$row['account_number'], $row['credit'] !== '0.00' ? $row['credit'] : $row['debit']], $preview->rows));
        $this->assertSame(['-1500.00', '400.00'], array_column($preview->rows, 'balance'));
        $this->assertSame('1100.00', $preview->netProfit, 'Laba 2025 tidak ikut: tidak bocor lintas tahun.');
        $this->assertSame('2026-12-31', $preview->closingDate);
    }

    public function test_preview_reports_every_unmet_prerequisite_without_throwing(): void {
        $this->bookProfitYear();
        $this->switchPeriodEnforcement(false);
        DB::table('posting_profile_accounts')->where('role', 'retained_earnings')->delete();

        $codes = $this->blockerCodes($this->service->preview($this->year()));

        $this->assertContains('enforcement_off', $codes);
        $this->assertContains('period_open', $codes);
        $this->assertContains('role_unmapped', $codes);
        $this->assertFalse($this->service->preview($this->year())->canClose());
    }

    public function test_a_retained_earnings_account_outside_equity_is_a_blocker(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->retained->forceFill(['root_type' => 'asset', 'report_type' => 'balance_sheet'])->save();

        $this->assertContains('retained_earnings_not_equity', $this->blockerCodes($this->service->preview($this->year())));
    }

    public function test_an_unpostable_profit_and_loss_account_with_a_balance_blocks_closing(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->expense->forceFill(['is_disabled' => true])->save();

        $preview = $this->service->preview($this->year());

        $this->assertContains('accounts_unavailable', $this->blockerCodes($preview));
        $this->assertStringContainsString('5000', $preview->blockers[array_search('accounts_unavailable', $this->blockerCodes($preview), true)]['replace']['accounts']);
    }

    public function test_the_previous_year_must_be_closed_while_sequential_closing_is_on(): void {
        $this->periods->generateYear(2025);
        $this->bookProfitYear();
        $this->softCloseAll();

        $this->assertContains('previous_year_open', $this->blockerCodes($this->service->preview($this->year())));

        $this->setCloseSequential(false);
        $this->assertNotContains('previous_year_open', $this->blockerCodes($this->service->preview($this->year())));
    }

    public function test_the_last_period_needs_a_fresh_passing_run_and_must_not_be_hard_closed(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->assertSame([], $this->blockerCodes($this->service->preview($this->year())));

        // Jurnal baru pada periode terakhir sesudah putaran: putaran kedaluwarsa.
        $this->grantFiscalPeriodPermissions($this->user, ['post_in_soft_closed']);
        $this->travelTo(now()->addSeconds(5));
        $this->book('2026-12-20', $this->cash, $this->revenue, '10');
        $this->assertContains('last_period_gate', $this->blockerCodes($this->service->preview($this->year())));

        // Periode terakhir yang sudah hard close tidak dapat menerima jurnal penutup.
        $this->givePassingCheckRun($this->lastPeriod());
        $this->periods->hardClose($this->lastPeriod(), $this->closerWith(['close_period', 'hard_close_period']));
        $this->assertContains('last_period_hard_closed', $this->blockerCodes($this->service->preview($this->year())));
    }

    // ------------------------------------------------------------------ 8.2 penutupan: G4 laba, P-7

    public function test_g4_closing_a_profitable_year_zeroes_profit_and_loss_and_moves_the_profit_to_retained_earnings(): void {
        $this->bookProfitYear();
        $before = $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: false);
        $this->softCloseAll();
        $preview = $this->service->preview($this->year());

        $journal = $this->service->close($this->year(), $this->user, $preview->fingerprint());

        $this->assertSame([['3100', '0.00', '1100.00'], ['4000', '1500.00', '0.00'], ['5000', '0.00', '400.00']], $this->lines($journal));
        $this->assertTrue($journal->is_closing);
        $this->assertFalse($journal->is_revaluation);
        $this->assertSame('fiscal_year:' . $this->year()->id . ':closing', $journal->posting_key);
        $this->assertSame('2026-12-31', $this->periods->businessDay(CarbonImmutable::instance($journal->transaction_date)));
        $this->assertSame((float) $journal->total_debit, (float) $journal->total_credit);
        $this->assertNull($journal->branch_id);

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_CLOSED, $journal->id, $this->user->id], [$year->status, $year->closing_journal_id, $year->closed_by_id]);
        $this->assertNotNull($year->closed_at);
        $this->assertSame(['hard_closed'], $year->periods->pluck('status')->unique()->values()->all());
        // P-7: saldo laba rugi tahun itu (menyertakan penutup) nol; tanpa penutup tidak berubah.
        $this->assertSame(['4000' => '0.00', '5000' => '0.00'], $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: true));
        $this->assertSame($before, $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: false));

        $this->assertSame(12, FiscalPeriodTransition::query()->where('to_status', 'hard_closed')->where('reason', __('finances/yearEndClosing.transition_reason', ['year' => '2026']))->count());
        $this->assertNotNull(Log::query()->where('action', YearEndClosingService::ACTION_CLOSED)->where('loggable_id', $year->id)->first());
    }

    public function test_g4_closing_a_year_with_a_loss_debits_retained_earnings(): void {
        $this->book('2026-04-01', $this->cash, $this->revenue, '300');
        $this->book('2026-05-01', $this->expense, $this->cash, '1000');
        $this->softCloseAll();

        $journal = $this->service->close($this->year(), $this->user);

        $this->assertSame([['3100', '700.00', '0.00'], ['4000', '300.00', '0.00'], ['5000', '0.00', '1000.00']], $this->lines($journal));
    }

    public function test_a_zero_net_result_needs_no_retained_earnings_line(): void {
        $this->book('2026-04-01', $this->cash, $this->revenue, '400');
        $this->book('2026-05-01', $this->expense, $this->cash, '400');
        $this->softCloseAll();

        $journal = $this->service->close($this->year(), $this->user);

        $this->assertSame([['4000', '400.00', '0.00'], ['5000', '0.00', '400.00']], $this->lines($journal));
    }

    public function test_a_year_without_profit_and_loss_balances_closes_without_a_journal(): void {
        $this->softCloseAll();

        $this->assertNull($this->service->close($this->year(), $this->user));

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_CLOSED, null], [$year->status, $year->closing_journal_id]);
        $this->assertSame(['hard_closed'], $year->periods->pluck('status')->unique()->values()->all());
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
    }

    public function test_the_closed_year_rejects_new_postings_and_period_reopening_goes_through_the_year(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);

        try {
            $this->book('2026-12-20', $this->cash, $this->revenue, '1');
            $this->fail('Posting ke periode hard close seharusnya ditolak.');
        } catch (ClosedPeriodException $e) {
            $this->assertStringContainsString('2026-12', $e->getMessage());
        }

        $opener = $this->closerWith(['reopen_period']);
        $this->expectException(ValidationException::class);
        $this->periods->reopen($this->lastPeriod(), $opener, 'koreksi');
    }

    public function test_closing_needs_the_close_permission_from_the_database(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $nobody = User::factory()->create();

        foreach ([$nobody, null] as $actor) {
            try {
                $this->service->close($this->year(), $actor);
                $this->fail('Penutupan tanpa izin seharusnya ditolak.');
            } catch (AuthorizationException) {
                // diharapkan
            }
        }
        $only = User::factory()->create();
        $this->grantModelPermissions($only, YearEndClosing::class, ['close'], onlyCreator: true);
        $this->expectException(AuthorizationException::class);
        $this->service->close($this->year(), $only);
    }

    public function test_the_fingerprint_must_still_match_the_preview(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $fingerprint = $this->service->preview($this->year())->fingerprint();
        $this->grantFiscalPeriodPermissions($this->user, ['post_in_soft_closed']);
        $this->book('2026-12-11', $this->cash, $this->revenue, '5');
        $this->givePassingCheckRun($this->lastPeriod());

        try {
            $this->service->close($this->year(), $this->user, $fingerprint);
            $this->fail('Sidik jari basi seharusnya ditolak.');
        } catch (YearClosingException $e) {
            $this->assertSame('preview_changed', $e->reason);
        }
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
    }

    public function test_closing_with_an_unmet_prerequisite_is_refused_and_writes_nothing(): void {
        $this->bookProfitYear();

        try {
            $this->service->close($this->year(), $this->user);
            $this->fail('Periode terbuka seharusnya menahan penutupan.');
        } catch (YearClosingException $e) {
            $this->assertSame('period_open', $e->reason);
        }

        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
    }

    // ------------------------------------------------------------------ P-8 idempoten

    public function test_p8_closing_twice_returns_the_same_journal(): void {
        $this->bookProfitYear();
        $this->softCloseAll();

        $first  = $this->service->close($this->year(), $this->user);
        $second = $this->service->close($this->year(), $this->user);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Journal::query()->where('is_closing', true)->count());
        $this->assertSame(12, FiscalPeriodTransition::query()->where('to_status', 'hard_closed')->count(), 'Tidak ada transisi ganda.');
    }

    // ------------------------------------------------------------------ 8.3 buka kembali: G5 dan P-8

    public function test_g5_reopen_reverses_the_closing_journal_and_closing_again_gives_the_same_lines(): void {
        $this->bookProfitYear();
        $before = $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: false);
        $this->softCloseAll();
        $first = $this->service->close($this->year(), $this->user);
        $this->travelTo(now()->addMinute());

        $this->service->reopen($this->year(), $this->user, 'koreksi biaya Desember');

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_OPEN, null, null], [$year->status, $year->closing_journal_id, $year->closed_at]);
        $last = $this->lastPeriod();
        $this->assertSame('soft_closed', $last->status);
        $this->assertSame('koreksi biaya Desember', $last->reopen_reason);
        $this->assertSame(11, $year->periods->where('status', 'hard_closed')->count(), 'Periode lain tetap hard close.');

        $reversal = Journal::query()->where('reverses_journal_id', $first->id)->sole();
        $this->assertTrue($reversal->is_closing, 'Pembalik jurnal penutup ikut bertanda is_closing.');
        $this->assertSame('reversed', $first->fresh()->status);
        $this->assertSame([['3100', '1100.00', '0.00'], ['4000', '0.00', '1500.00'], ['5000', '400.00', '0.00']], $this->lines($reversal));
        // Laba Rugi tanpa jurnal penutup tidak berubah oleh penutupan maupun pembalikannya; dengan keduanya, saldonya kembali.
        $this->assertSame($before, $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: false));
        $this->assertSame($before, $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: true));
        $this->assertNotNull(Log::query()->where('action', YearEndClosingService::ACTION_REOPENED)->where('loggable_id', $year->id)->first());

        // Tutup ulang (P-8): jurnal penutup baru dengan baris yang sama dan kunci berurutan.
        $this->givePassingCheckRun($this->lastPeriod());
        $second = $this->service->close($this->year(), $this->user);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($this->lines($first), $this->lines($second));
        $this->assertSame('fiscal_year:' . $year->id . ':closing:2', $second->posting_key);
        $this->assertSame(['4000' => '0.00', '5000' => '0.00'], $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: true));
    }

    public function test_reopening_needs_a_reason_the_permission_and_a_closed_year(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);

        foreach ([null, '', '   ', str_repeat('a', 1001)] as $reason) {
            try {
                $this->service->reopen($this->year(), $this->user, $reason);
                $this->fail('Alasan tidak sah seharusnya ditolak.');
            } catch (YearClosingException $e) {
                $this->assertSame('reason_invalid', $e->reason);
            }
        }
        $closeOnly = User::factory()->create();
        $this->grantModelPermissions($closeOnly, YearEndClosing::class, ['close']);
        try {
            $this->service->reopen($this->year(), $closeOnly, 'x');
            $this->fail('Izin reopen seharusnya diperlukan.');
        } catch (AuthorizationException) {
            // diharapkan
        }
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);

        $this->service->reopen($this->year(), $this->user, 'x');
        $this->service->reopen($this->year(), $this->user, 'lagi');
        $this->assertSame(1, Journal::query()->whereNotNull('reverses_journal_id')->count(), 'Buka kembali kedua tidak membalik lagi.');
    }

    public function test_reopening_is_refused_while_the_next_year_is_closed(): void {
        $this->periods->generateYear(2025);
        $this->periods->generateYear(2027);
        $this->bookProfitYear('2025');
        $this->book('2027-02-02', $this->cash, $this->revenue, '50');
        $this->softCloseAll('2025');
        $this->service->close($this->year('2025'), $this->user);
        $this->softCloseAll('2026');
        $this->service->close($this->year('2026'), $this->user);

        try {
            $this->service->reopen($this->year('2025'), $this->user, 'koreksi');
            $this->fail('Tahun berikutnya yang sudah ditutup seharusnya menahan pembukaan kembali.');
        } catch (YearClosingException $e) {
            $this->assertSame('next_year_closed', $e->reason);
        }
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year('2025')->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());

        $this->service->reopen($this->year('2026'), $this->user, 'urutan');
        $this->service->reopen($this->year('2025'), $this->user, 'koreksi');
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year('2025')->status);
    }

    public function test_the_generic_journal_reversal_cannot_reverse_a_closing_journal(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $journal = $this->service->close($this->year(), $this->user);

        $this->assertFalse(app(JournalReversalService::class)->canReverse($journal));
        $this->expectException(InvalidJournalException::class);
        app(JournalReversalService::class)->reverse($journal, now(), 'coba', allowSoftClosed: true);
    }

    // ------------------------------------------------------------------ dua tahun

    public function test_two_years_close_in_order_without_leaking_profit_between_them(): void {
        $this->periods->generateYear(2025);
        $this->book('2025-05-05', $this->cash, $this->revenue, '9000');
        $this->bookProfitYear();
        $this->softCloseAll('2025');
        $this->softCloseAll('2026');

        try {
            $this->service->close($this->year('2026'), $this->user);
            $this->fail('Tahun 2026 tidak boleh ditutup sebelum 2025 (D-23).');
        } catch (YearClosingException $e) {
            $this->assertSame('previous_year_open', $e->reason);
        }

        $this->givePassingCheckRun($this->lastPeriod('2025'));
        $first = $this->service->close($this->year('2025'), $this->user);
        $this->assertSame([['3100', '0.00', '9000.00'], ['4000', '9000.00', '0.00']], $this->lines($first));

        $this->givePassingCheckRun($this->lastPeriod('2026'));
        $second = $this->service->close($this->year('2026'), $this->user);
        $this->assertSame([['3100', '0.00', '1100.00'], ['4000', '1500.00', '0.00'], ['5000', '0.00', '400.00']], $this->lines($second));
        $this->assertSame('1100.00', number_format(
            (float) DB::table('general_ledgers')->where('account_id', $this->retained->id)->where('journal_id', $second->id)->value('credit'),
            2,
            '.',
            '',
        ));
        $this->assertSame(['4000' => '0.00', '5000' => '0.00'], $this->profitAndLoss('2025-01-01', '2026-12-31', includeClosing: true));
    }

    /**
     * P-7 (properti, seed tetap): untuk aktivitas laba rugi acak, sesudah penutupan saldo laba rugi tahun itu nol
     * (menyertakan penutup), tanpa penutup tidak berubah, laba ditahan memuat laba bersihnya, buku besar tetap seimbang,
     * dan aktivitas tahun berikutnya tidak tersentuh. Pengacak sendiri (bukan `mt_rand` global).
     */
    public function test_p7_random_profit_and_loss_activity_closes_to_zero_and_leaves_the_next_year_alone(): void {
        $random = new Randomizer(new Mt19937(20261207));
        $this->periods->generateYear(2027);
        $net      = 0;
        $expenses = 0;
        $revenues = 0;
        for ($step = 0; $step < 16; $step++) {
            $cents = $random->getInt(1, 5_000_000);
            $date  = sprintf('2026-%02d-%02d', $random->getInt(1, 12), $random->getInt(1, 28));
            if ($random->getInt(0, 2) === 0) {
                $this->book($date, $this->expense, $this->cash, number_format($cents / 100, 2, '.', ''));
                $net -= $cents;
                $expenses++;
            } else {
                $this->book($date, $this->cash, $this->revenue, number_format($cents / 100, 2, '.', ''));
                $net += $cents;
                $revenues++;
            }
        }
        $this->assertGreaterThan(0, $expenses, 'Seed atau jumlah langkah harus menghasilkan minimal satu baris beban.');
        $this->assertGreaterThan(0, $revenues, 'Seed atau jumlah langkah harus menghasilkan minimal satu baris pendapatan.');
        $this->book('2027-01-05', $this->cash, $this->revenue, '777.00');
        $before2026 = $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: false);
        $before2027 = $this->profitAndLoss('2027-01-01', '2027-12-31', includeClosing: true);
        $this->assertNotSame(0, $net);
        $this->softCloseAll();

        $journal = $this->service->close($this->year(), $this->user, $this->service->preview($this->year())->fingerprint());

        $this->assertSame(['4000' => '0.00', '5000' => '0.00'], $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: true));
        $this->assertSame($before2026, $this->profitAndLoss('2026-01-01', '2026-12-31', includeClosing: false));
        $this->assertSame($before2027, $this->profitAndLoss('2027-01-01', '2027-12-31', includeClosing: true));
        $this->assertSame((float) $journal->total_debit, (float) $journal->total_credit);
        $retained = (float) DB::table('general_ledgers')->where('account_id', $this->retained->id)->sum('credit') - (float) DB::table('general_ledgers')->where('account_id', $this->retained->id)->sum('debit');
        $this->assertEqualsWithDelta($net / 100, $retained, 0.005, 'Laba ditahan memuat laba bersih tahun itu.');
        $this->assertEqualsWithDelta((float) DB::table('general_ledgers')->sum('debit'), (float) DB::table('general_ledgers')->sum('credit'), 0.005, 'Buku besar tetap seimbang.');
    }

    // ------------------------------------------------------------------ P-9 atomik

    public function test_p9_a_failure_in_the_middle_of_closing_leaves_nothing_behind(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $journalsBefore = Journal::query()->count();
        $statusesBefore = $this->year()->periods->pluck('status', 'id')->all();

        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event): void {
            if ($event->action === YearEndClosingService::ACTION_CLOSED) {
                throw new RuntimeException('injeksi kegagalan');
            }
        });

        try {
            $this->service->close($this->year(), $this->user);
            $this->fail('Kegagalan yang disuntikkan seharusnya merambat.');
        } catch (RuntimeException $e) {
            $this->assertSame('injeksi kegagalan', $e->getMessage());
        }

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_OPEN, null], [$year->status, $year->closing_journal_id]);
        $this->assertSame($statusesBefore, $year->periods->pluck('status', 'id')->all());
        $this->assertSame($journalsBefore, Journal::query()->count());
        $this->assertSame(0, FiscalPeriodTransition::query()->where('to_status', 'hard_closed')->count());
    }

    public function test_p9_a_failure_while_reopening_leaves_the_year_closed(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $journal = $this->service->close($this->year(), $this->user);

        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event): void {
            if ($event->action === YearEndClosingService::ACTION_REOPENED) {
                throw new RuntimeException('injeksi kegagalan');
            }
        });

        try {
            $this->service->reopen($this->year(), $this->user, 'koreksi');
            $this->fail('Kegagalan yang disuntikkan seharusnya merambat.');
        } catch (RuntimeException) {
            // diharapkan
        }

        $this->assertSame([FiscalYear::STATUS_CLOSED, $journal->id], [$this->year()->status, $this->year()->closing_journal_id]);
        $this->assertSame('posted', $journal->fresh()->status);
        $this->assertSame('hard_closed', $this->lastPeriod()->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());
    }

    public function test_year_end_closing_permissions_are_registered_without_destructive_actions(): void {
        YearEndClosing::initPermissions();
        YearEndClosing::initPermissions();

        $permission = Permission::query()->where('model', YearEndClosing::class)->sole();

        foreach (['select', 'read', 'close', 'reopen'] as $action) {
            $this->assertContains($action, $permission->permissions, "YearEndClosing harus memiliki izin {$action}.");
        }
        foreach (['create', 'write', 'delete'] as $action) {
            $this->assertNotContains($action, $permission->permissions, "YearEndClosing tidak boleh memiliki izin {$action}.");
        }
    }

    // ------------------------------------------------------------------ putaran perbaikan review (7 Desember 2026)

    public function test_closing_and_reopening_need_only_the_year_end_permissions(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $only = User::factory()->create();
        $this->grantModelPermissions($only, YearEndClosing::class, ['select', 'read', 'close', 'reopen']);
        foreach (['close_period', 'hard_close_period', 'reopen_period'] as $permission) {
            $this->assertFalse($this->periods->userHolds($only, $permission), "Pengguna uji tidak boleh memegang {$permission}.");
        }

        $journal = $this->service->close($this->year(), $only);

        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);
        $this->assertSame(['hard_closed'], $this->year()->periods->pluck('status')->unique()->values()->all());
        $this->travelTo(now()->addMinute());

        $this->service->reopen($this->year(), $only, 'koreksi');

        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
        $this->assertSame('soft_closed', $this->lastPeriod()->status);
        $this->assertSame('reversed', $journal->fresh()->status);
    }

    public function test_a_year_closed_without_a_journal_can_be_reopened_and_closed_again(): void {
        $this->softCloseAll();
        $this->assertNull($this->service->close($this->year(), $this->user));

        $this->service->reopen($this->year(), $this->user, 'tidak ada saldo');

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_OPEN, null, null], [$year->status, $year->closing_journal_id, $year->closed_at]);
        $this->assertSame('soft_closed', $this->lastPeriod()->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count(), 'Tidak ada jurnal penutup yang dibalik.');

        $this->givePassingCheckRun($this->lastPeriod());
        $this->assertNull($this->service->close($this->year(), $this->user));
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);
    }

    public function test_reopening_is_refused_for_a_year_closed_without_a_journal_while_its_profit_and_loss_still_has_a_balance(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);
        // Keadaan data lama: tahun berstatus closed, jurnal penutupnya tidak tercatat pada tahun itu.
        $this->year()->forceFill(['closing_journal_id' => null])->save();

        try {
            $this->service->reopen($this->year(), $this->user, 'koreksi');
            $this->fail('Tahun tertutup tanpa jurnal penutup tetapi bersaldo laba rugi harus ditolak.');
        } catch (YearClosingException $e) {
            $this->assertSame('closed_without_journal', $e->reason);
        }

        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);
        $this->assertSame('hard_closed', $this->lastPeriod()->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());
    }

    public function test_reopening_fails_closed_when_the_closing_journal_cannot_be_found(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);
        // Kunci asing ditunda sampai commit (yang tidak pernah terjadi di dalam transaksi pembungkus tes).
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('fiscal_years')->where('id', $this->year()->id)->update(['closing_journal_id' => '01JNONEXISTENT0000000000000']);

        try {
            $this->service->reopen($this->year(), $this->user, 'koreksi');
            $this->fail('Jurnal penutup yang tidak ditemukan harus menolak pembukaan kembali.');
        } catch (YearClosingException $e) {
            $this->assertSame('closing_journal_missing', $e->reason);
        }

        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);
        $this->assertSame('hard_closed', $this->lastPeriod()->status);
    }

    public function test_reopening_is_refused_when_the_closing_journal_changes_under_the_lock(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $first = $this->service->close($this->year(), $this->user);
        $this->travelTo(now()->addMinute());
        $other = Journal::query()->whereKeyNot($first->id)->firstOrFail();
        $this->fireOnceAfterAccountLock(function () use ($other): void {
            // Keadaan yang berubah di sela waktu: id jurnal penutup tahun itu berbeda dari yang dilihat sebelum kunci.
            DB::table('fiscal_years')->where('id', $this->year()->id)->update(['closing_journal_id' => $other->id]);
        });

        try {
            $this->service->reopen($this->year(), $this->user, 'koreksi');
            $this->fail('Id jurnal penutup yang berubah harus menolak pembukaan kembali.');
        } catch (YearClosingException $e) {
            $this->assertSame('year_changed', $e->reason);
        }
        $this->assertSame('hard_closed', $this->lastPeriod()->status);
    }

    public function test_reopening_is_refused_while_any_later_year_is_closed_even_when_the_next_one_is_open(): void {
        $this->periods->generateYear(2025);
        $this->periods->generateYear(2027);
        $this->bookProfitYear('2025');
        $this->softCloseAll('2025');
        $this->service->close($this->year('2025'), $this->user);
        // 2026 tetap terbuka; 2027 ditutup tanpa urutan (setting urutan dimatikan sementara).
        $this->setCloseSequential(false);
        foreach ($this->year('2027')->periods as $period) {
            $this->softClosePeriodForTest($period);
        }
        $this->givePassingCheckRun($this->lastPeriod('2027'));
        $this->service->close($this->year('2027'), $this->user);
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year('2026')->status);

        try {
            $this->service->reopen($this->year('2025'), $this->user, 'koreksi');
            $this->fail('Tahun 2027 yang sudah ditutup seharusnya menahan pembukaan kembali 2025.');
        } catch (YearClosingException $e) {
            $this->assertSame('next_year_closed', $e->reason);
            $this->assertStringContainsString('2027', $e->getMessage());
        }
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year('2025')->status);
    }

    public function test_after_reopening_the_remaining_periods_open_one_by_one_from_the_last(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);
        $this->travelTo(now()->addMinute());
        $this->service->reopen($this->year(), $this->user, 'koreksi');
        $opener  = $this->closerWith(['close_period', 'reopen_period']);
        $period  = fn (string $name): FiscalPeriod => FiscalPeriod::query()->where('name', $name)->firstOrFail();
        $refused = function (string $name, string $laterName) use ($opener, $period): void {
            try {
                $this->periods->reopen($period($name), $opener, 'terlalu cepat');
                $this->fail("Periode {$name} tidak boleh dibuka sebelum urutannya.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($laterName, $e->errors()['status'][0]);
            }
        };

        // Sesudah tahun dibuka: periode 12 soft close, 1 sampai 11 tetap hard close.
        $this->assertSame(['soft_closed', 'hard_closed', 'hard_closed'], [$period('2026-12')->status, $period('2026-11')->status, $period('2026-10')->status]);

        // Periode ke-10 tidak dapat dibuka selagi periode ke-11 masih hard close.
        $refused('2026-10', '2026-11');
        $this->assertSame('hard_closed', $period('2026-10')->status);

        // Periode ke-11 ke soft close boleh (periode ke-12 hanya soft close), tetapi menjadi terbuka penuh menunggu periode ke-12.
        $this->periods->reopen($period('2026-11'), $opener, 'buka ke-11');
        $this->assertSame('soft_closed', $period('2026-11')->status);
        $refused('2026-11', '2026-12');
        $this->assertSame('soft_closed', $period('2026-11')->status);

        // Urutan yang benar: terakhir dulu, lalu ke-11, lalu ke-10.
        $this->periods->reopen($period('2026-12'), $opener, 'buka terakhir');
        $this->assertSame('open', $period('2026-12')->status);
        $this->periods->reopen($period('2026-11'), $opener, 'buka ke-11 penuh');
        $this->assertSame('open', $period('2026-11')->status);
        $this->periods->reopen($period('2026-10'), $opener, 'buka ke-10');
        $this->assertSame('soft_closed', $period('2026-10')->status);
    }

    /**
     * Tes ini berjalan di dalam transaksi pembungkus `RefreshDatabase` (level > 0): layanan tidak memiliki transaksinya,
     * jadi galat konkurensi aslinya dilempar ulang dan TIDAK dipetakan ke `lock_conflict` (pemanggil yang membatalkan
     * transaksinya). Pemetaan di level 0 diuji di `YearEndClosingLockConflictTest`.
     */
    public function test_a_deadlock_inside_an_outer_transaction_is_rethrown_unchanged(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->assertGreaterThan(0, DB::transactionLevel());
        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event): void {
            if ($event->action === YearEndClosingService::ACTION_CLOSED) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        try {
            $this->service->close($this->year(), $this->user);
            $this->fail('Deadlock di dalam transaksi luar harus dilempar ulang.');
        } catch (DeadlockException) {
            // diharapkan: bukan YearClosingException('lock_conflict'). Keadaan setengah tertulis sengaja tidak diperiksa:
            // di dalam transaksi luar pembatalan menjadi tanggung jawab pemanggil (itulah alasan galat tidak dipetakan).
        }
    }

    public function test_a_deadlock_while_reopening_inside_an_outer_transaction_is_rethrown_unchanged(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);
        $this->travelTo(now()->addMinute());
        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event): void {
            if ($event->action === YearEndClosingService::ACTION_REOPENED) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $this->expectException(DeadlockException::class);
        $this->service->reopen($this->year(), $this->user, 'koreksi');
    }

    public function test_a_retained_earnings_account_that_cannot_be_used_has_its_own_blocker(): void {
        $this->bookProfitYear();
        $this->softCloseAll();

        $this->retained->forceFill(['is_disabled' => true])->save();
        $codes = $this->blockerCodes($this->service->preview($this->year()));
        $this->assertContains('retained_earnings_unavailable', $codes);
        $this->assertNotContains('role_unmapped', $codes);

        $this->retained->forceFill(['is_disabled' => false, 'is_group' => true])->save();
        $this->assertContains('retained_earnings_unavailable', $this->blockerCodes($this->service->preview($this->year())));

        $this->retained->forceFill(['is_group' => false])->save();
        $this->retained->delete();
        $codes = $this->blockerCodes($this->service->preview($this->year()));
        $this->assertContains('retained_earnings_unavailable', $codes);
        $this->assertNotContains('role_unmapped', $codes);
    }

    public function test_the_accounts_to_close_cannot_grow_after_the_locks_are_taken(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $extra = $this->makeAccount('5100', 'Beban Lain', 'expense', 'debit');
        $this->grantFiscalPeriodPermissions($this->user, ['post_in_soft_closed']);
        $this->fireOnceAfterAccountLock(function () use ($extra): void {
            // Posting baru ke akun laba rugi yang belum punya saldo, pada periode yang bukan periode terakhir.
            $this->book('2026-06-20', $extra, $this->cash, '75');
        });

        try {
            $this->service->close($this->year(), $this->user);
            $this->fail('Akun yang bertambah sesudah kunci harus menolak penutupan.');
        } catch (YearClosingException $e) {
            $this->assertSame('preview_changed', $e->reason);
        }

        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
        $this->assertSame(['soft_closed'], $this->year()->periods->pluck('status')->unique()->values()->all());
    }

    public function test_a_period_reopened_after_the_locks_fails_the_closing_closed(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->fireOnceAfterAccountLock(function (): void {
            DB::table('fiscal_periods')->where('id', $this->year()->periods()->reorder('start_date')->firstOrFail()->id)->update(['status' => 'open']);
        });

        try {
            $this->service->close($this->year(), $this->user);
            $this->fail('Status periode yang dibaca di bawah kunci harus menahan penutupan.');
        } catch (YearClosingException $e) {
            $this->assertSame('period_open', $e->reason);
        }

        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
    }

    public function test_the_year_close_does_not_lock_profit_and_loss_accounts_without_a_balance(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $idle   = $this->makeAccount('5200', 'Beban Tidak Dipakai', 'expense', 'debit');
        $locked = [];
        DB::listen(function ($query) use (&$locked): void {
            if (preg_match('/^select\s+["`]id["`]\s+from\s+["`]accounts["`]\s+where\s+["`]id["`]\s+in/i', $query->sql) === 1) {
                $locked = [...$locked, ...$query->bindings];
            }
        });

        $this->service->close($this->year(), $this->user);

        $this->assertNotContains($idle->id, $locked, 'Akun laba rugi tanpa saldo tidak dikunci.');
        $this->assertContains($this->revenue->id, $locked);
        $this->assertContains($this->expense->id, $locked);
        $this->assertContains($this->retained->id, $locked);
    }

    public function test_an_account_whose_activity_nets_to_zero_is_not_a_row_of_the_closing_journal(): void {
        $this->bookProfitYear();
        $other = $this->makeAccount('5300', 'Beban Dikoreksi', 'expense', 'debit');
        $this->book('2026-04-01', $other, $this->cash, '100');
        $this->book('2026-04-02', $this->cash, $other, '100');
        $this->softCloseAll();

        $preview = $this->service->preview($this->year());
        $this->assertSame(['4000', '5000'], array_column($preview->rows, 'account_number'));

        $journal = $this->service->close($this->year(), $this->user);
        $this->assertSame([['3100', '0.00', '1100.00'], ['4000', '1500.00', '0.00'], ['5000', '0.00', '400.00']], $this->lines($journal));
    }

    public function test_a_balance_below_the_minor_unit_leaves_a_residue_but_the_journal_stays_balanced(): void {
        $this->book('2026-03-15', $this->cash, $this->revenue, '1000');
        $revenueLine = DB::table('general_ledgers')->where('account_id', $this->revenue->id)->first();
        // Baris lama dengan pecahan di bawah minor unit (layanan jurnal sendiri selalu membulatkan ke minor unit).
        DB::table('general_ledgers')->where('id', $revenueLine->id)->update(['credit' => '1000.0040']);
        $this->softCloseAll();

        $journal = $this->service->close($this->year(), $this->user);

        $this->assertSame([['3100', '0.00', '1000.00'], ['4000', '1000.00', '0.00']], $this->lines($journal));
        $this->assertSame((float) $journal->total_debit, (float) $journal->total_credit);
        $residue = (float) DB::table('report_ledger_line_view')->where('report_type', 'profit_and_loss')->where('account_number', '4000')->selectRaw('SUM(debit) - SUM(credit) as balance')->value('balance');
        $this->assertEqualsWithDelta(-0.004, $residue, 0.00001, 'Batas yang diketahui: residu di bawah minor unit tersisa pada akunnya.');
        $this->assertLessThan(0.005, abs($residue));
    }

    public function test_the_audit_log_of_the_closing_keeps_the_company_wide_figures_out(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $journal = $this->service->close($this->year(), $this->user);

        $log = Log::query()->where('action', YearEndClosingService::ACTION_CLOSED)->where('loggable_id', $this->year()->id)->firstOrFail();

        $this->assertStringNotContainsString('net_profit', json_encode($log->getAttributes(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('"accounts"', json_encode($log->getAttributes(), JSON_THROW_ON_ERROR), 'Jumlah akun seluruh perusahaan juga tidak masuk log.');
        $this->assertStringContainsString($journal->id, json_encode($log->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function test_turning_off_period_enforcement_is_refused_while_a_year_is_closed(): void {
        $this->bookProfitYear();
        $this->softCloseAll();
        $this->service->close($this->year(), $this->user);

        try {
            $this->switchPeriodEnforcement(false);
            $this->fail('Penegakan tidak boleh dimatikan selama ada tahun tertutup.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('enforce_fiscal_period', $e->errors());
            $this->assertStringContainsString('2026', $e->errors()['enforce_fiscal_period'][0]);
        }
        $this->assertTrue($this->periods->enforcesPeriods());

        // Menyimpan nilai yang sama tetap boleh, dan setelah tahunnya dibuka kembali penegakan boleh dimatikan.
        $this->switchPeriodEnforcement(true);
        $this->travelTo(now()->addMinute());
        $this->service->reopen($this->year(), $this->user, 'koreksi');
        $this->switchPeriodEnforcement(false);
        $this->assertFalse($this->periods->enforcesPeriods());
    }

    /**
     * B-8 (Finance G1b, U-G1b-9): jurnal penutup tahun tanpa cabang tidak merusak keseimbangan per cabang. Jurnal bercabang
     * (cabang per baris) tetap seimbang per cabang sesudah penutup, dan kelompok "tanpa cabang" (penutup itu sendiri) seimbang
     * sendiri; neraca saldo cabang A dan B tidak berubah oleh penutup. Neraca (laba ditahan virtual per cabang) diuji di
     * `YearEndClosingReportsTest::test_each_branch_balance_sheet_stays_balanced_after_a_closing_journal_without_branch`.
     */
    public function test_branch_balance_stays_balanced_after_a_year_end_closing_without_branch(): void {
        $branchA = $this->branch;
        $branchB = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $post    = fn (string $date, Account $debit, Account $credit, string $amount, string $branchId) => app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse($date . ' 12:00:00', 'UTC'),
            [new JournalLineDraft($debit->id, debit: $amount, branchId: $branchId), new JournalLineDraft($credit->id, credit: $amount, branchId: $branchId)],
        ));
        $post('2026-03-15', $this->cash, $this->revenue, '1000', $branchA->id);
        $post('2026-06-01', $this->expense, $this->cash, '400', $branchB->id);
        $post('2026-09-01', $this->cash, $this->revenue, '250', $branchB->id);
        $this->softCloseAll();
        $reader = app(BalanceReader::class);
        $range  = new DateRange('2026-01-01', '2026-12-31');
        $before = [$reader->trialBalance($range, $branchA->id), $reader->trialBalance($range, $branchB->id)];

        $journal = $this->service->close($this->year(), $this->user);

        $this->assertTrue($journal->is_closing);
        $this->assertNull($journal->branch_id);
        $this->assertSame([null], DB::table('general_ledgers')->where('journal_id', $journal->id)->pluck('branch_id')->unique()->values()->all());
        foreach ([$branchA->id, $branchB->id, null] as $branchId) {
            $sums = DB::table('general_ledgers')->when($branchId === null, fn ($query) => $query->whereNull('branch_id'), fn ($query) => $query->where('branch_id', $branchId))
                ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')->first();
            $this->assertEqualsWithDelta((float) $sums->debit, (float) $sums->credit, 0.0001, 'Kelompok cabang ' . ($branchId ?? 'tanpa cabang') . ' harus seimbang.');
        }
        // Neraca saldo cabang (tanpa jurnal penutup) tidak berubah dan seimbang: sisi debit sama dengan sisi kredit.
        foreach ([[$branchA, 0], [$branchB, 1]] as [$branch, $index]) {
            $after = $reader->trialBalance($range, $branch->id);
            $this->assertSame($before[$index], $after);
            $this->assertEqualsWithDelta(0.0, array_sum(array_map(fn (array $row): float => (float) $row['closing_balance'], $after)), 0.0001);
        }
        $this->assertEqualsWithDelta(0.0, array_sum(array_map(fn (array $row): float => (float) $row['closing_balance'], $reader->trialBalance($range, null))), 0.0001);
    }

    /**
     * Menjalankan `$callback` sekali, tepat sesudah pernyataan pengunci akun pertama milik layanan (tiruan sela waktu antara
     * kunci akun dan pembacaan sesudahnya; SQLite hanya satu koneksi, jadi tiruan ini menguji bentuk kodenya).
     */
    private function fireOnceAfterAccountLock(callable $callback): void {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $callback): void {
            if ($fired || preg_match('/^select\s+["`]id["`]\s+from\s+["`]accounts["`]\s+where\s+["`]id["`]\s+in/i', $query->sql) !== 1) {
                return;
            }
            $fired = true;
            $callback();
        });
    }

    private function closerWith(array $permissions): User {
        $user = User::factory()->create();
        $this->grantFiscalPeriodPermissions($user, $permissions);

        return $user;
    }
}
