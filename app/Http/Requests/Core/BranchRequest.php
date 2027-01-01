<?php

namespace App\Http\Requests\Core;

use App\Http\Requests\BaseFormRequest;
use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BranchRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Saat membuat cabang, kepemilikan harus kosong bersamaan atau terisi bersamaan: tipe dalam daftar pemilik yang
     * dikenal dan id ada di tabel pemiliknya.
     *
     * @return list<\Closure(Validator): void>
     */
    public function after(): array {
        return [function (Validator $validator): void {
            if (! $this->isMethod('POST')) {
                return;
            }
            $type = $this->input('branchable_type');
            $id   = $this->input('branchable_id');
            if (blank($type) && blank($id)) {
                return;
            }

            $owner = filled($type) && \is_string($type) && filled($id) && \is_string($id) && \in_array($type, self::OWNER_TYPES, true)
                && $type::query()->whereKey($id)->exists();
            if (! $owner) {
                $validator->errors()->add('branchable_id', __('validation.exists', ['attribute' => 'branchable id']));
            }
        }];
    }

    /** Pemilik cabang yang dikenal (`Customer::branches()`). */
    public const OWNER_TYPES = [Customer::class];

    protected function prepareForValidation(): void {
        $this->dropNullFlags(['is_disabled']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        // Kode unik hanya antar cabang perusahaan; alamat pelanggan boleh berkode sama. Update selalu cabang perusahaan
        // (`BranchController::update` menolak yang lain), jadi kepemilikan dari payload hanya dibaca saat membuat.
        $isOwnedByCustomer = $this->isMethod('POST') && filled($this->input('branchable_id'));

        return [
            'code'                  => ['required', 'string', 'max:255', ...($isOwnedByCustomer ? [] : [Rule::unique(Branch::class, 'code')->whereNull('branchable_id')->withoutTrashed()->ignore($this->route('branch'))])],
            'name'                  => ['required', 'string', 'max:255'],
            'branchable_type'       => ['nullable', 'string', 'max:255'],
            'branchable_id'         => ['nullable', 'string', 'max:255'],
            'is_disabled'           => ['nullable', 'boolean'],
            'billing_address'       => [Rule::requiredIf(fn () => filled($this->branchable_type)), 'nullable', 'string', 'in:same_main,same_shipping,separate'],
            'billing_street'        => ['required_if:billing_address,separate', 'nullable', 'string', 'max:255'],
            'billing_city'          => ['required_if:billing_address,separate', 'nullable', 'string', 'max:255'],
            'billing_state'         => ['required_if:billing_address,separate', 'nullable', 'string', 'max:255'],
            'billing_zip_code'      => ['required_if:billing_address,separate', 'nullable', 'string', 'max:255'],
            'billing_country.code'  => ['required_if:billing_address,separate', 'nullable', 'string', 'exists:countries,code'],
            'shipping_street'       => ['required', 'string', 'max:255'],
            'shipping_city'         => ['required', 'string', 'max:255'],
            'shipping_state'        => ['required', 'string', 'max:255'],
            'shipping_zip_code'     => ['required', 'string', 'max:255'],
            'shipping_country.code' => ['required', 'string', 'exists:countries,code'],
        ];
    }
}
