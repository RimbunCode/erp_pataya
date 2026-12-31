<?php

namespace Tests\Feature\Finances\Ledger;

use App\Console\Commands\Asset\PostAssetDepreciationCommand;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
 * dokumennya. Periode tertutup menolak (hanya bila `finance_enforce_fiscal_period` aktif); jadwal penyusutan pada periode
 * tertutup dikejar (catch-up) ke awal periode terbuka pertama dengan penanda pada keterangan jurnal, dan dilewati dengan
 * peringatan hanya bila tidak ada periode terbuka sesudahnya.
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

    /** Urutan id jadwal pada saat event penyusutan terkirim (urutan pemrosesan yang sebenarnya, bukan urutan kunci ULID). */
    private function recordDueOrder(): Collection {
        $order = new Collection;
        Event::listen(AssetDepreciationDue::class, function (AssetDepreciationDue $event) use ($order) {
            $order->push($event->schedule->id);
        });

        return $order;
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

    public function test_schedule_in_a_closed_period_is_caught_up_to_the_first_open_period_with_a_marker(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $closedDate         = now()->subDays(35)->toDateString();
        $this->switchPeriodEnforcement();
        $period = $this->periodOf($closedDate);
        $period->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $next     = FiscalPeriod::query()->where('start_date', '>', $period->start_date)->orderBy('start_date')->firstOrFail();
        $closed   = $this->schedule($asset, $closedDate);
        $original = $closed->fresh()->schedule_date->toDateString();

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $journal = $this->journalOf($closed);
        $this->assertPostingStatus($closed, 'posted');
        $this->assertSame($next->start_date->toDateString(), $this->periods->businessDay($journal->transaction_date), 'Dibukukan pada awal periode terbuka pertama berikutnya.');
        $this->assertSame($next->id, $journal->fiscal_period_id);
        $this->assertStringContainsString('catch-up', (string) $journal->description);
        $this->assertStringContainsString($original, (string) $journal->description);
        $this->assertSame($original, $closed->fresh()->schedule_date->toDateString(), 'schedule_date tetap asli.');
        $this->assertSame('pass', (new DepreciationPostedCheck)->run($period)->status, 'Jadwal yang sudah dikejar dihitung terposting.');

        // Idempoten: jalan kedua tidak menyusutkan lagi.
        $this->artisan('assets:post-depreciation')->assertSuccessful();
        $this->assertSame(1, Journal::query()->where('source_type', AssetDepreciationSchedule::class)->where('source_id', $closed->id)->count());
    }

    public function test_closed_january_and_open_february_schedules_of_one_asset_are_processed_oldest_first(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $this->switchPeriodEnforcement();
        $this->periodOf('2026-01-15')->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $february = $this->schedule($asset, '2026-02-10');
        $january  = $this->schedule($asset, '2026-01-15');
        $order    = $this->recordDueOrder();

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $this->assertSame('2026-02-01', $this->periods->businessDay($this->journalOf($january)->transaction_date));
        $this->assertSame('2026-02-10', $this->periods->businessDay($this->journalOf($february)->transaction_date));
        $this->assertSame([$january->id, $february->id], $order->all(), 'Jadwal lebih lama diposting lebih dulu.');
        $this->assertPostingStatus($january, 'posted');
        $this->assertPostingStatus($february, 'posted');
    }

    public function test_soft_closed_period_is_caught_up_because_the_command_runs_without_a_user(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $this->switchPeriodEnforcement();
        $this->periodOf('2026-03-10')->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $schedule = $this->schedule($asset, '2026-03-10');

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $journal = $this->journalOf($schedule);
        $this->assertSame('2026-04-01', $this->periods->businessDay($journal->transaction_date));
        $this->assertStringContainsString(__('asset/depreciationCatchUp.reasons.soft_closed'), (string) $journal->description);
        $this->assertStringContainsString($asset->code, (string) $journal->description, 'Penanda memuat kode aset.');
    }

    public function test_schedule_without_any_period_is_caught_up_to_the_first_open_period(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $this->switchPeriodEnforcement();
        $first    = FiscalPeriod::query()->orderBy('start_date')->firstOrFail();
        $schedule = $this->schedule($asset, '2001-05-05');

        $this->artisan('assets:post-depreciation')->assertSuccessful();

        $this->assertSame($first->start_date->toDateString(), $this->periods->businessDay($this->journalOf($schedule)->transaction_date));
        $this->assertSame('2001-05-05', $schedule->fresh()->schedule_date->toDateString());
        $this->assertStringContainsString(__('asset/depreciationCatchUp.reasons.no_period'), (string) $this->journalOf($schedule)->description);
    }

    public function test_remaining_schedules_of_an_asset_are_skipped_after_one_of_its_schedules_fails_but_other_assets_continue(): void {
        ['asset' => $assetA] = $this->makeAssetWithAccounts();
        ['asset' => $assetB] = $this->makeAssetWithAccounts();
        $a1                  = $this->schedule($assetA, '2026-02-10');
        $a2                  = $this->schedule($assetA, '2026-03-10');
        $b1                  = $this->schedule($assetB, '2026-02-10');
        $order               = $this->recordDueOrder();
        Event::listen(AssetDepreciationDue::class, function (AssetDepreciationDue $event) use ($a1) {
            if ($event->schedule->id === $a1->id) {
                throw new \RuntimeException('gagal sengaja');
            }
        });

        Artisan::call('assets:post-depreciation');

        $this->assertSame(1, GlPostingStatus::query()->where('referenceable_id', $a1->id)->where('status', FormStatus::FAILED->value)->count());
        $this->assertSame(0, GlPostingStatus::query()->where('referenceable_id', $a2->id)->count(), 'Jadwal berikutnya aset yang gagal tidak diproses pada run ini.');
        $this->assertFalse($order->contains($a2->id), 'Jadwal berikutnya tidak dikirim, jadi tidak melompati yang gagal.');
        $this->assertPostingStatus($b1, 'posted');
    }

    public function test_schedule_is_skipped_with_a_warning_when_no_open_period_follows(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $this->switchPeriodEnforcement();
        FiscalPeriod::query()->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);
        $schedule = $this->schedule($asset, now()->subDays(35)->toDateString());

        Artisan::call('assets:post-depreciation');

        $this->assertStringContainsString('dilewati', Artisan::output());
        $this->assertSame(0, GlPostingStatus::query()->where('referenceable_id', $schedule->id)->count(), 'Tanpa baris antrean.');
        $this->assertSame(0, $this->ledgerOf($schedule)->count());

        FiscalPeriod::query()->update(['status' => FiscalPeriod::STATUS_OPEN]);
        $this->artisan('assets:post-depreciation')->assertSuccessful();
        $this->assertPostingStatus($schedule, 'posted');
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

    public function test_status_posting_retry_of_a_caught_up_schedule_keeps_the_catch_up_marker(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $this->switchPeriodEnforcement();
        $this->periodOf('2026-01-15')->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $schedule = $this->schedule($asset, '2026-01-15');

        $controller = (new \ReflectionClass(GlPostingStatusController::class))->newInstanceWithoutConstructor();
        $method     = new \ReflectionMethod($controller, 'resolveRetryEvent');
        $status     = GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $schedule->id, 'status' => FormStatus::FAILED, 'retry_count' => 1]);

        $event = $method->invoke($controller, $status->load('referenceable'));

        $this->assertSame('2026-02-01', $this->periods->businessDay($event->transactionDate));
        $this->assertStringContainsString('catch-up', (string) $event->description);
        $this->assertStringContainsString('2026-01-15', (string) $event->description);
        $this->assertStringContainsString('hard closed', (string) $event->description);
    }

    public function test_more_due_schedules_than_one_chunk_are_all_processed_oldest_first_per_asset(): void {
        $assetIds = [];
        for ($i = 0; $i < 5; $i++) {
            ['asset' => $asset] = $this->makeAssetWithAccounts();
            // Jadwal yang lebih baru dibuat lebih dulu: urutan `id` berlawanan dengan urutan tanggal.
            $this->schedule($asset, '2026-03-10');
            $this->schedule($asset, '2026-02-10');
            $assetIds[] = $asset->id;
        }
        PostAssetDepreciationCommand::$assetChunkSize = 2;
        $order                                        = $this->recordDueOrder();

        try {
            $this->artisan('assets:post-depreciation')->assertSuccessful();
        } finally {
            PostAssetDepreciationCommand::$assetChunkSize = 100;
        }

        $this->assertSame(10, GlPostingStatus::query()->where('referenceable_type', AssetDepreciationSchedule::class)->where('status', 'posted')->count());
        foreach ($assetIds as $assetId) {
            $rows = AssetDepreciationSchedule::query()->where('asset_id', $assetId)->orderBy('schedule_date')->get();
            $this->assertLessThan($order->search($rows[1]->id), $order->search($rows[0]->id), 'Jadwal lebih lama diposting lebih dulu.');
        }
    }

    public function test_scrap_uses_the_company_timezone_day_not_the_utc_day(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        // 20.00 UTC = 03.00 WIB hari berikutnya: hari perusahaan sudah berganti, hari UTC belum.
        Carbon::setTestNow('2026-12-12 20:00:00');
        $this->assertSame('Asia/Jakarta', $this->periods->companyTimezone());

        try {
            $asset->scrap();

            $this->assertSame('2026-12-13', $asset->fresh()->disposal_date->toDateString());
            $this->assertSame('2026-12-13', $this->periods->businessDay($this->journalOf($asset)->transaction_date));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_scrap_in_a_hard_closed_period_is_rejected_before_any_effect(): void {
        // Tengah tahun: tahun UTC sama dengan tahun hari kerja perusahaan. Tahun depan belum dibuat `setUp`.
        $this->travelTo(now()->setDate(now()->year + 1, 6, 15)->setTime(5, 0));
        $this->periods->generateYear(now()->year);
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
