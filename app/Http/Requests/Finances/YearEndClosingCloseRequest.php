<?php

namespace App\Http\Requests\Finances;

use App\Models\Finances\YearEndClosing;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan penutupan tahun buku (Finance Fase 6, Task 8.5). Izin `close` pada `YearEndClosing` dibaca dari peran di
 * database sebelum validasi (403 bagi yang tidak berhak, juga bagi izin hanya-pembuat). Penutupan bersifat lintas
 * cabang, jadi pengguna yang dibatasi cabang ditolak (usulan U-6-41). Hanya sidik jari pratinjau yang diterima; tahun
 * berasal dari rute dan isi jurnal dihitung ulang di server.
 */
class YearEndClosingCloseRequest extends FormRequest {
    public function authorize(): bool {
        $user = $this->user();

        return $user !== null
            && app(FiscalPeriodService::class)->userHolds($user, 'close', YearEndClosing::class)
            && app(FinanceBranchAccess::class)->allowedBranchIds() === null;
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
