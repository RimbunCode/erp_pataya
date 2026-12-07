<?php

namespace App\Http\Requests\Finances;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan override warning pemeriksaan pra-penutupan (Finance Fase 6, Requirement 2.6): id putaran, kunci check, dan
 * alasan. Hanya bentuk dan panjangnya yang diperiksa di sini; kepemilikan putaran, keterbaruannya, jenis item, dan izin
 * `override_close_warning` diverifikasi `PeriodCloseService::overrideWarning()` dari database.
 */
class PeriodCloseOverrideRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'run_id'    => ['required', 'string', 'max:40'],
            'check_key' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/'],
            'reason'    => ['required', 'string', 'max:1000'],
        ];
    }
}
