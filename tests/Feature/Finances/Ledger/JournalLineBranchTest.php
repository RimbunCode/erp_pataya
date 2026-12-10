<?php

namespace Tests\Feature\Finances\Ledger;

use App\Exceptions\Finances\InvalidJournalException;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\AccountBalance;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Cabang per baris jurnal (Finance G1b, Requirement 3): isian opsional pada `JournalLineDraft`, cabang header, validasi
 * keseimbangan per kelompok cabang, dan pembalikan yang menyalin cabang setiap baris. Jalur lama (satu cabang per jurnal)
 * tidak berubah.
 */
class JournalLineBranchTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private JournalService $journals;
    private Account $cash;
    private Account $receivable;
    private Account $gain;
    private Branch $other;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class]);
        $this->other      = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $this->gain       = $this->makeAccount('7100', 'Laba Kurs', 'income', 'credit');
        $this->journals   = app(JournalService::class);
    }

    /**
     * @param  list<JournalLineDraft>  $lines
     */
    private function postJournal(array $lines, ?string $branchId = null, string $key = 'doc:1:default'): Journal {
        return $this->journals->post(new JournalDraft(CarbonImmutable::parse('2026-11-04 09:00:00'), $lines, postingKey: $key, branchId: $branchId));
    }

    /**
     * @return array<string, string|null> id akun => cabang barisnya
     */
    private function lineBranches(Journal $journal): array {
        return GeneralLedger::query()->where('journal_id', $journal->id)->orderBy('line_no')->get()->mapWithKeys(fn (GeneralLedger $line): array => [$line->account_id => $line->branch_id])->all();
    }

    public function test_lines_without_their_own_branch_all_take_the_draft_branch_as_before(): void {
        $journal = $this->postJournal([
            new JournalLineDraft($this->cash->id, debit: 100),
            new JournalLineDraft($this->gain->id, credit: 100),
        ], $this->branch->id);

        $this->assertSame($this->branch->id, $journal->branch_id);
        $this->assertSame([$this->cash->id => $this->branch->id, $this->gain->id => $this->branch->id], $this->lineBranches($journal));
    }

    public function test_a_draft_without_any_branch_stays_without_branch(): void {
        $journal = $this->postJournal([new JournalLineDraft($this->cash->id, debit: 5), new JournalLineDraft($this->gain->id, credit: 5)]);

        $this->assertNull($journal->branch_id);
        $this->assertSame([null], array_values(array_unique($this->lineBranches($journal))));
    }

    public function test_balanced_branch_groups_are_accepted_and_the_header_is_left_empty(): void {
        $journal = $this->postJournal([
            new JournalLineDraft($this->receivable->id, debit: 100, branchId: $this->branch->id),
            new JournalLineDraft($this->gain->id, credit: 100, branchId: $this->branch->id),
            new JournalLineDraft($this->receivable->id, debit: 40, branchId: $this->other->id),
            new JournalLineDraft($this->gain->id, credit: 40, branchId: $this->other->id),
            new JournalLineDraft($this->cash->id, debit: 7),
            new JournalLineDraft($this->gain->id, credit: 7),
        ]);

        $this->assertNull($journal->branch_id);
        $this->assertSame([$this->branch->id, $this->branch->id, $this->other->id, $this->other->id, null, null], GeneralLedger::query()->where('journal_id', $journal->id)->orderBy('line_no')->pluck('branch_id')->all());
        // Proyeksi saldo mengelompokkan per cabang baris.
        $this->assertSame(
            ['100.0000', '40.0000', '7.0000'],
            [
                (string) AccountBalance::query()->where('account_id', $this->receivable->id)->where('branch_id', $this->branch->id)->value('debit_total'),
                (string) AccountBalance::query()->where('account_id', $this->receivable->id)->where('branch_id', $this->other->id)->value('debit_total'),
                (string) AccountBalance::query()->where('account_id', $this->cash->id)->whereNull('branch_id')->value('debit_total'),
            ],
        );
    }

    public function test_a_unbalanced_branch_group_is_rejected_and_nothing_is_written(): void {
        try {
            $this->postJournal([
                new JournalLineDraft($this->receivable->id, debit: 100, branchId: $this->branch->id),
                new JournalLineDraft($this->gain->id, credit: 100, branchId: $this->other->id),
            ]);
            $this->fail('Draft tidak seimbang per cabang seharusnya ditolak.');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString($this->branch->id, $e->getMessage());
        }

        $this->assertSame(0, Journal::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('general_ledgers')->count());
    }

    public function test_the_empty_group_is_checked_like_any_other_branch_group(): void {
        $this->expectException(InvalidJournalException::class);

        $this->postJournal([
            new JournalLineDraft($this->receivable->id, debit: 100, branchId: $this->branch->id),
            new JournalLineDraft($this->gain->id, credit: 60, branchId: $this->branch->id),
            new JournalLineDraft($this->cash->id, credit: 40),
        ]);
    }

    public function test_lines_that_all_override_to_the_same_branch_give_the_header_that_branch(): void {
        $journal = $this->postJournal([
            new JournalLineDraft($this->cash->id, debit: 9, branchId: $this->other->id),
            new JournalLineDraft($this->gain->id, credit: 9, branchId: $this->other->id),
        ]);

        $this->assertSame($this->other->id, $journal->branch_id);
    }

    public function test_reversal_copies_the_branch_of_every_line_and_the_reversal_is_balanced_per_branch(): void {
        $original = $this->postJournal([
            new JournalLineDraft($this->receivable->id, debit: 100, branchId: $this->branch->id),
            new JournalLineDraft($this->gain->id, credit: 100, branchId: $this->branch->id),
            new JournalLineDraft($this->receivable->id, debit: 40, branchId: $this->other->id),
            new JournalLineDraft($this->gain->id, credit: 40, branchId: $this->other->id),
            new JournalLineDraft($this->cash->id, debit: 7),
            new JournalLineDraft($this->gain->id, credit: 7),
        ]);

        $reversal = app(JournalReversalService::class)->reverse($original, CarbonImmutable::parse('2026-11-05 09:00:00'), 'koreksi');

        $this->assertNull($reversal->branch_id);
        $this->assertSame(
            GeneralLedger::query()->where('journal_id', $original->id)->orderBy('line_no')->pluck('branch_id')->all(),
            GeneralLedger::query()->where('journal_id', $reversal->id)->orderBy('line_no')->pluck('branch_id')->all(),
        );
    }

    public function test_reversing_a_single_branch_journal_still_copies_the_header_branch(): void {
        $original = $this->postJournal([new JournalLineDraft($this->cash->id, debit: 100), new JournalLineDraft($this->gain->id, credit: 100)], $this->other->id);

        $reversal = app(JournalReversalService::class)->reverse($original, CarbonImmutable::parse('2026-11-05 09:00:00'));

        $this->assertSame($this->other->id, $reversal->branch_id);
        $this->assertSame([$this->other->id], GeneralLedger::query()->where('journal_id', $reversal->id)->pluck('branch_id')->unique()->values()->all());
    }

    public function test_a_legacy_journal_with_mixed_unbalanced_line_branches_can_still_be_reversed(): void {
        // Jurnal legacy hasil backfill Fase 1: header memakai cabang baris pertama, baris menyimpan cabangnya sendiri,
        // sehingga tidak seimbang per kelompok cabang.
        $original = $this->postJournal([new JournalLineDraft($this->cash->id, debit: 100), new JournalLineDraft($this->gain->id, credit: 100)], $this->branch->id);
        $lines    = GeneralLedger::query()->where('journal_id', $original->id)->orderBy('line_no')->get();
        DB::table('general_ledgers')->where('id', $lines[1]->id)->update(['branch_id' => $this->other->id]);

        $reversal = app(JournalReversalService::class)->reverse($original, CarbonImmutable::parse('2026-11-05 09:00:00'));

        $this->assertSame($this->branch->id, $reversal->branch_id);
        $this->assertSame([$this->branch->id], GeneralLedger::query()->where('journal_id', $reversal->id)->pluck('branch_id')->unique()->values()->all());
    }
}
