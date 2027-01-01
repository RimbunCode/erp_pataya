<?php

namespace Tests\Unit\Asset\Depreciation;

use App\Models\Asset\Asset;
use App\Services\Asset\Depreciation\Methods\WrittenDownValueDepreciationMethod;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WrittenDownValueDepreciationMethodTest extends TestCase {
    #[Test]
    public function calculates_amount_from_remaining_book_value(): void {
        $asset = new Asset([
            'gross_purchase_amount'            => 10000,
            'expected_value_after_useful_life' => 0,
            'total_number_of_depreciations'    => 3,
            'frequency_of_depreciation'        => 1,
            'rate_of_depreciation'             => 24,
            'opening_accumulated_depreciation' => 0,
            'depreciation_start_date'          => '2026-01-01',
        ]);

        $rows = (new WrittenDownValueDepreciationMethod)->calculate($asset);

        $this->assertEqualsWithDelta(200.0, $rows[0]['depreciation_amount'], 0.02);
        $this->assertEqualsWithDelta(196.0, $rows[1]['depreciation_amount'], 0.02);
    }

    #[Test]
    public function rounds_half_a_cent_up_despite_float_noise(): void {
        $asset = new Asset([
            'gross_purchase_amount'            => 1200000,
            'expected_value_after_useful_life' => 0,
            'total_number_of_depreciations'    => 6,
            'frequency_of_depreciation'        => 1,
            'rate_of_depreciation'             => 60,
            'opening_accumulated_depreciation' => 0,
            'depreciation_start_date'          => '2026-01-01',
        ]);

        $rows = (new WrittenDownValueDepreciationMethod)->calculate($asset);

        $this->assertSame([60000.0, 57000.0, 54150.0, 51442.5, 48870.38, 46426.86], array_column($rows, 'depreciation_amount'));
    }

    #[Test]
    public function does_not_exceed_salvage_floor(): void {
        $asset = new Asset([
            'gross_purchase_amount'            => 10000,
            'expected_value_after_useful_life' => 1000,
            'total_number_of_depreciations'    => 10,
            'frequency_of_depreciation'        => 1,
            'rate_of_depreciation'             => 50,
            'opening_accumulated_depreciation' => 0,
            'depreciation_start_date'          => '2026-01-01',
        ]);

        $rows = (new WrittenDownValueDepreciationMethod)->calculate($asset);

        $this->assertLessThanOrEqual(9000.0, end($rows)['accumulated_depreciation_amount']);
    }

    #[Test]
    public function prorates_first_period_when_daily_prorata_based_and_not_starting_on_first_of_month(): void {
        $asset = new Asset([
            'gross_purchase_amount'            => 10000,
            'expected_value_after_useful_life' => 0,
            'total_number_of_depreciations'    => 3,
            'frequency_of_depreciation'        => 1,
            'rate_of_depreciation'             => 24,
            'opening_accumulated_depreciation' => 0,
            'depreciation_start_date'          => '2026-01-15',
            'daily_prorata_based'              => true,
        ]);

        $rows = (new WrittenDownValueDepreciationMethod)->calculate($asset);

        // 24% per tahun, bulanan: periode penuh = 200; Jan 2026 py 31 hari, dimiliki 17 hari.
        $this->assertEqualsWithDelta(200 * 17 / 31, $rows[0]['depreciation_amount'], 0.02);
    }

    #[Test]
    public function the_annual_rate_follows_the_frequency_and_stops_at_100_percent(): void {
        $first = fn (int $frequency, float $rate): float => (new WrittenDownValueDepreciationMethod)->calculate(new Asset([
            'gross_purchase_amount'         => 10000,
            'total_number_of_depreciations' => 2,
            'frequency_of_depreciation'     => $frequency,
            'rate_of_depreciation'          => $rate,
            'depreciation_start_date'       => '2026-01-01',
        ]))[0]['depreciation_amount'];

        $this->assertEqualsWithDelta(600.0, $first(3, 24), 0.01);
        $this->assertEqualsWithDelta(10000.0, $first(24, 80), 0.01);
    }
}
