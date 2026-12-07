<?php

namespace App\Http\Requests\Finances;

use App\Models\Finances\FxRevaluation;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan pembalikan manual revaluasi kurs (Finance Fase 6, Task 6.6): alasan wajib, maksimal 1000 karakter. Izin `post`
 * dibaca dari peran di database sebelum validasi.
 */
class FxRevaluationReverseRequest extends FormRequest {
    public function authorize(): bool {
        $user = $this->user();

        return $user !== null && app(FiscalPeriodService::class)->userHolds($user, 'post', FxRevaluation::class);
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
