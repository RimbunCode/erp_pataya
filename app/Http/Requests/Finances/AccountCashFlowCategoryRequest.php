<?php

namespace App\Http\Requests\Finances;

use App\Enums\CashFlowCategory;
use App\Http\Requests\BaseFormRequest;
use App\Models\Finances\Account;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Isian kategori arus kas saja (Finance Fase 5, Task 6.1). Jalur terpisah dari `AccountRequest` karena form Akun
 * terkunci seluruhnya begitu akun punya transaksi, padahal justru akun-akun itu yang perlu dikategorikan. Izin `write`
 * Akun dicek oleh controller.
 */
class AccountCashFlowCategoryRequest extends BaseFormRequest {
    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'cash_flow_category' => ['present', 'nullable', 'string', Rule::in(CashFlowCategory::values())],
        ];
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            $account = $this->route('account');

            if ($account instanceof Account && $this->filled('cash_flow_category') && ! CashFlowCategory::appliesTo($account->report_type)) {
                $validator->errors()->add('cash_flow_category', __('finances/account.errors.cash_flow_category_balance_sheet_only'));
            }
        });
    }
}
