<?php

namespace Tests\Feature\Finances\Closing;

use App\Models\Core\Log;
use App\Models\Core\MenuItem;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\YearEndClosing;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Closing\YearEndClosingService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Database\Seeders\DeskSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 8.5: `YearEndClosingController` (halaman Tutup Tahun): izin `select`/`read`/`close`/`reopen` dari
 * peran di database, bentuk data pratinjau, angka yang disembunyikan bagi pengguna berbatas cabang, penutupan dengan
 * sidik jari, dan pembukaan kembali dengan alasan.
 */
class YearEndClosingControllerTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $cash;
    private Account $revenue;
    private Account $expense;
    private Account $retained;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, PostingProfile::class, YearEndClosing::class]);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));

        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4000', 'Pendapatan', 'income', 'credit');
        $this->expense  = $this->makeAccount('5000', 'Beban', 'expense', 'debit');
        $this->retained = $this->makeAccount('3100', 'Laba Ditahan', 'equity', 'credit');
        $this->enableEnginePosting(['retained_earnings' => $this->retained]);
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->switchPeriodEnforcement(true);

        $this->book('2026-03-15', $this->cash, $this->revenue, '1500');
        $this->book('2026-06-01', $this->expense, $this->cash, '400');
    }

    private function book(string $date, Account $debit, Account $credit, string $amount): void {
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse($date . ' 12:00:00', 'UTC'),
            [new JournalLineDraft($debit->id, debit: $amount), new JournalLineDraft($credit->id, credit: $amount)],
        ));
    }

    private function year(): FiscalYear {
        return FiscalYear::query()->where('name', '2026')->firstOrFail();
    }

    /** Semua periode soft close dan putaran pemeriksaan segar pada periode terakhir. */
    private function makeClosable(): void {
        $this->setCloseSequential(false);
        foreach ($this->year()->periods as $period) {
            $this->softClosePeriodForTest($period);
        }
        $this->setCloseSequential(true);
        $this->givePassingCheckRun($this->year()->periods()->reorder('end_date', 'desc')->firstOrFail());
    }

    /**
     * @param  list<string>  $permissions  izin YearEndClosing
     */
    private function actingWith(array $permissions, bool $onlyCreator = false): static {
        $this->revokeAllRoles($this->user);
        $this->grantModelPermissions($this->user, YearEndClosing::class, $permissions, $onlyCreator);
        $this->flushSession();

        return $this->withCookie('lang', 'en')->actingAs($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $query = ''): array {
        return $this->get(route('yearEndClosings.index') . $query)->assertOk()->viewData('page')['props'];
    }

    private function fingerprint(): string {
        return app(YearEndClosingService::class)->preview($this->year())->fingerprint();
    }

    public function test_the_page_needs_the_select_permission(): void {
        $this->actingWith([])->get(route('yearEndClosings.index'))->assertForbidden();
        $this->actingWith(['select'])->get(route('yearEndClosings.index'))->assertOk();
    }

    public function test_the_preview_needs_the_read_permission(): void {
        $this->actingWith(['select']);
        $props = $this->props();
        $this->assertNull($props['preview']);
        $this->assertFalse($props['canPreview']);

        $this->actingWith(['select', 'read']);
        $props   = $this->props('?year=' . $this->year()->id);
        $preview = $props['preview'];
        $this->assertSame(['2026', '2026-12-31', '1100.00', 2, false, true], [$preview['year']['name'], $preview['closing_date'], $preview['net_profit'], $preview['account_count'], $props['canClose'], $preview['detail_visible']]);
        $this->assertSame('4000 - Pendapatan', $preview['rows'][0]['account']);
        $this->assertSame('3100 - Laba Ditahan', $preview['retained_account']);
        $this->assertNull($preview['fingerprint'], 'Sidik jari hanya bagi yang dapat menutup.');
        $this->assertContains('period_open', array_column($preview['blockers'], 'code'));
        $this->assertStringContainsString('still open', collect($preview['blockers'])->firstWhere('code', 'period_open')['message']);
        $this->assertCount(12, $preview['periods']);
    }

    public function test_only_closers_get_the_fingerprint(): void {
        $this->actingWith(['select', 'read', 'close']);

        $props = $this->props('?year=' . $this->year()->id);

        $this->assertSame(64, \strlen($props['preview']['fingerprint']));
        $this->assertTrue($props['canClose']);
        $this->assertFalse($props['canReopen']);
    }

    public function test_an_unknown_year_id_is_ignored_and_the_earliest_open_year_is_used(): void {
        $this->actingWith(['select', 'read']);

        $this->assertSame($this->year()->id, $this->props('?year=' . Str::ulid())['selectedId']);
        $this->assertSame($this->year()->id, $this->props('?year[]=x')['selectedId']);
    }

    public function test_branch_limited_users_get_no_amounts_and_no_actions(): void {
        $this->actingWith(['select', 'read', 'close', 'reopen']);
        $this->user->branches()->detach();

        $props   = $this->props('?year=' . $this->year()->id);
        $preview = $props['preview'];

        $this->assertFalse($preview['detail_visible']);
        $this->assertNull($preview['rows']);
        $this->assertNull($preview['net_profit']);
        $this->assertNull($preview['fingerprint']);
        $this->assertSame([false, false], [$props['canClose'], $props['canReopen']]);
        $this->assertNull($preview['account_count'], 'Jumlah akun mencakup semua cabang.');
        $this->assertNull($preview['retained_account'], 'Nomor akun laba ditahan mencakup semua cabang.');

        $this->post(route('yearEndClosings.close', $this->year()->id), ['fingerprint' => str_repeat('a', 64)])->assertForbidden();
        $this->post(route('yearEndClosings.reopen', $this->year()->id), ['reason' => 'x'])->assertForbidden();
    }

    public function test_branch_limited_users_do_not_receive_account_numbers_in_blockers(): void {
        $this->actingWith(['select', 'read', 'close', 'reopen']);
        $this->makeClosable();
        $this->expense->forceFill(['is_disabled' => true])->save();

        $unrestricted = collect($this->props('?year=' . $this->year()->id)['preview']['blockers'])->firstWhere('code', 'accounts_unavailable');
        $this->assertStringContainsString('5000', $unrestricted['message']);

        $this->user->branches()->detach();
        BranchScopeCache::forget();
        $limited = collect($this->props('?year=' . $this->year()->id)['preview']['blockers'])->firstWhere('code', 'accounts_unavailable');

        $this->assertNotNull($limited);
        $this->assertStringNotContainsString('5000', $limited['message']);
        $this->assertNotSame($unrestricted['message'], $limited['message']);
    }

    public function test_the_preview_page_is_rate_limited_per_user(): void {
        $route = Route::getRoutes()->getByName('yearEndClosings.index');

        $this->assertContains('throttle:yearEndClosingPreview', $route->gatherMiddleware());
        $limit = RateLimiter::limiter('yearEndClosingPreview')(Request::create('/yearEndClosings'));
        $this->assertSame(30, $limit->maxAttempts);
    }

    public function test_closing_needs_the_close_permission_and_a_valid_fingerprint(): void {
        $this->makeClosable();
        $year        = $this->year();
        $fingerprint = $this->fingerprint();

        $this->actingWith(['select', 'read'])->post(route('yearEndClosings.close', $year->id), ['fingerprint' => $fingerprint])->assertForbidden();
        $this->actingWith(['select', 'read', 'close'], onlyCreator: true)->post(route('yearEndClosings.close', $year->id), ['fingerprint' => $fingerprint])->assertForbidden();
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);

        $this->actingWith(['select', 'read', 'close']);
        $this->post(route('yearEndClosings.close', $year->id), [])->assertSessionHasErrors('fingerprint');
        $this->post(route('yearEndClosings.close', $year->id), ['fingerprint' => 'bukan-sidik-jari'])->assertSessionHasErrors('fingerprint');
        $this->post(route('yearEndClosings.close', Str::ulid()), ['fingerprint' => $fingerprint])->assertNotFound();
        $this->post(route('yearEndClosings.close', $year->id), ['fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('closing');
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
    }

    public function test_closing_refuses_with_a_readable_message_when_a_prerequisite_is_unmet(): void {
        $this->actingWith(['select', 'read', 'close']);

        $response = $this->post(route('yearEndClosings.close', $this->year()->id), ['fingerprint' => $this->fingerprint()]);

        $response->assertSessionHasErrors('closing');
        $this->assertStringContainsString('still open', session('errors')->first('closing'));
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count());
    }

    public function test_closing_and_reopening_through_the_page(): void {
        $this->makeClosable();
        $year = $this->year();

        $this->actingWith(['select', 'read', 'close', 'reopen']);
        $this->post(route('yearEndClosings.close', $year->id), ['fingerprint' => $this->fingerprint()])->assertSessionHasNoErrors()->assertRedirect();

        $closed = $this->year();
        $this->assertSame([FiscalYear::STATUS_CLOSED, $this->user->id], [$closed->status, $closed->closed_by_id]);
        $this->assertNotNull($closed->closing_journal_id);
        $this->assertNotNull(Log::query()->where('action', 'year_end_closed')->first());

        $props = $this->props('?year=' . $year->id);
        $this->assertTrue($props['preview']['already_closed']);
        $this->assertSame(['2026', $this->user->name], [$props['history'][0]['name'], $props['history'][0]['closed_by']]);
        $this->assertSame(Journal::query()->whereKey($closed->closing_journal_id)->value('code'), $props['history'][0]['journal']);

        // Penutupan kedua idempoten: tidak ada jurnal baru.
        $this->post(route('yearEndClosings.close', $year->id), ['fingerprint' => str_repeat('b', 64)])->assertSessionHasNoErrors();
        $this->assertSame(1, Journal::query()->where('is_closing', true)->whereNull('reverses_journal_id')->count());

        $this->post(route('yearEndClosings.reopen', $year->id), [])->assertSessionHasErrors('reason');
        $this->post(route('yearEndClosings.reopen', $year->id), ['reason' => str_repeat('a', 1001)])->assertSessionHasErrors('reason');
        $this->post(route('yearEndClosings.reopen', Str::ulid()), ['reason' => 'x'])->assertNotFound();
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);

        $this->post(route('yearEndClosings.reopen', $year->id), ['reason' => 'koreksi biaya'])->assertSessionHasNoErrors();
        $this->assertSame(FiscalYear::STATUS_OPEN, $this->year()->status);
        $this->assertNotNull(Log::query()->where('action', 'year_end_reopened')->first());
        $this->assertSame([], $this->props('?year=' . $year->id)['history']);
    }

    public function test_reopening_needs_the_reopen_permission(): void {
        $this->makeClosable();
        $this->actingWith(['select', 'read', 'close']);
        app(YearEndClosingService::class)->close($this->year(), $this->user);

        $this->post(route('yearEndClosings.reopen', $this->year()->id), ['reason' => 'x'])->assertForbidden();
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);
    }

    public function test_the_desk_seeder_registers_the_page_once_in_the_accounting_group(): void {
        (new DeskSeeder)->run();
        (new DeskSeeder)->run();

        $items = MenuItem::where('route_name', 'yearEndClosings.*')->get();
        $this->assertCount(1, $items);
        $this->assertSame(YearEndClosing::class, $items->first()->model);
        $this->assertSame(['finances'], $items->first()->desks()->pluck('domain')->map(fn ($domain): string => $domain->value)->all());
        $this->assertNotNull($items->first()->parent_id);
    }
}
