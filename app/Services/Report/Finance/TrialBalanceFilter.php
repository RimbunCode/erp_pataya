<?php

namespace App\Services\Report\Finance;

use Illuminate\Database\Eloquent\Builder;

/**
 * Filter Trial Balance (Finance Fase 5, Task 3.2). Populasinya seluruh baris sampai akhir rentang: baris sebelum
 * `date_from` membentuk saldo awal (Requirement 2.2), jadi `applyTo` tidak membatasi dari bawah.
 */
final class TrialBalanceFilter extends FinanceReportFilter {
    /** Kunci parameter query yang menentukan populasi baris. */
    public const KEYS = self::BASE_KEYS;

    /** Seluruh kunci yang dibaca halaman dan ekspor: populasi ditambah opsi tampilan (Requirement 2.3). */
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

    /** Hanya akun yang punya saldo awal atau mutasi (opsi tampilan; tidak mengubah angka). */
    public function onlyActive(): bool {
        return $this->onlyActive;
    }

    public function applyTo(Builder $query): Builder {
        return $this->applyScope($this->applyEnd($query));
    }

    public function toSummary(): array {
        $summary = parent::toSummary();
        if ($this->onlyActive) {
            $summary[__('report.filter.only_active')] = __('report.filter.only_active_value');
        }

        return $summary;
    }
}
