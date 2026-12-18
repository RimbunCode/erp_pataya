<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\GlPostingStatus;
use App\Models\Core\Log;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Closing\Checks\PendingDocumentsCheck;
use App\Services\Finances\Closing\Checks\PostingQueueCheck;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 5.0 dan 5.1: `PeriodCloseController` (halaman Tutup Periode): izin dibaca dari peran di database,
 * jalankan pemeriksaan (kunci per periode, jeda, throttle), soft close dengan gerbang checklist, hard close dengan dua
 * izin, buka kembali dengan alasan, override warning, dan bentuk data yang dikirim ke halaman.
 */
class PeriodCloseControllerTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FiscalPeriodService $periods;
    private PeriodCloseService $closing;
    private JournalService $journals;
    private Account $cash;
    private Account $revenue;
    private User $holder;

    protected function setUp(): void {
        parent::setUp();

        // Halaman baru belum ada di manifest Vite hasil build lama; tes ini memeriksa data Inertia, bukan aset.
        $this->withoutVite();
        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, GlPostingStatus::class, SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, DeliveryNote::class, PurchaseReceipt::class, StockEntry::class]);
        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->periods  = app(FiscalPeriodService::class);
        $this->closing  = app(PeriodCloseService::class);
        $this->journals = app(JournalService::class);
        $this->periods->generateYear(2026);

        // Pelaku persiapan lewat service (memegang semua izin penutupan di database); pengguna uji `$this->user` hanya
        // memegang izin yang diminta tiap `actingWith`.
        $this->holder = User::factory()->create(['name' => 'Rina Penutup']);
        $this->grantFiscalPeriodPermissions($this->holder, ['close_period', 'hard_close_period', 'reopen_period', 'post_in_soft_closed', 'override_close_warning']);
        $this->setCloseSequential(false);

        // Dua check cukup (satu blocking, satu warning) dan tanpa jeda antarputaran, kecuali tes jeda.
        config([
            'finance.closing.checks'               => [PostingQueueCheck::class, PendingDocumentsCheck::class],
            'finance.closing.run_cooldown_seconds' => 0,
        ]);
    }

    /**
     * @param  list<string>  $permissions  izin FiscalPeriod
     */
    private function actingWith(array $permissions, bool $onlyCreator = false): static {
        $this->revokeAllRoles($this->user);
        $this->grantFiscalPeriodPermissions($this->user, $permissions, $onlyCreator);
        // Versi izin sesi dihitung dari jumlah dan waktu ubah peran: dua pemberian izin dalam detik yang sama dapat tampak
        // sama, jadi sesi dikosongkan agar izin selalu dihitung ulang dari database.
        $this->flushSession();

        return $this->withCookie('lang', 'en')->actingAs($this->user);
    }

    private function period(string $name = '2026-01'): FiscalPeriod {
        return FiscalPeriod::query()->where('name', $name)->firstOrFail();
    }

    private function postJournal(string $date): Journal {
        return $this->journals->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->cash->id, 1000, 0, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, 0, 1000, againstAccountId: $this->cash->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    private function draftInvoice(): SalesInvoice {
        $receivable = Account::query()->where('account_number', '1200')->first() ?? $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');

        return $this->makeSalesInvoice($receivable, $this->revenue, ['date' => '2026-01-15', 'status' => [FormStatus::DRAFT]]);
    }

    private function pendingPosting(): void {
        DB::table('gl_posting_statuses')->insert(['id' => (string) Str::ulid(), 'referenceable_type' => SalesInvoice::class, 'referenceable_id' => (string) Str::ulid(), 'status' => 'pending', 'retry_count' => 0, 'created_at' => '2026-01-10 08:00:00', 'updated_at' => '2026-01-10 08:00:00']);
    }

    private function runChecksVia(string $name = '2026-01', array $permissions = ['select', 'close_period']): PeriodCloseRun {
        $this->actingWith($permissions)->post(route('periodClose.runChecks', $this->period($name)))->assertRedirect();

        return $this->closing->latestRun($this->period($name));
    }

    /* ------------------------------------------------------------------ halaman */

    public function test_index_requires_select_permission(): void {
        $this->actingWith(['read'])->get(route('periodClose.index'))->assertForbidden();
    }

    public function test_index_lists_periods_selects_the_earliest_open_one_and_reports_permission_flags(): void {
        $this->softClosePeriodForTest($this->period('2026-01'));

        $this->actingWith(['select', 'close_period', 'hard_close_period'])->get(route('periodClose.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finances/PeriodClose/Index')
                ->has('fiscalYears', 1)
                ->has('fiscalYears.0.periods', 12)
                ->where('fiscalYears.0.periods.0.status', 'soft_closed')
                ->where('selected.name', '2026-02')
                ->where('selected.status', 'open')
                ->where('selected.run', null)
                ->where('selected.gate.kind', 'soft')
                ->where('selected.gate.ready', false)
                ->where('selected.gate.problem', 'needs_run')
                ->where('enforceFiscalPeriod', false)
                ->where('canRunChecks', true)
                ->where('canSoftClose', true)
                ->where('canHardClose', true)
                ->where('canReopen', false)
                ->where('canOverride', false));
    }

    public function test_hard_close_flag_needs_both_permissions(): void {
        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index'))
            ->assertInertia(fn ($page) => $page->where('canHardClose', false)->where('canSoftClose', true));
        $this->actingWith(['select', 'hard_close_period'])->get(route('periodClose.index'))
            ->assertInertia(fn ($page) => $page->where('canHardClose', false)->where('canSoftClose', false)->where('canRunChecks', false));
    }

    public function test_index_selected_period_comes_from_a_verified_id_and_unknown_ids_are_ignored(): void {
        $this->actingWith(['select'])->get(route('periodClose.index', ['period' => $this->period('2026-05')->id]))
            ->assertInertia(fn ($page) => $page->where('selected.name', '2026-05'));

        foreach (['bukan-id', (string) Str::ulid(), '', "' OR 1=1 --"] as $bad) {
            $this->actingWith(['select'])->get(route('periodClose.index', ['period' => $bad]))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('selected.name', '2026-01'));
        }

        $this->actingWith(['select'])->get(route('periodClose.index', ['period' => ['a' => 'b']]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('selected.name', '2026-01'));
    }

    public function test_index_without_any_fiscal_year_has_no_selection(): void {
        FiscalPeriod::query()->delete();
        FiscalYear::query()->delete();

        $this->actingWith(['select'])->get(route('periodClose.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('selected', null)->where('fiscalYears', []));
    }

    public function test_index_shows_the_latest_run_with_items_links_and_only_counts_in_details(): void {
        $this->draftInvoice();
        $this->pendingPosting();
        $run = $this->runChecksVia();

        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index'))
            ->assertInertia(fn ($page) => $page
                ->where('selected.run.id', $run->id)
                ->where('selected.run.status', 'fail')
                ->where('selected.run.stale', false)
                ->where('selected.run.triggered_by', $this->user->name)
                ->where('selected.run.items.0.check_key', 'posting_queue')
                ->where('selected.run.items.0.name', 'Posting queue')
                ->where('selected.run.items.0.severity', 'blocking')
                ->where('selected.run.items.0.status', 'fail')
                ->where('selected.run.items.0.links.0.url', route('gl-posting-statuses.index', absolute: false))
                ->where('selected.run.items.1.check_key', 'pending_documents')
                ->where('selected.run.items.1.status', 'warn')
                ->where('selected.run.items.1.overridden', false)
                ->where('selected.gate.problem', 'run_failed'));

        // Detail tidak membawa kunci `links` (dipindah ke `links`) dan hanya skalar atau daftar skalar.
        $payload = $this->actingWith(['select'])->get(route('periodClose.index'))->viewData('page')['props']['selected']['run']['items'];
        foreach ($payload as $item) {
            $this->assertArrayNotHasKey('links', $item['details']);
            foreach ($item['details'] as $value) {
                $this->assertTrue(\is_scalar($value) || $value === null || (\is_array($value) && array_filter($value, fn ($entry) => ! \is_scalar($entry) && $entry !== null) === []));
            }
        }
    }

    public function test_links_without_a_route_are_dropped_and_missing_ones_get_a_fallback_or_a_hint(): void {
        $period = $this->period();
        $run    = PeriodCloseRun::forceCreate(['fiscal_period_id' => $period->id, 'started_at' => now()->subMinute(), 'finished_at' => now()->subSeconds(50), 'status' => 'fail', 'stale' => false]);
        $make   = fn (string $key, array $details) => PeriodCloseRunItem::forceCreate(['period_close_run_id' => $run->id, 'check_key' => $key, 'severity' => 'blocking', 'status' => 'fail', 'message' => 'x', 'details' => $details]);
        $make('posting_queue', ['count' => 1, 'links' => [['route' => 'rute.tidak.ada'], ['route' => 'journals.show'], ['route' => 'reports.trialBalance', 'query' => ['a' => 'b']], 'bukan-array']]);
        $make('balance_projection', ['mismatches' => 2]);
        $make('fx_revaluation_posted', ['count' => 1]);
        $make('depreciation_posted', ['count' => 3, 'nested' => ['a' => ['b' => 1]]]);

        $items = $this->actingWith(['select'])->get(route('periodClose.index'))->viewData('page')['props']['selected']['run']['items'];
        $items = collect($items)->keyBy('check_key');

        // Rute yang tidak ada atau butuh parameter dilewati; rute sah menjadi URL relatif dengan label.
        $this->assertSame([['label' => 'Trial Balance', 'url' => route('reports.trialBalance', ['a' => 'b'], false)]], $items['posting_queue']['links']);
        $this->assertSame([], $items['balance_projection']['links']);
        $this->assertStringContainsString('finance:rebuild-balances', $items['balance_projection']['hint']);
        $this->assertSame(route('fxRevaluations.index', absolute: false), $items['fx_revaluation_posted']['links'][0]['url']);
        $this->assertSame(route('assets.index', absolute: false), $items['depreciation_posted']['links'][0]['url']);
        $this->assertArrayNotHasKey('nested', $items['depreciation_posted']['details'], 'Detail bersarang dalam dibuang.');
        $this->assertNull($items['posting_queue']['hint']);
    }

    public function test_index_marks_a_run_stale_after_a_new_journal_and_lists_transitions_newest_first(): void {
        $run = $this->runChecksVia();
        $this->travel(2)->seconds();
        $this->postJournal('2026-01-20');

        $this->softClosePeriodForTest($this->period('2026-02'));

        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index', ['period' => $this->period()->id]))
            ->assertInertia(fn ($page) => $page
                ->where('selected.run.id', $run->id)
                ->where('selected.run.stale', true)
                ->where('selected.gate.problem', 'run_stale'));

        $this->actingWith(['select', 'close_period', 'hard_close_period'])->get(route('periodClose.index', ['period' => $this->period('2026-02')->id]))
            ->assertInertia(fn ($page) => $page
                ->has('selected.transitions', 1)
                ->where('selected.transitions.0.from', 'open')
                ->where('selected.transitions.0.to', 'soft_closed')
                ->where('selected.gate.kind', 'hard'));
    }

    /* ------------------------------------------------------------------ 5.0: jalankan pemeriksaan */

    public function test_run_checks_requires_close_period_from_the_database_roles(): void {
        $period = $this->period();

        $this->actingWith(['select', 'reopen_period', 'hard_close_period', 'override_close_warning'])->post(route('periodClose.runChecks', $period))->assertForbidden();
        $this->actingWith(['select', 'close_period'], onlyCreator: true)->post(route('periodClose.runChecks', $period))->assertForbidden();

        $this->assertSame(0, PeriodCloseRun::query()->count());
    }

    public function test_run_checks_stores_a_run_by_the_actor_and_flashes_the_result(): void {
        $this->actingWith(['select', 'close_period'])->post(route('periodClose.runChecks', $this->period()))
            ->assertRedirect()
            ->assertSessionHas('success');

        $run = PeriodCloseRun::query()->firstOrFail();
        $this->assertSame($this->user->id, $run->triggered_by_id);
        $this->assertSame($this->period()->id, $run->fiscal_period_id);
        $this->assertSame(2, $run->items()->count());
        $this->assertNotNull(Log::query()->where('action', 'close_checks_run')->first());
    }

    public function test_run_checks_ignores_a_period_that_does_not_exist(): void {
        $this->actingWith(['select', 'close_period'])->post(route('periodClose.runChecks', (string) Str::ulid()))->assertNotFound();

        $this->assertSame(0, PeriodCloseRun::query()->count());
    }

    public function test_run_checks_is_refused_for_a_hard_closed_period(): void {
        $period = $this->period();
        $period->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();

        $this->actingWith(['select', 'close_period'])->post(route('periodClose.runChecks', $period))->assertSessionHasErrors('run');

        $this->assertSame(0, PeriodCloseRun::query()->count());
    }

    public function test_run_checks_has_a_cooldown_per_period(): void {
        config(['finance.closing.run_cooldown_seconds' => 60]);

        $this->runChecksVia('2026-01');
        $this->actingWith(['select', 'close_period'])->post(route('periodClose.runChecks', $this->period('2026-01')))->assertSessionHasErrors('run');
        $this->assertSame(1, PeriodCloseRun::query()->where('fiscal_period_id', $this->period('2026-01')->id)->count());

        // Periode lain tidak terpengaruh.
        $this->runChecksVia('2026-02');
        $this->assertSame(1, PeriodCloseRun::query()->where('fiscal_period_id', $this->period('2026-02')->id)->count());

        // Sesudah jeda berlalu, putaran baru diizinkan.
        $this->travel(61)->seconds();
        $this->runChecksVia('2026-01');
        $this->assertSame(2, PeriodCloseRun::query()->where('fiscal_period_id', $this->period('2026-01')->id)->count());
    }

    public function test_run_checks_is_refused_while_another_run_holds_the_period_lock(): void {
        $lock = Cache::lock('finance:period-close-checks:' . $this->period()->id, 60);
        $this->assertTrue($lock->get());

        try {
            $this->actingWith(['select', 'close_period'])->post(route('periodClose.runChecks', $this->period()))->assertSessionHasErrors('run');
            $this->assertSame(0, PeriodCloseRun::query()->count());

            // Periode lain memakai kunci lain.
            $this->runChecksVia('2026-02');
        } finally {
            $lock->release();
        }

        // Kunci dilepas: putaran berikutnya berjalan, dan kunci dilepas lagi sesudahnya.
        $this->runChecksVia('2026-01');
        $this->assertTrue(Cache::lock('finance:period-close-checks:' . $this->period()->id, 60)->get());
    }

    public function test_run_checks_releases_the_lock_when_the_cooldown_refuses(): void {
        config(['finance.closing.run_cooldown_seconds' => 60]);
        $this->runChecksVia();
        $this->actingWith(['select', 'close_period'])->post(route('periodClose.runChecks', $this->period()))->assertSessionHasErrors('run');

        $lock = Cache::lock('finance:period-close-checks:' . $this->period()->id, 5);
        $this->assertTrue($lock->get(), 'Kunci harus sudah dilepas setelah penolakan jeda.');
        $lock->release();
    }

    public function test_run_checks_route_is_throttled_per_user(): void {
        config(['finance.closing.run_cooldown_seconds' => 60]);
        $this->actingWith(['select', 'close_period']);

        $statuses = [];
        for ($i = 0; $i < 22; $i++) {
            $statuses[] = $this->post(route('periodClose.runChecks', $this->period()))->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'Lebih dari 20 permintaan per menit harus dibatasi.');
        $this->assertSame(1, PeriodCloseRun::query()->count());
    }

    /* ------------------------------------------------------------------ 5.1: soft close */

    public function test_soft_close_needs_the_permission_and_a_passing_fresh_run(): void {
        $period = $this->period();

        $this->actingWith(['select', 'reopen_period'])->put(route('periodClose.softClose', $period))->assertForbidden();
        $this->actingWith(['select', 'close_period'], onlyCreator: true)->put(route('periodClose.softClose', $period))->assertForbidden();

        // Tanpa putaran, atau putaran dengan blocking gagal: ditolak dengan galat `status`.
        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $period))->assertSessionHasErrors('status');
        $this->pendingPosting();
        $this->runChecksVia();
        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $period))->assertSessionHasErrors('status');
        $this->assertSame('open', $this->period()->status);

        DB::table('gl_posting_statuses')->delete();
        $run = $this->runChecksVia();
        $this->assertSame('pass', $run->status);

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $period), ['reason' => 'Tutup Januari'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $closed = $this->period();
        $this->assertSame('soft_closed', $closed->status);
        $this->assertSame($this->user->id, $closed->soft_closed_by_id);
        $transition = FiscalPeriodTransition::query()->firstOrFail();
        $this->assertSame($run->id, $transition->period_close_run_id);
        $this->assertSame('Tutup Januari', $transition->reason);
    }

    public function test_soft_close_is_refused_when_a_journal_was_posted_after_the_run(): void {
        $this->runChecksVia();
        $this->travel(2)->seconds();
        $this->postJournal('2026-01-20');

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period()))->assertSessionHasErrors('status');
        $this->assertSame('open', $this->period()->status);
    }

    public function test_a_warning_alone_does_not_stop_soft_close(): void {
        $this->draftInvoice();
        $run = $this->runChecksVia();
        $this->assertSame('warn', $run->status);

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period()))->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->assertSame('soft_closed', $this->period()->status);
    }

    public function test_soft_close_only_accepts_the_reason_and_limits_its_length(): void {
        $this->runChecksVia();

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period()), ['reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason');
        $this->assertSame('open', $this->period()->status);

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period()), [
            'reason'         => 'ok',
            'status'         => 'hard_closed',
            'name'           => 'dibajak',
            'closed_by_id'   => 'orang-lain',
            'fiscal_year_id' => 'x',
        ])->assertRedirect();

        $fresh = $this->period();
        $this->assertSame('soft_closed', $fresh->status);
        $this->assertSame('2026-01', $fresh->name);
        $this->assertSame($this->user->id, $fresh->closed_by_id);
    }

    public function test_the_order_of_closing_still_applies_through_the_page(): void {
        $this->setCloseSequential(true);
        $this->runChecksVia('2026-02', ['select', 'close_period']);

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period('2026-02')))->assertSessionHasErrors('status');
        $this->assertSame('open', $this->period('2026-02')->status);
    }

    /* ------------------------------------------------------------------ 5.1: hard close */

    private function softClosedWithFreshRun(string $name = '2026-01'): FiscalPeriod {
        $this->runChecksVia($name);
        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period($name)))->assertRedirect();
        $this->travel(2)->seconds();
        $this->runChecksVia($name);

        return $this->period($name);
    }

    public function test_hard_close_needs_both_close_period_and_hard_close_period(): void {
        $period = $this->softClosedWithFreshRun();

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.hardClose', $period))->assertForbidden();
        $this->actingWith(['select', 'hard_close_period'])->put(route('periodClose.hardClose', $period))->assertForbidden();
        $this->actingWith(['select', 'close_period', 'hard_close_period'], onlyCreator: true)->put(route('periodClose.hardClose', $period))->assertForbidden();
        $this->assertSame('soft_closed', $this->period()->status);

        $this->actingWith(['select', 'close_period', 'hard_close_period'])->put(route('periodClose.hardClose', $period), ['reason' => 'Final'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('hard_closed', $this->period()->status);
        $this->assertSame($this->closing->latestRun($this->period())->id, FiscalPeriodTransition::query()->where('to_status', 'hard_closed')->firstOrFail()->period_close_run_id);
    }

    public function test_hard_close_is_refused_without_a_fresh_passing_run_and_from_an_open_period(): void {
        $this->actingWith(['select', 'close_period', 'hard_close_period'])->put(route('periodClose.hardClose', $this->period()), ['reason' => 'Final'])->assertSessionHasErrors('status');
        $this->assertSame('open', $this->period()->status);

        $period = $this->softClosedWithFreshRun();
        $this->travel(2)->seconds();
        $this->postJournal('2026-01-20');
        $this->actingWith(['select', 'close_period', 'hard_close_period'])->put(route('periodClose.hardClose', $period), ['reason' => 'Final'])->assertSessionHasErrors('status');
        $this->assertSame('soft_closed', $this->period()->status);

        $this->travel(2)->seconds();
        $this->pendingPosting();
        $this->runChecksVia();
        $this->actingWith(['select', 'close_period', 'hard_close_period'])->put(route('periodClose.hardClose', $period), ['reason' => 'Final'])->assertSessionHasErrors('status');
        $this->assertSame('soft_closed', $this->period()->status);
    }

    public function test_hard_close_requires_a_reason_on_the_page_route_only(): void {
        $period = $this->softClosedWithFreshRun();

        foreach ([[], ['reason' => ''], ['reason' => '   '], ['reason' => str_repeat('x', 1001)]] as $payload) {
            $this->actingWith(['select', 'close_period', 'hard_close_period'])->put(route('periodClose.hardClose', $period), $payload)->assertSessionHasErrors('reason');
        }
        $this->assertSame('soft_closed', $this->period()->status);

        // Hanya rute hard close yang mewajibkan alasan: API service tetap menerima alasan opsional untuk pemanggil lain
        // (soft close lewat rute tanpa alasan diuji di `test_a_warning_alone_does_not_stop_soft_close`).
        $this->assertSame('hard_closed', $this->periods->hardClose($this->period(), $this->holder)->status);
    }

    public function test_index_explains_the_closing_order_before_the_checklist_gate(): void {
        $this->setCloseSequential(true);
        $this->runChecksVia('2026-02');

        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index', ['period' => $this->period('2026-02')->id]))
            ->assertInertia(fn ($page) => $page
                ->where('selected.gate.ready', false)
                ->where('selected.gate.problem', 'previous_period_open')
                ->where('selected.gate.previous', '2026-01'));

        // Server tetap menolak bila dipaksa.
        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period('2026-02')))->assertSessionHasErrors('status');
        $this->assertSame('open', $this->period('2026-02')->status);

        // Urutan dimatikan atau periode pertama: tidak ada keterangan urutan.
        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index', ['period' => $this->period('2026-01')->id]))
            ->assertInertia(fn ($page) => $page->where('selected.gate.previous', null)->where('selected.gate.problem', 'needs_run'));
        $this->setCloseSequential(false);
        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index', ['period' => $this->period('2026-02')->id]))
            ->assertInertia(fn ($page) => $page->where('selected.gate.previous', null)->where('selected.gate.ready', true));
    }

    public function test_a_run_without_finished_at_is_reported_as_unfinished_and_never_counts_as_a_result(): void {
        $period = $this->period();
        $run    = PeriodCloseRun::forceCreate(['fiscal_period_id' => $period->id, 'started_at' => now()->subMinute(), 'stale' => false]);

        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index'))
            ->assertInertia(fn ($page) => $page
                ->where('selected.run.id', $run->id)
                ->where('selected.run.status', null)
                ->where('selected.run.finished_at', null)
                ->where('selected.run.items', [])
                ->where('selected.gate.problem', 'needs_run'));

        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $period))->assertSessionHasErrors('status');

        // Putaran baru dapat dijalankan (jeda dihitung dari awal putaran yang tidak selesai).
        $this->runChecksVia();
        $this->assertSame(2, PeriodCloseRun::query()->count());
    }

    public function test_the_gate_is_only_sent_to_users_who_can_perform_the_action(): void {
        $this->runChecksVia();

        // Hanya `select`: tidak ada alasan penolakan atau nama periode sebelumnya di props.
        $this->actingWith(['select'])->get(route('periodClose.index'))
            ->assertInertia(fn ($page) => $page->where('selected.gate', null)->where('selected.run.id', fn ($id) => $id !== null));

        // Periode soft close: gerbang hard hanya bagi pemegang kedua izin.
        $this->softClosePeriodForTest($this->period('2026-02'));
        $soft = route('periodClose.index', ['period' => $this->period('2026-02')->id]);
        $this->actingWith(['select', 'close_period'])->get($soft)->assertInertia(fn ($page) => $page->where('selected.gate', null));
        $this->actingWith(['select', 'close_period', 'hard_close_period'])->get($soft)->assertInertia(fn ($page) => $page->where('selected.gate.kind', 'hard'));

        // Periode terbuka: gerbang soft bagi pemegang `close_period`; urutan D-23 tidak bocor ke yang lain.
        $this->setCloseSequential(true);
        $open = route('periodClose.index', ['period' => $this->period('2026-03')->id]);
        $this->actingWith(['select'])->get($open)->assertInertia(fn ($page) => $page->where('selected.gate', null));
        $this->actingWith(['select', 'close_period'])->get($open)->assertInertia(fn ($page) => $page->where('selected.gate.previous', '2026-01'));
    }

    public function test_the_run_does_not_leave_the_php_time_limit_changed(): void {
        $original = ini_get('max_execution_time');

        try {
            // Batas kecil dan > 0: dinaikkan selama putaran lalu dipulihkan.
            ini_set('max_execution_time', '30');
            $this->runChecksVia('2026-01');
            $this->assertSame('30', ini_get('max_execution_time'));

            // 0 = tanpa batas: tidak disentuh.
            ini_set('max_execution_time', '0');
            $this->runChecksVia('2026-02');
            $this->assertSame('0', ini_get('max_execution_time'));
        } finally {
            ini_set('max_execution_time', (string) $original);
        }
    }

    public function test_the_page_has_its_own_breadcrumb_title(): void {
        $this->actingWith(['select'])->get(route('periodClose.index'))
            ->assertInertia(fn ($page) => $page->where('breadcrumbs.0.name', 'finances.periodClose.title'));
    }

    public function test_staleness_is_computed_once_per_page_load(): void {
        $this->runChecksVia();
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'exists') && str_contains($query->sql, '"journals"')) {
                $queries++;
            }
        });

        $this->actingWith(['select', 'close_period'])->get(route('periodClose.index'))->assertOk();

        // `hasLedgerActivitySince` memindai jurnal lewat paling banyak empat query EXISTS; sebelumnya dua kali (gerbang dan data putaran).
        $this->assertLessThanOrEqual(4, $queries);
        $this->assertGreaterThan(0, $queries);
    }

    public function test_the_run_route_uses_its_own_named_limiter(): void {
        $route = app('router')->getRoutes()->getByName('periodClose.runChecks');

        $this->assertContains('throttle:periodCloseRun', $route->gatherMiddleware());
        $this->assertNotNull(RateLimiter::limiter('periodCloseRun'));
        // Tidak berbagi hitungan dengan rute lain yang memakai `throttle:N,M` tanpa nama.
        $this->assertNotContains('throttle:20,1', $route->gatherMiddleware());
    }

    /* ------------------------------------------------------------------ 5.1: buka kembali */

    public function test_reopen_needs_the_permission_and_a_reason_and_steps_down_one_level(): void {
        $period = $this->period();
        $period->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();

        $this->actingWith(['select', 'close_period', 'hard_close_period'])->put(route('periodClose.reopen', $period), ['reason' => 'x'])->assertForbidden();
        $this->actingWith(['select', 'reopen_period'])->put(route('periodClose.reopen', $period), ['reason' => '  '])->assertSessionHasErrors('reason');
        $this->actingWith(['select', 'reopen_period'])->put(route('periodClose.reopen', $period), ['reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason');
        $this->assertSame('hard_closed', $this->period()->status);

        $this->actingWith(['select', 'reopen_period'])->put(route('periodClose.reopen', $period), ['reason' => 'Koreksi pajak'])->assertRedirect();
        $this->assertSame('soft_closed', $this->period()->status);
        $this->assertSame('Koreksi pajak', $this->period()->reopen_reason);

        $this->actingWith(['select', 'reopen_period'])->put(route('periodClose.reopen', $this->period()), ['reason' => 'Lanjut'])->assertRedirect();
        $this->assertSame('open', $this->period()->status);
        $this->assertSame(2, FiscalPeriodTransition::query()->count());
    }

    /* ------------------------------------------------------------------ 5.1: override warning */

    public function test_override_needs_the_permission_and_records_reason_and_actor(): void {
        $this->draftInvoice();
        $run     = $this->runChecksVia();
        $payload = ['run_id' => $run->id, 'check_key' => 'pending_documents', 'reason' => 'Draf akan dihapus'];

        $this->actingWith(['select', 'close_period'])->post(route('periodClose.override', $this->period()), $payload)->assertForbidden();
        $this->actingWith(['select', 'override_close_warning'], onlyCreator: true)->post(route('periodClose.override', $this->period()), $payload)->assertForbidden();
        $this->assertFalse((bool) $run->items()->where('check_key', 'pending_documents')->value('overridden'));

        $this->actingWith(['select', 'override_close_warning'])->post(route('periodClose.override', $this->period()), $payload)
            ->assertRedirect()
            ->assertSessionHas('success');

        $item = $run->items()->where('check_key', 'pending_documents')->firstOrFail();
        $this->assertTrue($item->overridden);
        $this->assertSame('Draf akan dihapus', $item->override_reason);
        $this->assertSame($this->user->id, $item->overridden_by_id);
        $this->assertSame('pass', $run->refresh()->status);
        $this->assertNotNull(Log::query()->where('action', 'close_warning_overridden')->first());

        $this->actingWith(['select'])->get(route('periodClose.index'))->assertInertia(fn ($page) => $page
            ->where('selected.run.items.1.overridden', true)
            ->where('selected.run.items.1.override_reason', 'Draf akan dihapus')
            ->where('selected.run.items.1.overridden_by', $this->user->name));
    }

    public function test_override_verifies_ids_and_reason_on_the_server(): void {
        $this->draftInvoice();
        $this->pendingPosting();
        $run   = $this->runChecksVia();
        $other = $this->runChecksVia('2026-02');

        $post = fn (array $data) => $this->actingWith(['select', 'override_close_warning'])->post(route('periodClose.override', $this->period()), $data);

        $post(['run_id' => $run->id, 'check_key' => 'posting_queue', 'reason' => 'x'])->assertSessionHasErrors('check_key');          // blocking gagal
        $post(['run_id' => $run->id, 'check_key' => 'tidak_ada', 'reason' => 'x'])->assertSessionHasErrors('check_key');               // kunci tidak dikenal
        $post(['run_id' => (string) Str::ulid(), 'check_key' => 'pending_documents', 'reason' => 'x'])->assertSessionHasErrors('run');  // putaran asal-asalan
        $post(['run_id' => $other->id, 'check_key' => 'pending_documents', 'reason' => 'x'])->assertSessionHasErrors('run');            // putaran periode lain
        $post(['run_id' => $run->id, 'check_key' => 'pending_documents', 'reason' => '   '])->assertSessionHasErrors('reason');
        $post(['run_id' => $run->id, 'check_key' => 'pending_documents', 'reason' => str_repeat('x', 1001)])->assertSessionHasErrors('reason');
        $post(['run_id' => $run->id, 'check_key' => 'PENDING; DROP', 'reason' => 'x'])->assertSessionHasErrors('check_key');
        $post(['check_key' => 'pending_documents', 'reason' => 'x'])->assertSessionHasErrors('run_id');
        $post(['run_id' => [$run->id], 'check_key' => 'pending_documents', 'reason' => 'x'])->assertSessionHasErrors('run_id');

        $this->assertSame(0, PeriodCloseRunItem::query()->where('overridden', true)->count());
    }

    public function test_override_is_refused_on_a_stale_run_and_on_a_hard_closed_period(): void {
        $this->draftInvoice();
        $run = $this->runChecksVia();
        $this->travel(2)->seconds();
        $this->postJournal('2026-01-20');

        $payload = ['run_id' => $run->id, 'check_key' => 'pending_documents', 'reason' => 'alasan'];
        $this->actingWith(['select', 'override_close_warning'])->post(route('periodClose.override', $this->period()), $payload)->assertSessionHasErrors('run');

        $this->travel(2)->seconds();
        $fresh = $this->runChecksVia();
        $this->period()->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $this->actingWith(['select', 'override_close_warning'])->post(route('periodClose.override', $this->period()), [...$payload, 'run_id' => $fresh->id])->assertSessionHasErrors('run');

        $this->assertSame(0, PeriodCloseRunItem::query()->where('overridden', true)->count());
    }

    /* ------------------------------------------------------------------ menu dan setting */

    public function test_unrelated_setting_is_untouched_by_the_page_actions(): void {
        $before = (bool) FinanceSetting::current()->enforce_fiscal_period;
        $this->runChecksVia();
        $this->actingWith(['select', 'close_period'])->put(route('periodClose.softClose', $this->period()))->assertRedirect();

        $this->assertSame($before, (bool) FinanceSetting::current()->enforce_fiscal_period);
    }

    public function test_legacy_unbalanced_sample_ids_follow_the_branch_rule_of_the_list(): void {
        $this->useUnaffiliatedUser();
        $branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->user->branches()->attach($branchA->id);
        $this->user->forceFill(['default_branch_id' => $branchA->id])->save();
        BranchScopeCache::forget();

        $own      = $this->postJournal('2026-01-10');
        $other    = $this->postJournal('2026-01-11');
        $noBranch = $this->postJournal('2026-01-12');
        DB::table('journals')->where('id', $own->id)->update(['branch_id' => $branchA->id]);
        DB::table('journals')->where('id', $other->id)->update(['branch_id' => $branchB->id]);
        DB::table('journals')->where('id', $noBranch->id)->update(['branch_id' => null]);

        $period = $this->period();
        $run    = PeriodCloseRun::forceCreate(['fiscal_period_id' => $period->id, 'started_at' => now()->subMinute(), 'finished_at' => now()->subSeconds(50), 'status' => 'fail', 'stale' => false]);
        PeriodCloseRunItem::forceCreate(['period_close_run_id' => $run->id, 'check_key' => 'legacy_unbalanced', 'severity' => 'blocking', 'status' => 'fail', 'message' => 'x', 'details' => ['count' => 3, 'sample_ids' => [(string) $own->id, (string) $other->id, (string) $noBranch->id]]]);

        $items = $this->actingWith(['select', 'close_period'])->withSession(['currentBranch' => $branchA->id])
            ->get(route('periodClose.index'))->viewData('page')['props']['selected']['run']['items'];

        $details = collect($items)->firstWhere('check_key', 'legacy_unbalanced')['details'];
        $this->assertSame(3, $details['count']);
        $this->assertSame([(string) $own->id, (string) $noBranch->id], $details['sample_ids']);
    }
}
