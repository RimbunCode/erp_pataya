<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\GlPostingStatus;
use App\Services\Asset\AssetServiceService;
use App\Services\Asset\Depreciation\DepreciationScheduleGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hitung ulang jadwal penyusutan yang belum diposting (keputusan pemilik produk 26 Desember 2026, no. 23 dan 29). */
class AssetDepreciationRecalculationTest extends TestCase {
    use RefreshDatabase;

    private function asset(array $attributes = []): Asset {
        $asset = Asset::factory()->create([
            'status'                           => [FormStatus::ACTIVE],
            'calculate_depreciation'           => true,
            'is_depreciable'                   => true,
            'depreciation_method'              => 'straight_line',
            'total_number_of_depreciations'    => 12,
            'frequency_of_depreciation'        => 1,
            'gross_purchase_amount'            => 12000,
            'additional_asset_cost'            => 0,
            'expected_value_after_useful_life' => 0,
            'depreciation_start_date'          => '2026-01-01',
            'daily_prorata_based'              => false,
            ...$attributes,
        ]);
        app(DepreciationScheduleGenerator::class)->generate($asset);

        return $asset;
    }

    private function markPosted(Asset $asset, int $count): void {
        foreach ($asset->depreciationSchedules()->orderBy('schedule_date')->limit($count)->get() as $row) {
            GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $row->id, 'status' => FormStatus::POSTED->value]);
        }
    }

    private function amounts(Asset $asset): array {
        return $asset->depreciationSchedules()->orderBy('schedule_date')->pluck('depreciation_amount')->map(fn ($v) => (float) $v)->all();
    }

    private function recalculate(Asset $asset, array $attributes): void {
        $asset->update($attributes);
        app(DepreciationScheduleGenerator::class)->recalculate($asset->fresh());
    }

    public function test_a_new_value_spreads_over_the_unposted_rows_and_back(): void {
        $asset = $this->asset();
        $this->markPosted($asset, 3);
        $ids = $asset->depreciationSchedules()->orderBy('schedule_date')->pluck('id')->all();

        $this->recalculate($asset, ['gross_purchase_amount' => 21000]);
        $this->assertSame([...array_fill(0, 3, 1000.0), ...array_fill(0, 9, 2000.0)], $this->amounts($asset));
        $this->assertSame($ids, $asset->depreciationSchedules()->orderBy('schedule_date')->pluck('id')->all());
        $this->assertEqualsWithDelta(21000, (float) $asset->depreciationSchedules()->max('accumulated_depreciation_amount'), 0.01);

        $this->recalculate($asset, ['gross_purchase_amount' => 12000]);
        $this->assertSame(array_fill(0, 12, 1000.0), $this->amounts($asset));
    }

    public function test_completing_a_capitalized_repair_recalculates_the_schedule(): void {
        $asset = $this->asset();
        $this->markPosted($asset, 3);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::COMPLETED], 'capitalize_repair_cost' => true, 'increase_in_asset_life' => 3]);
        AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id, 'quantity' => 1, 'valuation_rate' => 3000, 'total_value' => 3000]);
        AssetServiceActivity::withoutEvents(fn () => AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::COMPLETED]));

        app(AssetServiceService::class)->complete($service);

        $this->assertSame(array_fill(0, 15, 1000.0), $this->amounts($asset));
    }

    public function test_longer_life_appends_rows(): void {
        $asset = $this->asset();
        $this->markPosted($asset, 3);

        $this->recalculate($asset, ['additional_asset_cost' => 3000, 'increase_in_asset_life' => 3]);

        $this->assertSame([...array_fill(0, 3, 1000.0), ...array_fill(0, 12, 1000.0)], $this->amounts($asset));
        $this->assertSame('2027-04-01', $asset->depreciationSchedules()->orderByDesc('schedule_date')->first()->schedule_date->toDateString());
    }

    public function test_value_below_the_salvage_value_gives_zero_rows(): void {
        $asset = $this->asset(['expected_value_after_useful_life' => 2000]);
        $this->markPosted($asset, 3);

        $this->recalculate($asset, ['gross_purchase_amount' => 3000]);

        $this->assertSame(array_fill(0, 9, 0.0), \array_slice($this->amounts($asset), 3));
    }

    public function test_double_declining_uses_the_book_value_and_the_total_life(): void {
        $asset = $this->asset(['depreciation_method' => 'double_declining_balance']);
        $this->markPosted($asset, 1);

        $this->recalculate($asset, ['gross_purchase_amount' => 24000]);

        // Nilai buku 24000 - 2000 = 22000; tarif 2/12.
        $this->assertSame(3666.67, $this->amounts($asset)[1]);
    }

    public function test_the_last_row_takes_the_rounding_and_the_double_declining_remainder(): void {
        foreach (['straight_line', 'double_declining_balance'] as $method) {
            foreach ([0, 1] as $posted) {
                $asset = $this->asset(['depreciation_method' => $method]);
                $this->markPosted($asset, $posted);

                $this->recalculate($asset, ['gross_purchase_amount' => 10000]);

                $this->assertEqualsWithDelta(10000, array_sum($this->amounts($asset)), 0.001, "{$method}, {$posted} posted");
            }
        }
    }

    public function test_manual_amounts_are_kept_and_scrapped_assets_are_left_alone(): void {
        $manual = $this->asset(['depreciation_method' => 'manual']);
        $manual->depreciationSchedules()->orderBy('schedule_date')->first()->update(['depreciation_amount' => 500]);
        $this->recalculate($manual, ['increase_in_asset_life' => 2]);
        $this->assertSame([500.0, ...array_fill(0, 13, 0.0)], $this->amounts($manual));

        $scrapped = $this->asset();
        $this->recalculate($scrapped, ['status' => [FormStatus::SCRAPPED], 'gross_purchase_amount' => 24000]);
        $this->assertSame(array_fill(0, 12, 1000.0), $this->amounts($scrapped));
    }
}
