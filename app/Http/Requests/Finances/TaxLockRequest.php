<?php

namespace App\Http\Requests\Finances;

use App\Services\Finances\Tax\TaxPeriodLockService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan perubahan kunci masa pajak PPN (Finance Fase 6, Requirement 11.4). Izin `lock_tax_period` ditegakkan oleh
 * `FiscalPeriodController` (sesi) dan `TaxPeriodLockService::change()` (peran di database); kewajiban alasan saat
 * tanggal mundur diputuskan service karena bergantung pada nilai tersimpan.
 */
class TaxLockRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'tax_lock_date' => ['present', 'nullable', 'date_format:Y-m-d'],
            'reason'        => ['nullable', 'string', 'max:' . TaxPeriodLockService::REASON_MAX_LENGTH],
        ];
    }
}
