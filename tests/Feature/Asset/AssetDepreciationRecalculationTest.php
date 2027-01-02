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

    /** Baris bernilai 0 tidak disimpan lagi (AST-29, 1 Januari 2027); sebelumnya 9 baris bernilai 0. */
    public function test_value_below_the_salvage_value_drops_the_unposted_rows(): void {
        $asset = $this->asset(['expected_value_after_useful_life' => 2000]);
        $this->markPosted($asset, 3);

        $this->recalculate($asset, ['gross_purchase_amount' => 3000]);

        $this->assertSame(array_fill(0, 3, 833.33), $this->amounts($asset));
        $this->assertSame(3, $asset->depreciationSchedules()->withTrashed()->count());
        $this->assertTrue($asset->fresh()->is_fully_depreciated);
        $this->assertContains(FormStatus::FULLY_DEPRECIATED, $asset->fresh()->status);
    }

    public function test_a_higher_value_brings_back_only_periods_that_have_not_passed(): void {
        $this->travelTo('2026-03-15');
        $asset = $this->asset(['expected_value_after_useful_life' => 2000]);
        $this->markPosted($asset, 2);
        $this->recalculate($asset, ['gross_purchase_amount' => 3000]);
        $this->assertSame([833.33, 833.33], $this->amounts($asset));

        // Dua bulan kemudian nilainya naik: April dan Mei sudah lewat, delapan periode tersisa.
        $this->travelTo('2026-05-15');
        $this->recalculate($asset->fresh(), ['gross_purchase_amount' => 11000]);

        $this->assertCount(10, $this->amounts($asset));
        // 11000 - nilai sisa 2000 = 9000 tersusutkan seluruhnya.
        $this->assertEqualsWithDelta(9000, array_sum($this->amounts($asset)), 0.001);
        $this->assertSame('2026-06-01', $asset->depreciationSchedules()->orderBy('schedule_date')->skip(2)->first()->schedule_date->toDateString());
        $this->assertFalse($asset->fresh()->is_fully_depreciated);
        $this->assertNotContains(FormStatus::FULLY_DEPRECIATED, $asset->fresh()->status);
    }

    public function test_recalculating_again_after_a_gap_adds_no_duplicate_periods(): void {
        $this->travelTo('2026-03-15');
        $asset = $this->asset(['expected_value_after_useful_life' => 2000]);
        $this->markPosted($asset, 2);
        $this->recalculate($asset, ['gross_purchase_amount' => 3000]);
        $this->travelTo('2026-05-15');
        $this->recalculate($asset->fresh(), ['gross_purchase_amount' => 11000]);

        $this->recalculate($asset->fresh(), ['gross_purchase_amount' => 13000]);

        $dates = $asset->depreciationSchedules()->pluck('schedule_date')->map(fn ($date) => $date->toDateString());
        $this->assertCount(10, $dates);
        $this->assertCount(10, $dates->unique());
        $this->assertEqualsWithDelta(11000, array_sum($this->amounts($asset)), 0.001);
    }

    public function test_nothing_to_depreciate_creates_no_rows(): void {
        $asset = $this->asset(['expected_value_after_useful_life' => 12000]);

        $this->assertSame([], $this->amounts($asset));
        $this->assertTrue($asset->fresh()->is_fully_depreciated);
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
        // Nominal manual diisi: tanpa itu tidak ada baris yang dibuat (baris 0, 1 Januari 2027).
        $manual = $this->asset(['depreciation_method' => 'manual', 'manual_depreciation_amount' => 100]);
        $manual->depreciationSchedules()->orderBy('schedule_date')->first()->update(['depreciation_amount' => 500]);
        $this->recalculate($manual, ['increase_in_asset_life' => 2]);
        $this->assertSame([500.0, ...array_fill(0, 11, 100.0)], $this->amounts($manual));

        $scrapped = $this->asset();
        $this->recalculate($scrapped, ['status' => [FormStatus::SCRAPPED], 'gross_purchase_amount' => 24000]);
        $this->assertSame(array_fill(0, 12, 1000.0), $this->amounts($scrapped));
    }

    public function test_manual_amounts_never_exceed_the_depreciable_rest_and_come_back(): void {
        $asset = $this->asset(['depreciation_method' => 'manual', 'manual_depreciation_amount' => 1000]);

        $this->recalculate($asset, ['gross_purchase_amount' => 2500]);
        $this->assertSame([1000.0, 1000.0, 500.0], $this->amounts($asset));

        $this->recalculate($asset, ['gross_purchase_amount' => 12000]);
        $this->assertSame(1000.0, $this->amounts($asset)[2]);
    }

    /** Jadwal aset yang belum disetujui dibuat saat disetujui; hitung ulang sebelum itu akan menggandakannya. */
    public function test_an_unapproved_asset_gets_no_rows_from_a_recalculation(): void {
        $asset = $this->asset();
        $asset->depreciationSchedules()->forceDelete();

        $this->recalculate($asset, ['status' => [FormStatus::DRAFT], 'gross_purchase_amount' => 24000]);

        $this->assertSame([], $this->amounts($asset));
    }
}
