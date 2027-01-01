<?php

namespace App\Http\Requests\Asset;

use App\Models\Asset\AssetLocation;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableCompanyBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetLocationRequest extends FormRequest {
    /**
     * Frontend mengirim relasi (branch, parent) sebagai objek LinkModel utuh
     * ({id, ...}), bukan string id flat. Ekstrak `.id` ke key `_id` yang
     * dikonsumsi rules()/validated() di bawah sebelum langsung dipakai
     * AssetLocationController::store()/update() (tanpa Service perantara).
     */
    protected function prepareForValidation(): void {
        if (isset($this->branch['id'])) {
            $this->merge(['branch_id' => $this->branch['id']]);
        }
        if (isset($this->parent['id'])) {
            $this->merge(['parent_id' => $this->parent['id']]);
        }
    }

    public function rules(): array {
        return [
            'location_name' => ['required', 'string', 'max:255', Rule::unique(AssetLocation::class, 'location_name')->ignore($this->route('assetLocation'))],
            'parent'        => ['nullable', 'array', 'required_array_keys:id'],
            'parent_id'     => ['nullable', 'string', Rule::notIn(array_filter([$this->route('assetLocation')?->id])), new ExistsExcludingTrashed('asset_locations')],
            'is_group'      => ['boolean'],
            'branch_id'     => ['required', 'string', new ExistsExcludingTrashed('branches'), new UsableCompanyBranch($this->route('assetLocation')?->branch_id)],
        ];
    }
}
