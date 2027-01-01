<?php

namespace App\Services\Asset\Depreciation\Methods;

use App\Models\Asset\Asset;
use App\Services\Asset\Depreciation\AppliesDailyProrata;
use App\Services\Asset\Depreciation\DepreciationMethodContract;
use App\Services\Asset\Depreciation\SplitsDepreciationPeriods;

class DoubleDecliningBalanceDepreciationMethod implements DepreciationMethodContract {
    use AppliesDailyProrata, SplitsDepreciationPeriods;

    public function calculate(Asset $asset): array {
        $depreciableBase = max(0.0, (float) $asset->total_asset_cost - (float) $asset->expected_value_after_useful_life);
        $rate            = 2 / $asset->total_number_of_depreciations;
        $accumulated     = (float) ($asset->opening_accumulated_depreciation ?? 0);
        $rows            = [];

        foreach ($this->pendingPeriods($asset) as $period) {
            $date          = $this->periodDate($asset, $period + 1);
            $bookValueOpen = (float) $asset->total_asset_cost - $accumulated;
            $amount        = $this->applyDailyProrataToFirstPeriod($asset, $period, $this->periodDate($asset, $period), $date, $this->bookValueShare($bookValueOpen, $rate));
            $amount        = min($amount, round(max(0.0, $depreciableBase - $accumulated), 2));
            $accumulated += $amount;

            $rows[] = [
                'schedule_date'                   => $date,
                'depreciation_amount'             => $amount,
                'accumulated_depreciation_amount' => $accumulated,
            ];
        }

        return $rows;
    }
}
