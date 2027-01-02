<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class PaymentMethodRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        // Akun nonaktif tidak boleh dipilih baru; akun yang sudah tersimpan pada metode ini tetap bisa disimpan.
        $storedAccountId = $this->route('paymentMethod')?->default_account_id;

        return [
            'name'               => ['required', 'string', 'min:3', 'max:255', Rule::unique('payment_methods', 'name')->whereNull('deleted_at')->ignore($this->route('paymentMethod'))],
            'description'        => ['nullable', 'string', 'max:16000'],
            'default_account.id' => ['nullable', 'string', new ExistsExcludingTrashed('accounts'), Rule::exists('accounts', 'id')->where('is_group', 0)->where(
                fn ($query) => $query->where('is_disabled', 0)->when($storedAccountId, fn ($query) => $query->orWhere('id', $storedAccountId)),
            )],
        ];
    }
}
