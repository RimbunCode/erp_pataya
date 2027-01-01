<?php

namespace App\Services\Asset\Depreciation\Methods;

use App\Models\Asset\Asset;
use App\Services\Asset\Depreciation\DepreciationMethodContract;
use App\Services\Asset\Depreciation\SplitsDepreciationPeriods;

class ManualDepreciationMethod implements DepreciationMethodContract {
    use SplitsDepreciationPeriods;

    public function calculate(Asset $asset): array {
        $depreciableBase = max(0.0, (float) $asset->total_asset_cost - (float) $asset->expected_value_after_useful_life);
        $accumulated     = (float) ($asset->opening_accumulated_depreciation ?? 0);
        $rows            = [];

        foreach ($this->pendingPeriods($asset) as $period) {
            // Nominal per periode diisi pengguna, dibatasi sisa nilai yang dapat disusutkan.
            $amount = min((float) ($asset->manual_depreciation_amount ?? 0), round(max(0.0, $depreciableBase - $accumulated), 2));
            $accumulated += $amount;

            $rows[] = [
                'schedule_date'                   => $this->periodDate($asset, $period + 1),
                'depreciation_amount'             => $amount,
                'accumulated_depreciation_amount' => $accumulated,
            ];
        }

        return $rows;
    }
}
