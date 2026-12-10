<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\RateType;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Revaluasi selisih kurs per cabang (Finance G1b, Requirement 9.1, U-G1b-8): posisi faktur memakai cabang fakturnya, kas/bank
 * tanpa cabang, dan lawan untung/rugi dipecah per kelompok cabang sehingga setiap cabang seimbang sendiri. Total, kunci
 * posting, dan data `fx_revaluation_lines` tidak berubah; pembalikan terjadwal menyalin cabang setiap baris.
 */
class FxRevaluationBranchTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FxRevaluationService $service;
    private Account $unrealizedGain;
    private Account $unrealizedLoss;
    private Account $usdBank;
    private Account $equity;
    private Branch $other;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $this->unrealizedGain = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $this->unrealizedLoss = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $this->usdBank        = $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $this->usdBank->forceFill(['currency_code' => 'USD'])->save();
        $this->equity = $this->makeAccount('3000', 'Modal', 'equity', 'credit');
        $this->other  = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);

        $profile = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $this->unrealizedGain, 'unrealized_fx_loss' => $this->unrealizedLoss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->service = app(FxRevaluationService::class);
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['select', 'read', 'post']);
    }

    private function period(): FiscalPeriod {
        return FiscalPeriod::query()->where('name', '2026-01')->firstOrFail();
    }

    /** Faktur penjualan USD yang dibukukan oleh cabang `$branch` (jurnal fakturnya sendiri ikut bercabang itu). */
    private function invoiceOf(Branch $branch, float $usd): SalesInvoice {
        $main         = $this->branch;
        $this->branch = $branch;
        try {
            return $this->bookedSalesInvoice($usd, '15500');
        } finally {
            $this->branch = $main;
        }
    }

    private function bankLine(string $usd, string $rate): void {
        $base = number_format((float) $usd * (float) $rate, 2, '.', '');
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-01-05 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($this->usdBank->id, debit: $base, foreign: new ForeignAmount('USD', $usd, $rate)),
                new JournalLineDraft($this->equity->id, credit: $base),
            ],
        ));
    }

    /**
     * @return array<string, array{debit: float, credit: float}> kelompok cabang ('' = tanpa cabang) => jumlah
     */
    private function sumsPerBranch(Journal $journal): array {
        $sums = [];
        foreach (GeneralLedger::query()->withoutGlobalScopes()->where('journal_id', $journal->id)->get() as $line) {
            $key                  = (string) $line->branch_id;
            $sums[$key]['debit']  = ($sums[$key]['debit'] ?? 0.0) + (float) $line->debit;
            $sums[$key]['credit'] = ($sums[$key]['credit'] ?? 0.0) + (float) $line->credit;
        }

        return $sums;
    }

    public function test_the_revaluation_journal_is_split_per_branch_and_every_branch_balances_alone(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $this->invoiceOf($this->branch, 1000);   // +200.000 pada cabang utama
        $this->invoiceOf($this->other, 400);     // +80.000 pada cabang lain
        $this->bankLine('100', '15500');          // +20.000 pada kas/bank, tanpa cabang
        $preview = $this->service->preview($this->period());
        $this->assertSame($preview->fingerprint(), $this->service->preview($this->period())->fingerprint());
        foreach ($preview->positions as $position) {
            $this->assertArrayNotHasKey('branch_id', $position, 'Pratinjau tidak berubah: tidak memuat cabang.');
        }

        $revaluation = $this->service->post($this->period(), $this->user);

        $journal = $revaluation->journal;
        $this->assertTrue($journal->is_revaluation);
        $this->assertNull($journal->branch_id);
        $this->assertSame("fx_revaluation:{$this->period()->id}:all:1", $journal->posting_key);
        $this->assertSame(['300000.0000', '0.0000'], [$revaluation->total_gain, $revaluation->total_loss]);
        $this->assertSame(3, $revaluation->lines()->count());
        $sums = $this->sumsPerBranch($journal);
        $this->assertEqualsCanonicalizing(['', $this->branch->id, $this->other->id], array_keys($sums));
        foreach ($sums as $key => $sum) {
            $this->assertEqualsWithDelta($sum['debit'], $sum['credit'], 0.0001, "Kelompok {$key} harus seimbang sendiri.");
        }
        $this->assertEqualsWithDelta(200_000.0, $sums[$this->branch->id]['debit'], 0.0001);
        $this->assertEqualsWithDelta(80_000.0, $sums[$this->other->id]['debit'], 0.0001);
        $this->assertEqualsWithDelta(20_000.0, $sums['']['debit'], 0.0001);
        // Jumlah lawan untung sama dengan satu baris lama: 300.000 seluruhnya.
        $this->assertEqualsWithDelta(300_000.0, (float) GeneralLedger::query()->withoutGlobalScopes()->where('journal_id', $journal->id)->where('account_id', $this->unrealizedGain->id)->sum('credit'), 0.0001);
        // Neraca saldo per cabang memuat bagian cabangnya saja.
        $reader = app(BalanceReader::class);
        $this->assertEqualsWithDelta(80_000.0, (float) ($reader->trialBalance(new DateRange, $this->other->id)[$this->unrealizedGain->id]['credit'] ?? 0), 0.0001);
        $this->assertTrue($this->service->preview($this->period())->isComplete());
    }

    public function test_position_lines_keep_their_original_order_and_counter_lines_follow_per_branch(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $byOther = $this->invoiceOf($this->other, 400);
        $byMain  = $this->invoiceOf($this->branch, 1000);
        $this->bankLine('100', '15500');
        // Urutan posisi pada pratinjau menjadi urutan baris jurnal (Requirement 4.1): faktur menurut kuncinya, lalu kas/bank.
        $expectedPositions = array_map(
            fn (array $position): ?string => $position['document_id'] === null ? null : ($position['document_id'] === $byMain->id ? $this->branch->id : $this->other->id),
            $this->service->preview($this->period())->positions,
        );
        $this->assertCount(3, $expectedPositions);

        $revaluation = $this->service->post($this->period(), $this->user);

        $lines = DB::table('general_ledgers')->where('journal_id', $revaluation->journal_id)->orderBy('line_no')->get(['account_id', 'branch_id']);
        $this->assertSame($expectedPositions, $lines->take(3)->pluck('branch_id')->all(), 'Baris posisi mengikuti urutan posisi, tidak dikelompokkan per cabang.');
        $counters = $lines->slice(3)->values();
        $this->assertSame([$this->unrealizedGain->id], $counters->pluck('account_id')->unique()->values()->all());
        $this->assertSame([null, $this->branch->id, $this->other->id], $counters->pluck('branch_id')->all(), 'Baris lawan per cabang di akhir: tanpa cabang, lalu id cabang menaik.');
    }

    /**
     * @return array<string, list<string|null>> nomor akun => cabang tiap barisnya di jurnal (urutan baris)
     */
    private function branchesByAccount(Journal $journal): array {
        $rows = DB::table('general_ledgers as gl')->join('accounts as a', 'a.id', '=', 'gl.account_id')->where('gl.journal_id', $journal->id)->orderBy('gl.line_no')->get(['a.account_number', 'gl.branch_id']);
        $by   = [];
        foreach ($rows as $row) {
            $by[(string) $row->account_number][] = $row->branch_id;
        }

        return $by;
    }

    private function assertEveryBranchGroupBalances(Journal $journal): void {
        foreach ($this->sumsPerBranch($journal) as $key => $sum) {
            $this->assertEqualsWithDelta($sum['debit'], $sum['credit'], 0.0001, "Kelompok '{$key}' harus seimbang sendiri.");
        }
    }

    public function test_a_payable_position_takes_the_branch_of_its_purchase_invoice(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $this->invoiceOf($this->branch, 1000);                        // piutang naik: untung 200.000, cabang utama
        $purchase = $this->bookedPurchaseInvoice(500, '15500');       // utang naik: rugi 100.000
        DB::table('purchase_invoices')->where('id', $purchase->id)->update(['branch_id' => $this->other->id]);
        app(SourceBranchRegistry::class)->flush(); // cache dokumen berlaku per request/job; tes mengubah cabang di tengah

        $revaluation = $this->service->post($this->period(), $this->user);

        $by = $this->branchesByAccount($revaluation->journal);
        $this->assertSame([$this->branch->id], $by[(string) $this->receivable->account_number]);
        $this->assertSame([$this->other->id], $by[(string) $this->payable->account_number], 'Posisi utang mengikuti cabang Purchase Invoice.');
        $this->assertSame([$this->branch->id], $by[(string) $this->unrealizedGain->account_number]);
        $this->assertSame([$this->other->id], $by[(string) $this->unrealizedLoss->account_number]);
        $this->assertNull($revaluation->journal->branch_id);
        $this->assertEveryBranchGroupBalances($revaluation->journal);
    }

    public function test_a_return_position_takes_the_branch_of_the_return_not_the_original_invoice(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $original = $this->invoiceOf($this->branch, 1000);
        $this->approve($this->receipt($original, 1000, '15500')); // faktur asal lunas, sehingga retur menjadi kredit terbuka tersendiri
        $main         = $this->branch;
        $this->branch = $this->other;
        try {
            $return = $this->bookedSalesReturn($original->fresh(), 300, '15500');
        } finally {
            $this->branch = $main;
        }
        $this->assertSame($this->other->id, DB::table('sales_invoices')->where('id', $return->id)->value('branch_id'));

        $revaluation = $this->service->post($this->period(), $this->user);

        $by = $this->branchesByAccount($revaluation->journal);
        $this->assertSame([$this->other->id], $by[(string) $this->receivable->account_number], 'Posisi retur terbuka mengikuti cabang dokumen retur, bukan faktur asal.');
        $this->assertEveryBranchGroupBalances($revaluation->journal);
    }

    public function test_an_invoice_position_without_a_branch_joins_the_no_branch_group_with_cash_and_bank(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $branchless = $this->invoiceOf($this->branch, 1000);
        DB::table('sales_invoices')->where('id', $branchless->id)->update(['branch_id' => null]);
        app(SourceBranchRegistry::class)->flush();
        $this->invoiceOf($this->other, 400);
        $this->bankLine('100', '15500');

        $revaluation = $this->service->post($this->period(), $this->user);

        $sums = $this->sumsPerBranch($revaluation->journal);
        $this->assertEqualsCanonicalizing(['', $this->other->id], array_keys($sums), 'Faktur tanpa cabang dan kas/bank satu kelompok tanpa cabang.');
        $this->assertEqualsWithDelta(220_000.0, $sums['']['debit'], 0.0001);
        $this->assertEqualsWithDelta(80_000.0, $sums[$this->other->id]['debit'], 0.0001);
        $this->assertEveryBranchGroupBalances($revaluation->journal);
        $this->assertNull($revaluation->journal->branch_id);
    }

    public function test_the_scheduled_reversal_copies_the_branch_of_every_line(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $this->invoiceOf($this->branch, 1000);
        $this->invoiceOf($this->other, 400);
        $this->bankLine('100', '15500');
        $revaluation = $this->service->post($this->period(), $this->user);

        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->assertSame(1, $this->service->autoReverseDue(now()));

        $revaluation->refresh();
        $original = GeneralLedger::query()->withoutGlobalScopes()->where('journal_id', $revaluation->journal_id)->orderBy('line_no')->pluck('branch_id')->all();
        $reversal = GeneralLedger::query()->withoutGlobalScopes()->where('journal_id', $revaluation->reversal_journal_id)->orderBy('line_no')->pluck('branch_id')->all();
        $this->assertSame($original, $reversal);
        $this->assertNull($revaluation->reversalJournal->branch_id);
        $this->assertSame([], array_filter($this->sumsPerBranch($revaluation->reversalJournal), fn (array $sum): bool => abs($sum['debit'] - $sum['credit']) > 0.0001));
        $reader = app(BalanceReader::class);
        $this->assertEqualsWithDelta(0.0, (float) ($reader->trialBalance(new DateRange, $this->other->id)[$this->unrealizedGain->id]['closing_balance'] ?? 0), 0.0001);
    }

    public function test_a_single_branch_keeps_the_old_line_order_and_gives_the_header_that_branch(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $this->invoiceOf($this->branch, 1000);

        $revaluation = $this->service->post($this->period(), $this->user);

        $rows = DB::table('general_ledgers as gl')->join('accounts as a', 'a.id', '=', 'gl.account_id')->where('gl.journal_id', $revaluation->journal_id)->orderBy('gl.line_no')->get(['a.account_number', 'gl.branch_id']);
        $this->assertSame(['1200', '4900'], $rows->pluck('account_number')->all());
        $this->assertSame([$this->branch->id, $this->branch->id], $rows->pluck('branch_id')->all());
        $this->assertSame($this->branch->id, $revaluation->journal->branch_id);
    }

    public function test_only_cash_and_bank_positions_keep_the_journal_without_branch_as_before(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $this->bankLine('100', '15500');

        $revaluation = $this->service->post($this->period(), $this->user);

        $this->assertNull($revaluation->journal->branch_id);
        $this->assertSame([null], GeneralLedger::query()->withoutGlobalScopes()->where('journal_id', $revaluation->journal_id)->pluck('branch_id')->unique()->values()->all());
    }

    public function test_a_loss_position_is_split_the_same_way(): void {
        $this->makeRate('USD', 'IDR', '15300', '2026-01-31', RateType::Closing);
        $this->invoiceOf($this->branch, 1000);
        $this->invoiceOf($this->other, 400);

        $revaluation = $this->service->post($this->period(), $this->user);

        $sums = $this->sumsPerBranch($revaluation->journal);
        $this->assertEqualsWithDelta(200_000.0, $sums[$this->branch->id]['credit'], 0.0001);
        $this->assertEqualsWithDelta(80_000.0, $sums[$this->other->id]['credit'], 0.0001);
        $this->assertEqualsWithDelta(280_000.0, (float) GeneralLedger::query()->withoutGlobalScopes()->where('journal_id', $revaluation->journal_id)->where('account_id', $this->unrealizedLoss->id)->sum('debit'), 0.0001);
    }
}
