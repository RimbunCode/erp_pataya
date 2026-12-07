<?php

namespace App\Http\Requests\Finances;

use App\Models\Finances\FxRevaluation;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan posting revaluasi kurs (Finance Fase 6, Task 6.6). Izin `post` dibaca dari peran di database sebelum validasi
 * (403 bagi yang tidak berhak). Hanya sidik jari pratinjau yang diterima; periode berasal dari rute dan isi penyesuaian
 * dihitung ulang di server.
 */
class FxRevaluationPostRequest extends FormRequest {
    public function authorize(): bool {
        $user = $this->user();

        return $user !== null && app(FiscalPeriodService::class)->userHolds($user, 'post', FxRevaluation::class);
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
