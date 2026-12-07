<?php

namespace App\Http\Requests\Finances;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Masukan hard close dari halaman Tutup Periode (Finance Fase 6, Task 5; keputusan pemilik produk 7 Desember 2026):
 * alasan WAJIB pada tutup permanen. Aturan ini hanya berlaku pada rute halaman; `FiscalPeriodService::hardClose()` dan
 * perintah lain tetap menerima alasan opsional.
 */
class PeriodCloseHardCloseRequest extends FormRequest {
    /**
     * Izin dibaca dari peran di database sebelum validasi, supaya pengguna tanpa izin mendapat 403 (bukan galat alasan).
     * `FiscalPeriodService::hardClose()` memeriksanya lagi.
     */
    public function authorize(): bool {
        $user    = $this->user();
        $periods = app(FiscalPeriodService::class);

        return $user !== null && $periods->userHolds($user, 'close_period') && $periods->userHolds($user, 'hard_close_period');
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
