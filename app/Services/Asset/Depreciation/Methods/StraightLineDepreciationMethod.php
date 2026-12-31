<?php

namespace App\Services\Asset\Depreciation\Methods;

use App\Models\Asset\Asset;
use App\Services\Asset\Depreciation\AppliesDailyProrata;
use App\Services\Asset\Depreciation\DepreciationMethodContract;
use App\Services\Asset\Depreciation\SplitsDepreciationPeriods;

class StraightLineDepreciationMethod implements DepreciationMethodContract {
    use AppliesDailyProrata, SplitsDepreciationPeriods;

    public function calculate(Asset $asset): array {
        $depreciableBase = max(0.0, (float) $asset->total_asset_cost - (float) $asset->expected_value_after_useful_life);
        $accumulated     = (float) ($asset->opening_accumulated_depreciation ?? 0);
        $periods         = $this->pendingPeriods($asset);
        $perPeriod       = $periods === [] ? 0.0 : round(max(0.0, $depreciableBase - $accumulated) / \count($periods), 2);
        $rows            = [];

        foreach ($periods as $index => $period) {
            $date = $this->periodDate($asset, $period + 1);
            $left = round(max(0.0, $depreciableBase - $accumulated), 2);
            // Baris terakhir menampung sisa pembulatan dan sisa prorata periode pertama.
            $amount = $index === \count($periods) - 1
                ? $left
                : min($left, $this->applyDailyProrataToFirstPeriod($asset, $period, $this->periodDate($asset, $period), $date, $perPeriod));
            $accumulated = round($accumulated + $amount, 2);

            $rows[] = [
                'schedule_date'                   => $date,
                'depreciation_amount'             => $amount,
                'accumulated_depreciation_amount' => $accumulated,
            ];
        }

        return $rows;
    }
}
