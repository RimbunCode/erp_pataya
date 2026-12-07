<?php

namespace App\Services\Report\Finance;

/**
 * Filter Laba Rugi (Finance Fase 5, Task 5.1 dan 5.3, Requirement 1.5 dan 4.3): rentang laporan dan pembandingnya
 * (`ComparativePeriodFilter`) ditambah opsi tampilan.
 */
final class IncomeStatementFilter extends ComparativePeriodFilter {
    /** Kunci parameter query yang menentukan populasi baris. */
    public const KEYS = [...self::BASE_KEYS, 'compare_from', 'compare_to'];

    /** Seluruh kunci yang dibaca halaman dan ekspor. */
    public const REQUEST_KEYS = [...self::KEYS, 'only_active', 'include_closing'];

    private readonly bool $onlyActive;

    /**
     * @param  array<string, string|null>  $values
     */
    protected function __construct(array $values) {
        parent::__construct($values);

        $this->onlyActive = ($values['only_active'] ?? null) === '1';
    }

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }

    /** Hanya akun yang punya mutasi (opsi tampilan; tidak mengubah angka). */
    public function onlyActive(): bool {
        return $this->onlyActive;
    }

    public function toSummary(): array {
        $summary = parent::toSummary();
        if ($this->onlyActive) {
            $summary[__('report.filter.only_active')] = __('report.filter.only_active_value');
        }

        return $summary;
    }
}
