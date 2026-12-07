<?php

namespace App\Http\Requests\Finances;

use App\Models\Finances\YearEndClosing;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan pembukaan kembali tahun buku (Finance Fase 6, Task 8.5): alasan wajib, maksimal 1000 karakter. Izin `reopen`
 * pada `YearEndClosing` dibaca dari peran di database sebelum validasi; pengguna yang dibatasi cabang ditolak (U-6-41).
 */
class YearEndClosingReopenRequest extends FormRequest {
    public function authorize(): bool {
        $user = $this->user();

        return $user !== null
            && app(FiscalPeriodService::class)->userHolds($user, 'reopen', YearEndClosing::class)
            && app(FinanceBranchAccess::class)->allowedBranchIds() === null;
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
