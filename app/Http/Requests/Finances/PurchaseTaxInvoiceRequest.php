<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\Inventory\InputBounds;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Masukan aksi "Catat Faktur Pajak Masukan" Purchase Invoice (spek finance-tax-invoice-issue, Requirement 5.2): kode
 * transaksi, nomor dari dokumen pemasok, dan tanggal (tidak sesudah hari ini menurut zona waktu perusahaan). Bukan
 * `BaseFormRequest`. Izin `record_tax_invoice` dan cabang aktif ditegakkan `PurchaseInvoiceController`.
 */
class PurchaseTaxInvoiceRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    protected function prepareForValidation(): void {
        if (\is_string($this->input('tax_invoice_serial_number'))) {
            $this->merge(['tax_invoice_serial_number' => trim($this->input('tax_invoice_serial_number'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'tax_invoice_transaction_code' => ['required', 'string', Rule::in(TaxInvoiceSerialAllocator::TRANSACTION_CODES)],
            'tax_invoice_serial_number'    => ['required', 'string', 'max:' . TaxInvoiceRules::SERIAL_MAX_LENGTH, 'regex:' . TaxInvoiceRules::SERIAL_PATTERN],
            'tax_invoice_date'             => ['required', 'date_format:Y-m-d', ...InputBounds::DATE],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array {
        return [
            function (Validator $validator): void {
                $day = $this->input('tax_invoice_date');
                if (\is_string($day) && ! $validator->errors()->has('tax_invoice_date') && TaxInvoiceRules::isFuture($day)) {
                    $validator->errors()->add('tax_invoice_date', __('finances/taxInvoice.errors.date_in_future'));
                }
            },
        ];
    }
}
