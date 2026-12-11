<?php

namespace Tests\Feature\Finances\Closing;

use App\Models\Core\Log;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsForeignBankRevaluation;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 6.6: `FxRevaluationController` (halaman Revaluasi Kurs): izin `select`/`read`/`post` dari peran di
 * database, bentuk data pratinjau, rincian yang disembunyikan bagi pengguna berbatas cabang, posting dengan sidik jari,
 * dan pembalikan manual dengan alasan.
 */
class FxRevaluationControllerTest extends TestCase {
    use BuildsFinanceFixtures, BuildsForeignBankRevaluation, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, FxRevaluation::class]);
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));
        $this->setUpForeignBank();
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->postForeignBank('2026-01-05', '1000', '15500');
        $this->closingRateOn('2026-01-31', '15700');
    }

    /**
     * @param  list<string>  $permissions  izin FxRevaluation
     */
    private function actingWith(array $permissions, bool $onlyCreator = false): static {
        $this->revokeAllRoles($this->user);
        $this->grantModelPermissions($this->user, FxRevaluation::class, $permissions, $onlyCreator);
        $this->flushSession();

        return $this->withCookie('lang', 'en')->actingAs($this->user);
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $query = ''): array {
        return $this->get(route('fxRevaluations.index') . $query)->assertOk()->viewData('page')['props'];
    }

    public function test_the_page_needs_the_select_permission(): void {
        $this->actingWith([])->get(route('fxRevaluations.index'))->assertForbidden();
        $this->actingWith(['select'])->get(route('fxRevaluations.index'))->assertOk();
    }

    public function test_the_preview_needs_the_read_permission(): void {
        $this->actingWith(['select']);
        $props = $this->props('?period=' . $this->periodNamed('2026-01')->id);
        $this->assertNull($props['preview']);
        $this->assertFalse($props['canPreview']);

        $this->actingWith(['select', 'read']);
        $props = $this->props('?period=' . $this->periodNamed('2026-01')->id);
        $this->assertSame(['2026-01', '2026-01-31', '200000.00', 1, false], [$props['preview']['period']['name'], $props['preview']['as_of'], $props['preview']['total_gain'], $props['preview']['count'], $props['canPost']]);
        $this->assertSame('1110 - Bank USD', $props['preview']['positions'][0]['account']);
        $this->assertSame(64, \strlen($props['preview']['fingerprint']));
        $this->assertSame(['2026-01-31', 7, [], ['USD' => '2026-01-31']], [$props['preview']['positions'][0]['rate_date'], $props['preview']['rate_max_age_days'], (array) $props['preview']['stale_rates'], (array) $props['preview']['rate_dates']]);
    }

    public function test_the_preview_warns_when_an_earlier_closing_rate_is_used_for_the_period_end(): void {
        // Kurs akhir periode diganti kurs hari sebelumnya (akhir pekan tanpa kurs resmi): dipakai dan ditandai (U-6-28).
        DB::table('exchange_rates')->where('rate_type', 'closing')->update(['rate_date' => '2026-01-30']);

        $this->actingWith(['select', 'read']);
        $props = $this->props('?period=' . $this->periodNamed('2026-01')->id);

        $this->assertSame(['USD' => '2026-01-30'], (array) $props['preview']['stale_rates']);
        $this->assertSame('2026-01-30', $props['preview']['positions'][0]['rate_date']);
        $this->assertSame([], $props['preview']['missing_currencies']);
    }

    public function test_an_unknown_period_id_is_ignored_and_the_earliest_open_period_is_used(): void {
        $this->actingWith(['select', 'read']);

        $props = $this->props('?period=' . Str::ulid());

        $this->assertSame($this->periodNamed('2026-01')->id, $props['selectedId']);
        $this->assertSame($this->periodNamed('2026-01')->id, $this->props('?period[]=x')['selectedId']);
    }

    public function test_branch_limited_users_get_only_the_summary(): void {
        $this->actingWith(['select', 'read']);
        $this->user->branches()->detach();

        $preview = $this->props('?period=' . $this->periodNamed('2026-01')->id)['preview'];

        $this->assertFalse($preview['detail_visible']);
        $this->assertNull($preview['positions']);
        $this->assertSame([['kind' => 'cash_bank', 'currency' => 'USD', 'count' => 1, 'adjustment' => '200000.00']], $preview['summary']);
    }

    public function test_posting_needs_the_post_permission_and_the_matching_fingerprint(): void {
        $period = $this->periodNamed('2026-01');
        $this->actingWith(['select', 'read']);
        $fingerprint = $this->props('?period=' . $period->id)['preview']['fingerprint'];

        $this->actingWith(['select', 'read'])->post(route('fxRevaluations.post', $period->id), ['fingerprint' => $fingerprint])->assertForbidden();
        $this->actingWith(['select', 'read', 'post'], onlyCreator: true)->post(route('fxRevaluations.post', $period->id), ['fingerprint' => $fingerprint])->assertForbidden();
        $this->assertSame(0, FxRevaluation::query()->count());

        $this->actingWith(['select', 'read', 'post']);
        $this->post(route('fxRevaluations.post', $period->id), [])->assertSessionHasErrors('fingerprint');
        $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => 'bukan-sidik-jari'])->assertSessionHasErrors('fingerprint');
        $this->post(route('fxRevaluations.post', Str::ulid()), ['fingerprint' => $fingerprint])->assertNotFound();
        $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('revaluation');
        $this->assertSame(0, FxRevaluation::query()->count());

        $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => $fingerprint])->assertSessionHasNoErrors()->assertRedirect();

        $revaluation = FxRevaluation::query()->sole();
        $this->assertSame(['posted', $this->user->id, '200000.0000'], [$revaluation->status, $revaluation->created_by_id, $revaluation->total_gain]);
        $this->assertNotNull(Log::query()->where('action', 'fx_revaluation_posted')->first());

        // Posting kedua ditolak dengan pesan di kunci `revaluation`.
        $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => $fingerprint])->assertSessionHasErrors('revaluation');
        $this->assertSame(1, FxRevaluation::query()->count());

        $history = $this->props()['history'];
        $this->assertSame(['2026-01', 'posted'], [$history[0]['period'], $history[0]['status']]);
    }

    public function test_manual_reversal_needs_the_permission_and_a_reason(): void {
        $period = $this->periodNamed('2026-01');
        $this->actingWith(['select', 'read', 'post']);
        app(FxRevaluationService::class)->post($period, $this->user);
        $revaluation = FxRevaluation::query()->sole();

        $this->actingWith(['select', 'read'])->post(route('fxRevaluations.reverse', $revaluation->id), ['reason' => 'x'])->assertForbidden();

        $this->actingWith(['select', 'read', 'post']);
        $this->post(route('fxRevaluations.reverse', $revaluation->id), [])->assertSessionHasErrors('reason');
        $this->post(route('fxRevaluations.reverse', $revaluation->id), ['reason' => str_repeat('a', 1001)])->assertSessionHasErrors('reason');
        $this->post(route('fxRevaluations.reverse', Str::ulid()), ['reason' => 'x'])->assertNotFound();
        $this->assertSame('posted', $revaluation->fresh()->status);

        $this->post(route('fxRevaluations.reverse', $revaluation->id), ['reason' => 'koreksi kurs'])->assertSessionHasNoErrors();
        $this->assertSame('reversed', $revaluation->fresh()->status);
        $this->assertNotNull(Log::query()->where('action', 'fx_revaluation_reversed')->first());

        // Sudah dibalik: ditolak, bukan dibalik dua kali.
        $this->post(route('fxRevaluations.reverse', $revaluation->id), ['reason' => 'lagi'])->assertSessionHasErrors('reason');
        $this->assertSame(1, Journal::query()->whereNotNull('reverses_journal_id')->count());
    }
}
