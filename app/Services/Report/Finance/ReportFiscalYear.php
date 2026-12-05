<?php

namespace App\Services\Report\Finance;

use App\Models\Finances\FiscalYear;

/**
 * Tahun fiskal yang mencakup sebuah hari laporan (Finance Fase 5, Task 5).
 */
final class ReportFiscalYear {
    /**
     * @param  string  $day  `Y-m-d` zona perusahaan
     * @return string|null hari pertama tahun fiskal yang mencakup hari itu; null bila tidak ada
     */
    public static function startCovering(string $day): ?string {
        return FiscalYear::query()
            ->whereDate('start_date', '<=', $day)
            ->whereDate('end_date', '>=', $day)
            ->orderBy('start_date')
            ->first()
            ?->start_date->toDateString();
    }
}
