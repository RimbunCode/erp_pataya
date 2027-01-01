<?php

namespace App\Http\Requests\Purchase;

use App\Http\Requests\BaseFormRequest;
use App\Models\Purchase\Supplier;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SupplierRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_disabled']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'branch_of.id' => ['nullable', 'string', new ExistsExcludingTrashed('suppliers')],
            'name'         => ['required', 'string', 'min:3', 'max:255', Rule::unique('suppliers', 'name')->whereNull('deleted_at')->ignore($this->route('supplier'))],
            'phone'        => ['required', 'string', 'min:3', 'max:255', new PhoneNumber],
            'email'        => ['required', 'string', 'min:3', 'max:255', 'email:rfc'],
            'banks'        => ['required', 'array', 'min:1'],
            'banks.*.bank' => ['required', 'string', 'min:3'],
            // Teks angka: nol di depan dan pemisah strip/spasi sah.
            'banks.*.no_acc'  => ['required', 'regex:/^[0-9][0-9 .\-]{4,49}$/'],
            'banks.*.account' => ['required', 'string', 'min:3'],
            'street'          => ['required', 'string', 'min:3', 'max:255'],
            'city'            => ['required', 'string', 'min:3', 'max:255'],
            'province'        => ['required', 'string', 'min:3', 'max:255'],
            'zip_code'        => ['required', 'string', 'min:3', 'max:255'],
            'country.code'    => ['required', 'string', 'exists:countries,code'],
            'is_disabled'     => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            $supplier = $this->route('supplier');
            $parentId = $this->input('branch_of.id');
            // Data lama dengan induk yang tidak berubah tetap bisa disimpan.
            if (! \is_string($parentId) || $parentId === '' || $parentId === $supplier?->parent_id || $validator->errors()->has('branch_of.id')) {
                return;
            }

            if ($parentId === $supplier?->getKey()) {
                $validator->errors()->add('branch_of.id', __('purchase/supplier.errors.parent_self'));
            } elseif (Supplier::query()->whereKey($parentId)->whereNotNull('parent_id')->exists()) {
                $validator->errors()->add('branch_of.id', __('purchase/supplier.errors.parent_not_top_level'));
            }
        });
    }
}
