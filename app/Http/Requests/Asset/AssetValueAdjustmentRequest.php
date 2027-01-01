<?php

namespace App\Http\Requests\Asset;

use App\Http\Requests\Inventory\InputBounds;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Foundation\Http\FormRequest;

class AssetValueAdjustmentRequest extends FormRequest {
    public function rules(): array {
        return [
            'asset.id'        => ['required', 'string', new ExistsExcludingTrashed('assets')],
            'asset.*'         => ['nullable'],
            'date'            => ['required', 'date', ...InputBounds::DATE],
            'new_asset_value' => ['required', 'numeric', 'min:0', InputBounds::MONEY],
            'branch_id'       => ['nullable', 'string', new ExistsExcludingTrashed('branches')],
        ];
    }
}
