<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ValidatesDerivedBranch;
use App\Http\Requests\Finances\Rules\AllocationRowRules;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Finances\Accounting\InternalTransferAccounts;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use App\Services\Finances\Settlement\PaymentRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class PaymentEntryRequest extends BaseFormRequest {
    use ValidatesDerivedBranch;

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
        // Pemilik faktur cabang lain tidak boleh terisi (dan terbaca) lewat pengisian otomatis (Task 10, UI-1).
        if (! $this->canAccessPaymentable()) {
            return;
        }

        $owner = app(PaymentPartyOwnership::class)->ownerFor($this->input('payment_type'), $this->input('paymentable.id'), $this->input('party_type'));
        if ($owner !== null) {
            $this->merge(['party_type' => $owner['party_type'], 'partyable' => ['id' => $owner['partyable_id']]]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array {
        return [...parent::attributes(), ...AllocationRowRules::attributes()];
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
        // Selagi sakelar pelunasan nyala, `receive`/`pay` boleh tanpa dokumen: uang muka dan/atau baris alokasi
        // (Requirement 5.2, 11.1; Task 10). Selagi mati dokumen tetap wajib (D2).
        $settlement       = app(PaymentSettlementSwitch::class)->isEnabled();
        $documentRequired = $settlement ? [] : ['required_unless:payment_type,internal_transfer'];

        return [
            'date'              => ['required', 'date', ...InputBounds::DATE],
            'paid_amount'       => ['bail', 'required', 'numeric', 'gt:0', InputBounds::MONEY, $this->failWhenRoundsToZero(...), fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenOverOutstanding((float) $value, $fail)],
            'payment_type'      => ['bail', 'required', 'string', 'in:receive,pay,internal_transfer'],
            'payment_method.id' => ['nullable', new ExistsExcludingTrashed('payment_methods')],
            'party_type'        => ['nullable', 'required_unless:payment_type,internal_transfer', 'string', 'in:customer,supplier', $noTransferValue, fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenAdvancePartyDoesNotMatch($settlement, $value, $fail)],
            'partyable'         => ['nullable', 'required_unless:payment_type,internal_transfer', 'array', $noTransferValue, fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenPartyIsNotInvoiceOwner($fail)],
            'partyable.id'      => ['nullable', 'required_unless:payment_type,internal_transfer', $this->party_type == 'supplier' ? new ExistsExcludingTrashed('suppliers') : new ExistsExcludingTrashed('customers')],
            'partyable.*'       => ['nullable'],
            'currency.code'     => ['nullable', 'exists:currencies,code'],
            'currency.*'        => ['nullable'],
            'exchange_rate'     => $this->typesOwnRate() ? ['required', ...ExchangeRateInputRules::make()] : ExchangeRateInputRules::make(allowZero: true),
            'paymentable'       => ['nullable', ...$documentRequired, 'array', $noTransferValue],
            'paymentable.id'    => ['nullable', ...$documentRequired, $this->party_type == 'supplier' ? new ExistsExcludingTrashed('purchase_invoices') : new ExistsExcludingTrashed('sales_invoices')],
            'notes'             => ['nullable', 'string'],
            // Akun asal dan tujuan hanya berlaku untuk `internal_transfer` (keputusan pemilik produk 13 Desember 2026, T-4);
            // jenis lain mengabaikannya karena akunnya diisi engine. Aturannya satu titik: `InternalTransferAccounts`.
            'account_paid_from'    => ['nullable', 'array'],
            'account_paid_from.id' => ['nullable', 'string'],
            'account_paid_from.*'  => ['nullable'],
            'account_paid_to'      => ['nullable', 'array'],
            'account_paid_to.id'   => ['nullable', 'string'],
            'account_paid_to.*'    => ['nullable'],
            // Jumlah diterima rekening tujuan (T-4a, 13 Desember 2026): wajib hanya bila mata uang rekening tujuan berbeda dari
            // rekening asal; kewajiban dan presisinya diperiksa `InternalTransferAccounts`, bukan di sini.
            'transfer_received_amount' => ['nullable', 'numeric', 'regex:/^\d+(\.\d+)?$/', 'gt:0'],
            // Baris alokasi draft tanpa dokumen (Task 10). Hanya id dan jumlah; aturan alokasi diperiksa service.
            // Batas cabang faktur yang dibayar/dialokasikan ada di `after()` (`ValidatesDerivedBranch`, aturan "dapat menjangkau"
            // keputusan 11 Desember 2026), dengan galat `exists` yang seragam.
            ...AllocationRowRules::make(
                ['nullable', fn (string $attribute, mixed $value, Closure $fail) => $this->failWhenAllocationsNotAllowed($settlement, $value, $fail)],
            ),
            'exchange_rate_override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array {
        $positive = __('finances/exchangeRate.errors.rate_not_positive');

        return [
            ...parent::messages(),
            'exchange_rate.required' => $positive,
            'exchange_rate.gt'       => $positive,
            'exchange_rate.min'      => $positive,
            'exchange_rate.regex'    => __('finances/exchangeRate.errors.rate_invalid_format'),
        ];
    }

    /**
     * Pengguna memilih override kurs (flag dari form; tidak disimpan) pada mata uang asing: kurs wajib lebih besar dari 0,
     * bukan diam-diam diganti kurs master beserta alasannya dibuang (V-30, V-37).
     */
    private function typesOwnRate(): bool {
        $currency = $this->input('currency.code');

        return $this->boolean('exchange_rate_overridden') && \is_string($currency) && $currency !== app(FxEngine::class)->baseCurrency();
    }

    /**
     * Kurs yang berbeda dari master (atau tanpa master) memerlukan izin `override_exchange_rate` dan alasan
     * (Requirement 3.5, 11.2; Task 10). Hanya selagi sakelar pelunasan nyala: selagi mati perilaku lama dipertahankan.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array {
        return [
            fn (Validator $validator) => $this->checkDerivedBranch($validator, 'forPaymentEntry'),
            fn (Validator $validator) => $this->checkForeignCurrency($validator),
            fn (Validator $validator) => $this->checkTransferAccounts($validator),
            fn (Validator $validator) => $this->checkRateOverride($validator),
        ];
    }

    /**
     * Selagi sakelar pelunasan mati, pembayaran valas ditolak (keputusan pemilik produk 26 Desember 2026, no. 1): jurnalnya
     * tidak dikonversi ke mata uang dasar. Aturan yang sama dijaga `PaymentEntryService` saat diajukan dan disetujui.
     */
    private function checkForeignCurrency(Validator $validator): void {
        if ($validator->errors()->hasAny(['payment_type', 'party_type', 'currency.code', 'paymentable', 'paymentable.id']) || ! $this->canAccessPaymentable()) {
            return;
        }

        $class    = $this->input('party_type') === 'supplier' ? PurchaseInvoice::class : SalesInvoice::class;
        $document = $class::query()->whereKey($this->input('paymentable.id'))->value('currency_code');
        if (app(PaymentSettlementSwitch::class)->blocksForeignPayment($this->input('payment_type'), $this->input('currency.code'), $document)) {
            $validator->errors()->add('currency', __('finances/paymentEntry.errors.foreign_currency_switch_off'));
        }
    }

    /**
     * Akun asal dan tujuan `internal_transfer` (T-4): wajib, berbeda, kas/bank aktif, dan bermata uang sama dengan pembayaran.
     * Galat menempel pada field akun yang bermasalah; jenis lain tidak diperiksa.
     */
    private function checkTransferAccounts(Validator $validator): void {
        if ($this->input('payment_type') !== 'internal_transfer' || $validator->errors()->hasAny(['account_paid_from', 'account_paid_from.id', 'account_paid_to', 'account_paid_to.id', 'currency.code', 'transfer_received_amount', 'date'])) {
            return;
        }

        $problem = app(InternalTransferAccounts::class)->problem($this->input('account_paid_from.id'), $this->input('account_paid_to.id'), $this->input('currency.code'), $this->input(InternalTransferAccounts::RECEIVED_FIELD), $this->input('date'));
        if ($problem !== null) {
            $validator->errors()->add($problem[0], __("finances/paymentEntry.errors.{$problem[1]}"));
        }
    }

    private function checkRateOverride(Validator $validator): void {
        if ($validator->errors()->hasAny(['payment_type', 'date', 'currency.code', 'exchange_rate', 'exchange_rate_override_reason'])
            || ! \in_array($this->input('payment_type'), ['receive', 'pay', 'internal_transfer'], true)
            || ! app(PaymentSettlementSwitch::class)->isEnabled()) {
            return;
        }

        $existing = $this->route('paymentEntry');
        $problem  = app(PaymentRateOverride::class)->check(
            $existing instanceof PaymentEntry ? $existing : null,
            $this->input('currency.code'),
            $this->input('date'),
            $this->input('exchange_rate'),
            $this->input('exchange_rate_override_reason'),
            [
                'payment_type'         => $this->input('payment_type'),
                'party_type'           => $this->input('party_type'),
                'partyable_id'         => $this->input('partyable.id'),
                'paymentable_id'       => $this->input('paymentable.id'),
                'account_paid_from_id' => $this->input('payment_type') === 'internal_transfer' ? $this->input('account_paid_from.id') : null,
                'account_paid_to_id'   => $this->input('payment_type') === 'internal_transfer' ? $this->input('account_paid_to.id') : null,
                'allocation_lines'     => array_map(fn (mixed $row): array => ['document_id' => data_get($row, 'id')], array_values((array) $this->input('allocations', []))),
            ],
        );
        if ($problem !== null) {
            $validator->errors()->add($problem[0], $problem[1]);
        }
    }

    private function canAccessPaymentable(): bool {
        $id = $this->input('paymentable.id');
        if ($this->input('payment_type') === 'internal_transfer' || ! PaymentPartyOwnership::isFilled($id)) {
            return true;
        }

        if (! \is_string($id)) {
            return false;
        }

        // Faktur yang ada tetapi tidak dapat dijangkau diperlakukan sama dengan yang tidak ada (galat `exists` seragam).
        $class  = app(PaymentPartyOwnership::class)->invoiceClass($this->input('payment_type'), $id, $this->input('party_type'));
        $reader = app(DocumentBranchReader::class);
        $reader->flush();
        $read = $reader->read((new $class)->getTable(), $id);

        return ! $read['exists'] || app(FinanceBranchAccess::class)->canReach($read['branch']);
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    private function failWhenAllocationsNotAllowed(bool $settlement, mixed $value, Closure $fail): void {
        if (! PaymentPartyOwnership::isFilled($value)) {
            return;
        }

        $problem = match (true) {
            ! $settlement                                                   => 'finances/paymentAllocation.errors.settlement_off',
            $this->input('payment_type') === 'internal_transfer'            => 'finances/paymentEntry.errors.internal_transfer_party',
            PaymentPartyOwnership::isFilled($this->input('paymentable.id')) => 'finances/paymentEntry.errors.allocations_with_paymentable',
            default                                                         => null,
        };
        if ($problem !== null) {
            $fail(__($problem));
        }
    }

    /**
     * Pembayaran tanpa dokumen adalah uang muka dan/atau alokasi: pihaknya harus serasi dengan arah uang (Requirement
     * 7.8). Diperiksa saat disimpan agar tidak baru gagal saat disetujui.
     *
     * @param  Closure(string): mixed  $fail
     */
    private function failWhenAdvancePartyDoesNotMatch(bool $settlement, mixed $partyType, Closure $fail): void {
        $paymentType = $this->input('payment_type');
        $expected    = \is_string($paymentType) ? (['receive' => 'customer', 'pay' => 'supplier'][$paymentType] ?? null) : null;
        if ($settlement && $expected !== null && $partyType !== $expected && ! PaymentPartyOwnership::isFilled($this->input('paymentable.id'))) {
            $fail(__('finances/paymentAllocation.errors.advance_party_direction'));
        }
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
        if ($this->canAccessPaymentable() && app(PaymentPartyOwnership::class)->conflicts($this->input('payment_type'), $this->input('paymentable.id'), $this->input('partyable.id'), $this->input('party_type'))) {
            $fail(__('finances/paymentEntry.errors.party_not_invoice_owner'));
        }
    }

    /** Nilai di bawah satuan terkecil mata uang tidak punya jurnal (CLS-8). */
    private function failWhenRoundsToZero(string $attribute, mixed $value, Closure $fail): void {
        $currency = $this->input('currency.code');
        if (is_numeric($value) && round((float) $value, DocumentTaxSnapshot::minorUnitFor(is_string($currency) ? $currency : null)) <= 0) {
            $fail(__('validation.gt.numeric', ['attribute' => $attribute, 'value' => 0]));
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
        if ($this->input('payment_type') === 'internal_transfer' || ! \is_string($paymentableId) || $paymentableId === '' || ! $this->canAccessPaymentable()) {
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
