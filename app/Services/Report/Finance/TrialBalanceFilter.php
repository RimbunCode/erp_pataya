<?php

namespace App\Services\Report\Finance;

use Illuminate\Database\Eloquent\Builder;

/**
 * Filter Trial Balance (Finance Fase 5, Task 3.2). Populasinya seluruh baris sampai akhir rentang: baris sebelum
 * `date_from` membentuk saldo awal (Requirement 2.2), jadi `applyTo` tidak membatasi dari bawah.
 */
final class TrialBalanceFilter extends FinanceReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = self::BASE_KEYS;

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }

    public function applyTo(Builder $query): Builder {
        return $this->applyScope($this->applyEnd($query));
    }
}
