<?php

namespace App\Http\Requests\Asset;

use App\Models\Asset\AssetCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetCategoryRequest extends FormRequest {
    public function rules(): array {
        return [
            // Unik termasuk baris terhapus lunak, sama dengan indeks `asset_categories_category_name_unique`.
            'category_name'                         => ['required', 'string', 'max:255', Rule::unique(AssetCategory::class, 'category_name')->ignore($this->route('assetCategory'))],
            'non_depreciable_category'              => ['boolean'],
            'enable_cwip_accounting'                => ['boolean'],
            'default_depreciation_method'           => ['nullable', 'string'],
            'default_frequency_of_depreciation'     => ['nullable', 'integer', 'min:0'],
            'default_total_number_of_depreciations' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
