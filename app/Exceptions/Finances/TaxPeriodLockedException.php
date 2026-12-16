<?php

namespace App\Exceptions\Finances;

/**
 * Posting jurnal berefek pajak pada tanggal yang sudah dikunci kunci masa pajak (Finance Fase 6, Requirement 11.3).
 * Turunan `ClosedPeriodException` supaya semua pemanggil yang sudah menangkap penolakan periode (halaman Jurnal,
 * voucher, revaluasi) ikut menangani penolakan ini tanpa perubahan.
 */
class TaxPeriodLockedException extends ClosedPeriodException {
    public static function locked(string $date, string $lockDate): self {
        return new self(__('finances/taxLock.errors.journal_locked', ['date' => $date, 'lock' => $lockDate]));
    }
}
