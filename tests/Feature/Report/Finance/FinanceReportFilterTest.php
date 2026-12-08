<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Report\LedgerLineRow;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\FinanceBranchScope;
use App\Services\Report\Finance\LedgerFilter;
use App\Services\Report\Finance\TrialBalanceFilter;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 3.2 dan 3.3: filter bersama (Requirement 1.5) dan pembatasan cabang (P-10, Requirement 11.2;
 * Q-P5-2).
 */
class FinanceReportFilterTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $cash;
    private Account $revenue;
    private Branch $main;
    private Branch $north;
    private Branch $south;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class]);
        $this->cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->main    = $this->branch;
        DB::table('branches')->where('id', $this->main->id)->update(['is_main_branch' => true]);
        $this->north = Branch::create(['name' => 'Utara', 'code' => 'UT']);
        $this->south = Branch::create(['name' => 'Selatan', 'code' => 'SL']);
        app(FiscalPeriodService::class)->generateYear(2026);

        $this->postEntry(100, '2026-01-10 05:00:00', $this->north->id);
        $this->postEntry(200, '2026-02-10 05:00:00', $this->north->id);
        $this->postEntry(400, '2026-02-10 05:00:00', $this->south->id);

        $this->actAs([$this->main], $this->main);
    }

    private function postEntry(float $amount, string $date, string $branchId): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [new JournalLineDraft($this->cash->id, debit: $amount), new JournalLineDraft($this->revenue->id, credit: $amount)],
            branchId: $branchId,
        ));
    }

    /**
     * @param  list<Branch>  $branches
     */
    private function actAs(array $branches, ?Branch $current): void {
        $this->user->branches()->sync(array_map(fn (Branch $branch) => $branch->id, $branches));
        Auth::login($this->user->fresh());
        session()->forget('currentBranch');
        if ($current !== null) {
            session()->put('currentBranch', $current->id);
        }
        BranchScopeCache::forget();
        DataTableScope::forgetBranchMainStatusCache();
    }

    private function assertForbidden(Closure $run): void {
        try {
            $run();
            $this->fail('Harus ditolak 403.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_a_main_branch_user_may_read_all_or_any_branch(): void {
        $this->actAs([$this->main], $this->main);
        $scope = app(FinanceBranchScope::class);

        $this->assertNull($scope->resolve(null));
        $this->assertSame($this->south->id, $scope->resolve($this->south->id));
    }

    public function test_the_active_non_main_branch_limits_the_report_even_for_a_main_branch_user(): void {
        $this->actAs([$this->main, $this->north], $this->north);

        $this->assertSame($this->north->id, app(FinanceBranchScope::class)->resolve($this->south->id));
    }

    public function test_a_branch_user_never_sees_another_branch(): void {
        $this->actAs([$this->north], $this->north);

        $filter = TrialBalanceFilter::fromValues(['branch_id' => $this->south->id]);
        $this->assertSame($this->north->id, $filter->branchId());

        $rows = app(BalanceReader::class)->trialBalance($filter->range(), $filter->branchId(), $filter->includeLegacyUnbalanced());
        $this->assertSame('300.0000', $rows[$this->cash->id]['closing_balance']);

        $query = LedgerLineRow::query();
        DataTableScope::applyBranchFilter($query);
        LedgerFilter::fromValues(['branch_id' => $this->south->id])->applyTo($query);
        $this->assertSame([$this->north->id], $query->pluck('branch_id')->unique()->values()->all());

        $this->assertSame([$this->north->id], LedgerLineRow::query()->pluck('branch_id')->unique()->values()->all(), 'Global scope cabang juga membatasi.');
    }

    public function test_a_session_branch_the_user_does_not_belong_to_is_rejected(): void {
        $this->actAs([$this->north], $this->south);
        $this->assertForbidden(fn () => app(FinanceBranchScope::class)->resolve(null));

        $this->actAs([$this->north], $this->main);
        $this->assertForbidden(fn () => TrialBalanceFilter::fromValues([]));
    }

    public function test_a_disabled_selected_branch_is_rejected_for_every_user(): void {
        DB::table('branches')->where('id', $this->north->id)->update(['is_disabled' => true]);

        // SEC-19: cabang nonaktif tidak bisa menjadi cabang terpilih, juga bagi pengguna cabang utama.
        $this->actAs([$this->north], $this->north);
        $this->assertForbidden(fn () => app(FinanceBranchScope::class)->resolve(null));

        $this->actAs([$this->main, $this->north], $this->north);
        $this->assertForbidden(fn () => app(FinanceBranchScope::class)->resolve($this->north->id));
        $this->assertForbidden(fn () => TrialBalanceFilter::fromValues([]));

        $this->actAs([$this->main, $this->south], $this->south);
        $this->assertSame($this->south->id, app(FinanceBranchScope::class)->resolve(null));
    }

    public function test_a_branch_user_without_an_active_branch_is_rejected(): void {
        $this->actAs([$this->north], null);
        $this->assertForbidden(fn () => app(FinanceBranchScope::class)->resolve(null));

        $this->actAs([$this->main], null);
        $this->assertNull(app(FinanceBranchScope::class)->resolve(null));
    }

    /**
     * Antrean dan jadwal tidak punya pengguna login: filter laporan tidak boleh diam-diam membaca semua cabang.
     */
    public function test_without_a_logged_in_user_the_scope_is_closed(): void {
        Auth::logout();

        $this->assertForbidden(fn () => app(FinanceBranchScope::class)->resolve(null));
        $this->assertForbidden(fn () => app(FinanceBranchScope::class)->resolve($this->south->id));
        $this->assertForbidden(fn () => TrialBalanceFilter::fromValues([]));
        $this->assertForbidden(fn () => LedgerFilter::fromValues([]));
    }

    public function test_trial_balance_keeps_history_while_the_ledger_is_limited_to_the_range(): void {
        $this->actAs([$this->main], $this->main);
        $values = ['date_from' => '2026-02-01', 'date_to' => '2026-02-28'];

        $trial  = LedgerLineRow::query()->where('account_id', $this->cash->id);
        $ledger = LedgerLineRow::query()->where('account_id', $this->cash->id);
        TrialBalanceFilter::fromValues($values)->applyTo($trial);
        LedgerFilter::fromValues($values)->applyTo($ledger);

        $this->assertSame(3, $trial->count());
        $this->assertSame(2, $ledger->count());
    }

    public function test_a_fiscal_period_sets_the_range(): void {
        $period = FiscalPeriod::query()->where('name', '2026-02')->firstOrFail();

        $filter = TrialBalanceFilter::fromValues(['fiscal_period_id' => $period->id, 'date_from' => '', 'date_to' => null]);

        $this->assertSame(['2026-02-01', '2026-02-28'], [$filter->range()->from, $filter->range()->to]);
        $this->assertSame('2026-02', $filter->toSummary()[__('report.filter.fiscal_period')]);
    }

    public function test_a_fiscal_period_cannot_be_combined_with_a_date(): void {
        $period = (string) FiscalPeriod::query()->where('name', '2026-02')->firstOrFail()->id;

        foreach (['date_from', 'date_to'] as $key) {
            foreach ([TrialBalanceFilter::class, LedgerFilter::class] as $filter) {
                try {
                    $filter::fromValues(['fiscal_period_id' => $period, $key => '2026-02-10']);
                    $this->fail("Harus ditolak: {$filter} {$key}");
                } catch (ValidationException $e) {
                    $this->assertSame([__('report.filter.period_with_dates')], $e->errors()[$key]);
                }
            }
        }
    }

    public function test_invalid_values_are_rejected(): void {
        foreach ([
            ['date_from' => '2026-02-30'],
            ['date_to'          => 'kemarin'],
            ['date_from'        => '2026-03-01', 'date_to' => '2026-02-01'],
            ['fiscal_period_id' => 'tidak-ada'],
            ['currency'         => 'USD'],
        ] as $values) {
            try {
                TrialBalanceFilter::fromValues($values);
                $this->fail('Harus ditolak: ' . json_encode($values));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_ledger_filter_narrows_by_account_source_and_legacy_flag_and_summarises(): void {
        $journal = $this->postEntry(5, '2026-03-01 05:00:00', $this->north->id);
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);

        $filter = LedgerFilter::fromValues(['account_id' => $this->cash->id, 'include_legacy' => '0', 'branch_id' => $this->north->id]);
        $query  = LedgerLineRow::query();
        $filter->applyTo($query);

        $this->assertSame(2, $query->count());
        $this->assertSame($this->cash->id, $filter->accountId());
        $this->assertFalse($filter->includeLegacyUnbalanced());
        $summary = $filter->toSummary();
        $this->assertSame('Utara', $summary[__('report.filter.branch')]);
        $this->assertSame('1100 - Kas', $summary[__('report.filter.account_id')]);
        $this->assertArrayHasKey(__('report.filter.legacy_unbalanced'), $summary);

        $bySource = LedgerLineRow::query();
        LedgerFilter::fromValues(['source_type' => Journal::class, 'source_id' => 'tidak-ada'])->applyTo($bySource);
        $this->assertSame(0, $bySource->count());

        $byParty = LedgerLineRow::query();
        LedgerFilter::fromValues(['party_type' => Branch::class, 'party_id' => 'tidak-ada'])->applyTo($byParty);
        $this->assertSame(0, $byParty->count());
    }

    public function test_keys_cover_the_shared_filters(): void {
        $this->assertSame(['date_from', 'date_to', 'fiscal_period_id', 'branch_id', 'currency', 'include_legacy'], TrialBalanceFilter::KEYS);
        $this->assertSame([], array_diff(TrialBalanceFilter::KEYS, LedgerFilter::KEYS));
        $this->assertSame([], TrialBalanceFilter::fromValues([])->toSummary());
    }
}
