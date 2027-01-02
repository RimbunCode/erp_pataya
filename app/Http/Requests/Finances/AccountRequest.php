<?php

namespace App\Http\Requests\Finances;

use App\Enums\CashFlowCategory;
use App\Http\Requests\BaseFormRequest;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentMethod;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Finances\AccountTypeLock;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AccountRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_group', 'is_disabled']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        // dd($this->all());
        $account = $this->route('account');

        return [
            'account_name'      => ['required', 'string', 'max:255'],
            'account_number'    => ['required', 'string', 'max:255', 'regex:/^\d+(\.\d+)*$/', Rule::unique('accounts', 'account_number')->whereNull('deleted_at')->ignore($account)],
            'parent_account.id' => [Rule::requiredIf(! $account instanceof Account || $account->parent_id !== null), 'nullable', new ExistsExcludingTrashed('accounts')],
            'is_group'          => ['nullable', 'boolean'],
            'balance_type'      => ['nullable', 'string', 'in:debit,credit'],
            'account_type'      => ['nullable', 'string', 'max:255', ...$this->accountTypeRules($account)],
            'currency.code'     => ['nullable', 'exists:currencies,code'],
            'tax_rate'          => ['nullable', 'numeric', 'between:0,100'],
            'is_disabled'       => ['boolean'],
            // Diisi pengguna (Finance Fase 5, D-20); tidak pernah diisi otomatis dari jenis akun.
            'cash_flow_category' => ['nullable', 'string', Rule::in(CashFlowCategory::values())],
        ];
    }

    /**
     * Jenis akun yang sudah dipakai terkunci (Finance Fase 4, keputusan 3 Desember 2026, R-4). Diperiksa sesudah aturan
     * field agar perubahan menjadi null juga tertangkap; request tanpa `account_type` tidak mengubah apa pun.
     */
    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            $account = $this->route('account');

            if ($account instanceof Account && $this->exists('account_type') && app(AccountTypeLock::class)->rejects($account, $this->input('account_type'))) {
                $validator->errors()->add('account_type', __('finances/account.errors.account_type_locked'));
            }

            if ($account instanceof Account && app(AccountTypeLock::class)->rejectsGroup($account, $this->boolean('is_group'))) {
                $validator->errors()->add('is_group', __('finances/account.errors.group_locked'));
            }

            if ($account instanceof Account && app(AccountTypeLock::class)->rejectsParent($account, $this->input('parent_account.id'))) {
                $validator->errors()->add('parent_account.id', __('finances/account.errors.root_type_locked'));
            }

            if ($account instanceof Account && $this->boolean('is_disabled') && ! $account->is_disabled
                && PaymentMethod::query()->where('default_account_id', $account->getKey())->exists()) {
                $validator->errors()->add('is_disabled', __('finances/account.errors.used_by_payment_method'));
            }

            $parentId = $this->input('parent_account.id');
            // Data lama dengan induk yang tidak berubah tetap bisa disimpan.
            if (\is_string($parentId) && ! $validator->errors()->has('parent_account.id') && ! ($account instanceof Account && $parentId === $account->parent_id)) {
                if (! Account::find($parentId)?->is_group) {
                    $validator->errors()->add('parent_account.id', __('finances/account.errors.parent_not_group'));
                } elseif ($account instanceof Account && $this->isSelfOrDescendant($parentId, (string) $account->getKey())) {
                    $validator->errors()->add('parent_account.id', __('finances/account.errors.parent_cycle'));
                }
            }

            // Jenis laporan akun mengikuti induknya (`AccountController`), jadi yang diperiksa jenis laporan induk.
            if ($this->filled('cash_flow_category') && ! $validator->errors()->has('parent_account.id')
                && ! CashFlowCategory::appliesTo(\is_string($parentId) ? Account::find($parentId)?->report_type : ($account instanceof Account ? $account->report_type : null))) {
                $validator->errors()->add('cash_flow_category', __('finances/account.errors.cash_flow_category_balance_sheet_only'));
            }
        });
    }

    /** Jenis lama yang tidak diubah tetap bisa disimpan. */
    private function accountTypeRules(mixed $account): array {
        return $account instanceof Account && $this->input('account_type') === $account->account_type
            ? []
            : [Rule::in(array_keys(trans('finances/account.columns', [], 'en')['account_type.options']))];
    }

    private function isSelfOrDescendant(string $candidateId, string $accountId): bool {
        $seen = [];
        while ($candidateId !== '' && ! isset($seen[$candidateId])) {
            if ($candidateId === $accountId) {
                return true;
            }
            $seen[$candidateId] = true;
            $candidateId        = (string) Account::query()->withoutGlobalScopes()->whereKey($candidateId)->value('parent_id');
        }

        return false;
    }
}
