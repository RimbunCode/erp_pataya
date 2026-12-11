<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Events\Asset\AssetDepreciationDue;
use App\Events\Asset\AssetScrapped;
use App\Http\Controllers\Core\GlPostingStatusController;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Services\Asset\AssetValueAdjustmentService;
use App\Services\Finances\Closing\Checks\DepreciationPostedCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 11.2 (12 Desember 2026, disetujui pemilik produk): penyusutan aset dijurnal pada `schedule_date`
 * jadwalnya (bukan saat perintah `assets:post-depreciation` dijalankan); scrap dan penyesuaian nilai aset memakai tanggal
 * dokumennya. Periode tertutup menolak (hanya bila `finance_enforce_fiscal_period` aktif); perintah melewati jadwalnya
 * dengan pesan, tanpa baris antrean, sehingga diproses lagi setelah periode dibuka kembali.
 */
class AssetBookingDateTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FiscalPeriodService $periods;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->enableEnginePosting();

        $this->periods = app(FiscalPeriodService::class);
        foreach (array_unique([2026, now()->subDays(70)->year, now()->year]) as $year) {
            $this->periods->generateYear($year);
        }
    }

    private function periodOf(string $date): FiscalPeriod {
        return $this->periods->resolve($this->periods->bookingDate($date)) ?? $this->fail("Tidak ada periode untuk {$date}");
    }

    private function schedule($asset, string $date, float $amount = 500): AssetDepreciationSchedule {
        return AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => $date, 'depreciation_amount' => $amount]);
    }

    private function journalOf(object $document): Journal {
        return Journal::query()->where('source_type', $document::class)->where('source_id', $document->getKey())->firstOrFail();
    }

    public function test_depreciation_is_journaled_on_its_schedule_date_and_period(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $date               = now()->subDays(35)->toDateString();
        $schedule           = $this->schedule($asset, $date);

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $journal = $this->journalOf($schedule);
        $this->assertSame($date, $this->periods->businessDay($journal->transaction_date));
        $this->assertSame($this->periodOf($date)->id, $journal->fiscal_period_id, 'Jurnal masuk periode jadwal, bukan periode saat perintah dijalankan.');
        $this->assertPostingStatus($schedule, 'posted');
    }

    public function test_schedules_in_different_months_are_each_booked_on_their_own_day_in_schedule_order(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $november           = $this->schedule($asset, '2026-11-30');
        $december           = $this->schedule($asset, '2026-12-01');

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $this->assertSame('2026-11-30', $this->periods->businessDay($this->journalOf($november)->transaction_date));
        $this->assertSame('2026-12-01', $this->periods->businessDay($this->journalOf($december)->transaction_date));
        $this->assertNotSame($this->journalOf($november)->fiscal_period_id, $this->journalOf($december)->fiscal_period_id);
    }

    public function test_a_second_run_does_not_depreciate_the_same_schedule_twice(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $schedule           = $this->schedule($asset, now()->subDays(35)->toDateString());

        $this->artisan('assets:post-depreciation')->assertSuccessful();
        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $this->assertSame(1, Journal::query()->where('source_type', AssetDepreciationSchedule::class)->where('source_id', $schedule->id)->count());
        $this->assertSame(2, $this->ledgerOf($schedule)->count());
    }

    public function test_schedule_in_a_closed_period_is_skipped_with_a_message_then_posted_after_reopening(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $closedDate         = now()->subDays(35)->toDateString();
        $this->switchPeriodEnforcement();
        $period = $this->periodOf($closedDate);
        $period->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $closed = $this->schedule($asset, $closedDate);
        $open   = $this->schedule($asset, now()->subDay()->toDateString());

        Artisan::call('assets:post-depreciation');
        $output = Artisan::output();

        $this->assertStringContainsString('dilewati', $output);
        $this->assertStringContainsString($period->name, $output);
        $this->assertSame(0, GlPostingStatus::query()->where('referenceable_id', $closed->id)->count(), 'Jadwal yang dilewati tidak punya baris antrean.');
        $this->assertSame(0, $this->ledgerOf($closed)->count());
        $this->assertPostingStatus($open, 'posted');

        // Penutupan periode berikutnya tetap ditahan check selama jadwal itu belum diproses (konsisten dengan perintah).
        $this->assertSame('fail', (new DepreciationPostedCheck)->run($period)->status);

        $period->forceFill(['status' => FiscalPeriod::STATUS_OPEN])->save();
        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $this->assertPostingStatus($closed, 'posted');
        $this->assertSame($closedDate, $this->periods->businessDay($this->journalOf($closed)->transaction_date));
        $this->assertSame('pass', (new DepreciationPostedCheck)->run($period)->status);
    }

    public function test_soft_closed_period_is_skipped_because_the_command_runs_without_a_user(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $date               = now()->subDays(35)->toDateString();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $schedule = $this->schedule($asset, $date);

        Artisan::call('assets:post-depreciation');

        $this->assertStringContainsString('dilewati', Artisan::output());
        $this->assertSame(0, GlPostingStatus::query()->where('referenceable_id', $schedule->id)->count());
    }

    public function test_closed_period_does_not_block_depreciation_when_enforcement_is_off(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $date               = now()->subDays(35)->toDateString();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $schedule = $this->schedule($asset, $date);

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $this->assertPostingStatus($schedule, 'posted');
    }

    public function test_status_posting_retry_rebuilds_asset_events_on_their_document_dates(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        $date               = now()->subDays(35)->toDateString();
        $schedule           = $this->schedule($asset, $date);

        $controller = (new \ReflectionClass(GlPostingStatusController::class))->newInstanceWithoutConstructor();
        $method     = new \ReflectionMethod($controller, 'resolveRetryEvent');
        $status     = GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $schedule->id, 'status' => FormStatus::FAILED, 'retry_count' => 1]);

        $event = $method->invoke($controller, $status->load('referenceable'));

        $this->assertInstanceOf(AssetDepreciationDue::class, $event);
        $this->assertSame($date, $this->periods->businessDay($event->transactionDate));
        $this->assertSame((string) $this->user->id, $event->approvedById);
    }

    public function test_scrap_is_journaled_on_the_disposal_date_and_carries_the_user(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        Event::fake([AssetScrapped::class]);

        $asset->scrap();

        Event::assertDispatched(AssetScrapped::class, fn (AssetScrapped $event) => $event->approvedById === (string) $this->user->id
            && $this->periods->businessDay($event->transactionDate) === $asset->fresh()->disposal_date->toDateString());
    }

    public function test_scrap_in_a_hard_closed_period_is_rejected_before_any_effect(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        $this->switchPeriodEnforcement();
        $this->periodOf(now()->toDateString())->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();

        try {
            $asset->scrap();
            $this->fail('Scrap pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
        }

        $this->assertContains(FormStatus::ACTIVE, $asset->fresh()->status);
        $this->assertSame(0, GlPostingStatus::query()->count());
        $this->assertSame(0, Journal::query()->count());
    }

    private function approvedAdjustment(string $date): AssetValueAdjustment {
        $setup      = $this->makeAssetWithAccounts(['gross_purchase_amount' => 5000]);
        $difference = $this->makeAccount('7200', 'Selisih Revaluasi', 'income', 'credit', 'revaluation_gain');
        $this->enableEnginePosting(['asset_revaluation' => $difference]);

        return AssetValueAdjustment::factory()->create([
            'asset_id'              => $setup['asset']->id,
            'date'                  => $date,
            'current_asset_value'   => 5000,
            'new_asset_value'       => 6000,
            'difference_account_id' => $difference->id,
        ]);
    }

    public function test_value_adjustment_is_journaled_on_its_document_date_and_period(): void {
        $date       = now()->subDays(35)->toDateString();
        $adjustment = $this->approvedAdjustment($date);

        (new AssetValueAdjustmentService)->onApproved($adjustment);

        $journal = $this->journalOf($adjustment);
        $this->assertSame($date, $this->periods->businessDay($journal->transaction_date));
        $this->assertSame($this->periodOf($date)->id, $journal->fiscal_period_id);
    }

    public function test_value_adjustment_in_a_hard_closed_period_is_rejected_before_any_effect(): void {
        $date       = now()->subDays(35)->toDateString();
        $adjustment = $this->approvedAdjustment($date);
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $before = $adjustment->fresh()->status;

        try {
            (new AssetValueAdjustmentService)->onApproved($adjustment);
            $this->fail('Penyesuaian nilai pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
        }

        $this->assertSame($before, $adjustment->fresh()->status);
        $this->assertSame(0, GlPostingStatus::query()->count());
        $this->assertSame(0, Journal::query()->count());
    }
}
