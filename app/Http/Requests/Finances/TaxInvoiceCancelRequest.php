<?php

namespace App\Http\Requests\Finances;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan aksi "Tandai Faktur Pajak dibatalkan" (spek finance-tax-invoice-issue, Requirement 4.1): hanya alasan, wajib.
 * Bukan `BaseFormRequest`. Izin dan cabang ditegakkan `SalesInvoiceController`.
 */
class TaxInvoiceCancelRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
