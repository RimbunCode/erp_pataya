<?php

namespace App\Http\Requests\Asset;

use App\Models\Asset\AssetCategory;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Rules\UserHasBranchAccess;
use App\Services\Asset\Depreciation\DepreciationMethodFactory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetCategoryRequest extends FormRequest {
    private const ACCOUNT_RELATIONS = [
        'fixed_asset_account',
        'accumulated_depreciation_account',
        'depreciation_expense_account',
        'capital_work_in_progress_account',
        'gain_loss_disposal_account',
    ];

    public function rules(): array {
        $accountRules = [];
        foreach (self::ACCOUNT_RELATIONS as $relation) {
            $accountRules["accounts.*.{$relation}"]    = ['nullable', 'array', 'required_array_keys:id'];
            $accountRules["accounts.*.{$relation}.id"] = ['nullable', 'string', Rule::exists(Account::class, 'id')
                // Closure: `where(kolom, false)` pada rule string menjadi teks kosong.
                ->where(fn ($query) => $query->where('is_group', false)->where('is_disabled', false)->whereNull('deleted_at'))];
        }

        return [
            'accounts'             => ['sometimes', 'array'],
            'accounts.*.branch.id' => ['required', 'string', 'distinct', Rule::exists(Branch::class, 'id')->whereNull('branchable_type')->whereNull('deleted_at'), new UserHasBranchAccess],
            ...$accountRules,
            // Unik termasuk baris terhapus lunak, sama dengan indeks `asset_categories_category_name_unique`.
            'category_name'                         => ['required', 'string', 'max:255', Rule::unique(AssetCategory::class, 'category_name')->ignore($this->route('assetCategory'))],
            'non_depreciable_category'              => ['boolean'],
            'enable_cwip_accounting'                => ['boolean'],
            'default_depreciation_method'           => ['nullable', 'string', Rule::in(DepreciationMethodFactory::METHODS)],
            'default_frequency_of_depreciation'     => ['nullable', 'integer', 'min:0', 'max:1200'],
            'default_total_number_of_depreciations' => ['nullable', 'integer', 'min:0', 'max:1200'],
        ];
    }

    public function attributes(): array {
        $attributes = ['accounts.*.branch.id' => __('asset/category.accounts.columns.branch')];
        foreach (self::ACCOUNT_RELATIONS as $relation) {
            $attributes["accounts.*.{$relation}.id"] = __("asset/category.accounts.columns.{$relation}");
        }

        return $attributes;
    }
}
