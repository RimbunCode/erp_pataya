<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\Inventory\InputBounds;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\TaxInvoice\TaxInvoiceRules;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Masukan aksi "Catat Faktur Pajak" Sales Invoice (spek finance-tax-invoice-issue, Requirement 1.2-1.3, 2.7): kode transaksi,
 * nomor yang diketik dari Coretax, dan tanggal Faktur Pajak. Sengaja bukan `BaseFormRequest` supaya `branch_id` sesi tidak
 * disisipkan, dan hanya isian aksi ini yang diterima. Izin `issue_tax_invoice` dan cabang aktif ditegakkan
 * `SalesInvoiceController`; syarat faktur, keunikan nomor, dan PPN diperiksa ulang service pada baris terkunci.
 */
class SalesTaxInvoiceRequest extends FormRequest {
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
     * Kunci pesan galat bila tanggal sebelum batas bawah (`:date` = batas bawah).
     */
    protected function beforeMinimumMessageKey(): string {
        return 'finances/taxInvoice.errors.date_before_invoice';
    }

    /**
     * Batas bawah tanggal; `null` berarti memakai tanggal faktur (Faktur Pajak normal).
     */
    protected function minimumDate(SalesInvoice $invoice): ?string {
        return null;
    }

    /**
     * Tanggal tidak sebelum tanggal faktur dan tidak sesudah hari ini menurut zona waktu perusahaan (U-FP-3).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array {
        return [
            function (Validator $validator): void {
                $invoice = $this->route('salesInvoice');
                $day     = $this->input('tax_invoice_date');
                if (! $invoice instanceof SalesInvoice || ! \is_string($day) || $validator->errors()->has('tax_invoice_date')) {
                    return;
                }

                [$min, $max] = TaxInvoiceRules::dateBounds($invoice->date);
                $min         = $this->minimumDate($invoice) ?? $min;
                if ($day < $min) {
                    $validator->errors()->add('tax_invoice_date', __($this->beforeMinimumMessageKey(), ['date' => $min]));
                } elseif ($day > $max) {
                    $validator->errors()->add('tax_invoice_date', __('finances/taxInvoice.errors.date_in_future'));
                }
            },
        ];
    }
}
