<?php

namespace App\Http\Requests\Asset;

use Illuminate\Foundation\Http\FormRequest;

class AssetMovementRequest extends FormRequest {
    public function rules(): array {
        return [
            'purpose'                    => ['required', 'string', 'in:issue,receipt,transfer,transfer_and_issue'],
            'transaction_date'           => ['required', 'date'],
            'branch_id'                  => ['nullable', 'string', 'exists:branches,id'],
            'reference_type'             => ['nullable', 'string'],
            'reference_id'               => ['nullable', 'string'],
            'items'                      => ['required', 'array', 'min:1'],
            'items.*.asset.id'           => ['required', 'string', 'distinct', 'exists:assets,id'],
            'items.*.asset.*'            => ['nullable'],
            'items.*.source_location.id' => ['nullable', 'string', 'exists:asset_locations,id'],
            'items.*.source_location.*'  => ['nullable'],
            'items.*.target_location.id' => ['nullable', 'string', 'different:items.*.source_location.id', 'exists:asset_locations,id'],
            'items.*.target_location.*'  => ['nullable'],
            'items.*.from_custodian_id'  => ['nullable', 'string', 'exists:users,id'],
            'items.*.to_custodian.id'    => ['nullable', 'string', 'exists:users,id'],
            'items.*.to_custodian.*'     => ['nullable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array {
        return [
            'items.*.asset.id.distinct'            => __('asset/movement.duplicate_asset'),
            'items.*.target_location.id.different' => __('asset/movement.same_location'),
        ];
    }
}
