<?php

namespace Tests\Feature\Finances\Closing;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\User\User;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsForeignBankRevaluation;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 6.3: perintah terjadwal `finance:auto-reverse-revaluations`.
 */
class AutoReverseRevaluationsCommandTest extends TestCase {
    use BuildsFinanceFixtures, BuildsForeignBankRevaluation, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FxRevaluation $revaluation;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, FxRevaluation::class]);
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));
        $this->setUpForeignBank();
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->postForeignBank('2026-01-05', '1000', '15500');
        $this->closingRateOn('2026-01-31', '15700');
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['post']);
        $this->revaluation = app(FxRevaluationService::class)->post($this->periodNamed('2026-01'), $this->user);
    }

    public function test_it_is_scheduled_daily(): void {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'finance:auto-reverse-revaluations'));

        $this->assertCount(1, $events);
        $this->assertSame('30 0 * * *', $events->first()->expression);
    }

    public function test_nothing_is_reversed_before_the_reversal_date(): void {
        $this->artisan('finance:auto-reverse-revaluations')->assertSuccessful();

        $this->assertSame('posted', $this->revaluation->fresh()->status);
    }

    public function test_it_reverses_on_the_first_day_of_the_next_period_and_is_idempotent(): void {
        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));

        $this->artisan('finance:auto-reverse-revaluations')->assertSuccessful();
        $this->artisan('finance:auto-reverse-revaluations')->assertSuccessful();

        $this->revaluation->refresh();
        $this->assertSame('reversed', $this->revaluation->status);
        $this->assertSame(1, Journal::query()->whereNotNull('reverses_journal_id')->count());
        $this->assertSame('2026-02-01', $this->revaluation->reversalJournal->transaction_date->setTimezone('UTC')->toDateString());
    }

    public function test_it_exits_non_zero_and_leaves_the_revaluation_when_the_target_period_is_not_open(): void {
        $this->softClosePeriodForTest($this->periodNamed('2026-02'));
        $this->travelTo(CarbonImmutable::parse('2026-02-02 03:00:00', 'UTC'));

        $this->artisan('finance:auto-reverse-revaluations')->assertFailed();

        $this->assertSame('posted', $this->revaluation->fresh()->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());
        $this->assertInstanceOf(User::class, $this->user);
    }
}
