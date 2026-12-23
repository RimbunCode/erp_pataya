<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\Finances\Rules\AllocationRowRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Isian form Payment Entry untuk pratinjau (Finance Fase 4, Task 10). Format saja; izin dan cabang diperiksa
 * `PaymentAllocationController`, aturan alokasi diperiksa service. Aturan `exists` sengaja tidak dipakai agar keberadaan
 * dokumen cabang lain tidak bocor.
 */
class PaymentSettlementPreviewRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array {
        return [...parent::attributes(), ...AllocationRowRules::attributes()];
    }

    /** @return array<string, mixed> */
    public function rules(): array {
        return [
            'payment_type'   => ['required', 'string', 'in:receive,pay'],
            'party_type'     => ['nullable', 'string', 'in:customer,supplier'],
            'partyable'      => ['nullable', 'array'],
            'partyable.id'   => ['nullable', 'string', 'max:26'],
            'paymentable'    => ['nullable', 'array'],
            'paymentable.id' => ['nullable', 'string', 'max:26'],
            'currency'       => ['nullable', 'array'],
            'currency.code'  => ['nullable', 'string', 'max:10'],
            'date'           => ['nullable', 'date'],
            'exchange_rate'  => ['nullable', 'numeric', 'min:0', 'lt:1000000000000'],
            'paid_amount'    => ['nullable', 'numeric', 'min:0', 'lt:10000000000000000', 'decimal:0,4'],
            ...AllocationRowRules::make(),
        ];
    }
}
