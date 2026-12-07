<?php

namespace App\Http\Requests\Finances;

use App\Services\Finances\Closing\FxRevaluationService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan posting revaluasi kurs (Finance Fase 6, Task 6.6). Izin `post` dibaca dari peran di database dan pengguna tidak boleh berbatas cabang (U-6-33), keduanya sebelum validasi
 * (403 bagi yang tidak berhak). Hanya sidik jari pratinjau yang diterima; periode berasal dari rute dan isi penyesuaian
 * dihitung ulang di server.
 */
class FxRevaluationPostRequest extends FormRequest {
    public function authorize(): bool {
        return app(FxRevaluationService::class)->mayPost($this->user());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'fingerprint' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
        ];
    }
}
