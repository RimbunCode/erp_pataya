<?php

namespace App\Services\Report\Finance;

/**
 * Filter Arus Kas (Finance Fase 5, Task 6.2): rentang laporan dan pembandingnya, sama dengan Laba Rugi
 * (`ComparativePeriodFilter`).
 */
final class CashFlowFilter extends ComparativePeriodFilter {
    /** Kunci parameter query yang dibaca halaman dan ekspor. */
    public const KEYS = [...self::BASE_KEYS, 'compare_from', 'compare_to'];

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }
}
