<?php

namespace Tests\Unit\Asset\Depreciation;

use App\Models\Asset\Asset;
use App\Services\Asset\Depreciation\Methods\ManualDepreciationMethod;
use App\Services\Asset\Depreciation\Methods\StraightLineDepreciationMethod;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DepreciationPeriodEdgeTest extends TestCase {
    private function asset(array $attributes = []): Asset {
        return new Asset([
            'gross_purchase_amount'            => 100,
            'expected_value_after_useful_life' => 0,
            'total_number_of_depreciations'    => 3,
            'frequency_of_depreciation'        => 1,
            'depreciation_start_date'          => '2026-01-31',
            ...$attributes,
        ]);
    }

    #[Test]
    public function month_end_dates_do_not_skip_february_and_the_last_row_takes_the_rounding(): void {
        $rows = (new StraightLineDepreciationMethod)->calculate($this->asset());

        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], array_map(fn (array $row) => $row['schedule_date']->toDateString(), $rows));
        $this->assertSame([33.33, 33.33, 33.34], array_column($rows, 'depreciation_amount'));
    }

    #[Test]
    public function booked_periods_and_opening_balance_are_not_depreciated_again(): void {
        $rows = (new StraightLineDepreciationMethod)->calculate($this->asset([
            'opening_accumulated_depreciation'       => 40,
            'opening_number_of_booked_depreciations' => 1,
        ]));

        $this->assertSame([30.0, 30.0], array_column($rows, 'depreciation_amount'));
        $this->assertSame('2026-03-31', $rows[0]['schedule_date']->toDateString());
    }

    #[Test]
    public function manual_uses_the_amount_per_period_up_to_the_depreciable_value(): void {
        $rows = (new ManualDepreciationMethod)->calculate($this->asset(['manual_depreciation_amount' => 45]));

        $this->assertSame([45.0, 45.0, 10.0], array_column($rows, 'depreciation_amount'));
    }
}
