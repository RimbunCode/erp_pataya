<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PaymentEntryRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Pihak yang tidak dikirim diambil dari pemilik invoice yang dibayar sebelum aturan dijalankan (keputusan pemilik
     * produk 4 Desember 2026, K-2). Yang tidak dapat diisi (mis. invoice tanpa pemilik) tetap terkena aturan wajib isi.
     */
    protected function prepareForValidation(): void {
        $party = $this->input('partyable');
        if (($party !== null && $party !== '' && ! \is_array($party)) || PaymentPartyOwnership::isFilled(data_get($party, 'id'))) {
            return;
        }

        $owner = app(PaymentPartyOwnership::class)->ownerFor($this->input('payment_type'), $this->input('paymentable.id'), $this->input('party_type'));
        if ($owner !== null) {
            $this->merge(['party_type' => $owner['party_type'], 'partyable' => ['id' => $owner['partyable_id']]]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        // `internal_transfer` tidak boleh membawa pihak maupun dokumen yang dibayar (keputusan 3 Desember 2026, R-2).
        // Field itu `nullable` agar nilai null dari form diterima.
        $noTransferValue = fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenInternalTransferCarries($value, $fail);

        return [
            'date'              => ['required', 'date'],
            'paid_amount'       => ['required', 'numeric', 'gt:0', fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenOverOutstanding((float) $value, $fail)],
            'payment_type'      => ['required', 'string', 'in:receive,pay,internal_transfer'],
            'payment_method.id' => ['nullable', new ExistsExcludingTrashed('payment_methods')],
            'party_type'        => ['nullable', 'required_unless:payment_type,internal_transfer', 'string', 'in:customer,supplier', $noTransferValue],
            'partyable'         => ['nullable', 'required_unless:payment_type,internal_transfer', 'array', $noTransferValue, fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenPartyIsNotInvoiceOwner($fail)],
            'partyable.id'      => ['nullable', 'required_unless:payment_type,internal_transfer', $this->party_type == 'supplier' ? new ExistsExcludingTrashed('suppliers') : new ExistsExcludingTrashed('customers')],
            'partyable.*'       => ['nullable'],
            'currency.code'     => ['nullable', 'exists:currencies,code'],
            'currency.*'        => ['nullable'],
            'exchange_rate'     => ExchangeRateInputRules::make(allowZero: true),
            'paymentable'       => ['nullable', 'required_unless:payment_type,internal_transfer', 'array', $noTransferValue],
            'paymentable.id'    => ['nullable', 'required_unless:payment_type,internal_transfer', $this->party_type == 'supplier' ? new ExistsExcludingTrashed('purchase_invoices') : new ExistsExcludingTrashed('sales_invoices')],
            'notes'             => ['nullable', 'string'],
        ];
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    private function failWhenInternalTransferCarries(mixed $value, Closure $fail): void {
        if ($this->input('payment_type') === 'internal_transfer' && PaymentPartyOwnership::isFilled($value)) {
            $fail(__('finances/paymentEntry.errors.internal_transfer_party'));
        }
    }

    /**
     * Pihak harus pemilik invoice yang dibayar (Finance Fase 4, keputusan 3 Desember 2026). Galat menempel pada field
     * `partyable`; aturan yang sama dijaga `PaymentEntryService`.
     *
     * @param  Closure(string): mixed  $fail
     */
    private function failWhenPartyIsNotInvoiceOwner(Closure $fail): void {
        if (app(PaymentPartyOwnership::class)->conflicts($this->input('payment_type'), $this->input('paymentable.id'), $this->input('partyable.id'), $this->input('party_type'))) {
            $fail(__('finances/paymentEntry.errors.party_not_invoice_owner'));
        }
    }

    /**
     * Pembayaran tidak boleh melebihi sisa paymentable. Pada retur sisanya adalah kredit yang masih terbuka (nilai retur
     * dikurangi pengembalian dana dan nota kredit yang sudah dipakai). Dilewati untuk `internal_transfer` (tanpa
     * paymentable). Diperiksa lagi saat persetujuan (`PaymentAllocationService`).
     *
     * @param  Closure(string): mixed  $fail
     */
    private function failWhenOverOutstanding(float $amount, Closure $fail): void {
        $paymentableId = $this->input('paymentable.id');
        if ($this->input('payment_type') === 'internal_transfer' || ! \is_string($paymentableId) || $paymentableId === '') {
            return;
        }

        $class       = $this->input('party_type') === 'supplier' ? PurchaseInvoice::class : SalesInvoice::class;
        $paymentable = $class::query()->find($paymentableId);
        if ($paymentable === null) {
            return;
        }

        if ($amount > (float) $paymentable->outstanding_amount + 0.005) {
            $fail(__('finances/paymentEntry.errors.paid_amount_exceeds_outstanding'));
        }
    }
}
