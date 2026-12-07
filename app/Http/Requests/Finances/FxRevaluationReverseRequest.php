<?php

namespace App\Http\Requests\Finances;

use App\Services\Finances\Closing\FxRevaluationService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan pembalikan manual revaluasi kurs (Finance Fase 6, Task 6.6): alasan wajib, maksimal 1000 karakter. Izin `post`
 * dibaca dari peran di database dan pengguna tidak boleh berbatas cabang (U-6-33), keduanya sebelum validasi.
 */
class FxRevaluationReverseRequest extends FormRequest {
    public function authorize(): bool {
        return app(FxRevaluationService::class)->mayPost($this->user());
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
