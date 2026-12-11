<?php

namespace App\Http\Requests\Finances;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Masukan aksi "Catat Faktur Pajak pengganti" (spek finance-tax-invoice-issue, Requirement 4.4): isian yang sama dengan
 * `SalesTaxInvoiceRequest` ditambah alasan opsional.
 */
class SalesTaxInvoiceReplaceRequest extends SalesTaxInvoiceRequest {
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            ...parent::rules(),
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
