<?php

namespace App\Services\Finances\Closing;

use App\Models\Finances\FiscalPeriod;

/**
 * Kontrak sebuah pemeriksaan pra-penutupan (Finance Fase 6, Requirement 2.1). Pemeriksaan hanya MEMBACA data
 * (tidak mengubah jurnal, dokumen, atau pengaturan); satu-satunya tulisan adalah putaran dan itemnya yang disimpan
 * `PeriodCloseService`. Check baru cukup didaftarkan di `config/finance.php` (`closing.checks`).
 */
interface PeriodCloseCheck {
    /** Kunci stabil (a-z, angka, garis bawah): disimpan pada item dan dipakai override. */
    public function key(): string;

    public function severity(): CheckSeverity;

    public function run(FiscalPeriod $period): CheckResult;
}
