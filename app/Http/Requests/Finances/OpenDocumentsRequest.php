<?php

namespace App\Http\Requests\Finances;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Permintaan daftar tagihan terbuka satu pihak (Finance Fase 4, Task 10). Izin dan cabang diperiksa
 * `PaymentAllocationController` dan `OpenDocumentList`.
 */
class OpenDocumentsRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array {
        return [
            'payment_type' => ['required', 'string', 'in:receive,pay'],
            'party_id'     => ['required', 'string', 'max:26'],
            'currency'     => ['nullable', 'string', 'max:10'],
        ];
    }
}
