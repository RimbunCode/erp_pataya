<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter Laba Rugi (Finance Fase 5, Task 5.1 dan 5.3, Requirement 1.5 dan 4.3): rentang laporan ditambah satu rentang
 * pembanding. Tanpa tanggal maupun periode, rentangnya dari awal tahun fiskal yang mencakup hari ini sampai hari ini
 * (tanpa awal bila tidak ada tahun fiskal).
 */
final class IncomeStatementFilter extends FinanceReportFilter {
    /** Kunci parameter query yang menentukan populasi baris. */
    public const KEYS = [...self::BASE_KEYS, 'compare_from', 'compare_to'];

    /** Seluruh kunci yang dibaca halaman dan ekspor. */
    public const REQUEST_KEYS = [...self::KEYS, 'only_active'];

    private readonly ?DateRange $comparison;
    private readonly bool $onlyActive;
    private readonly bool $defaultRange;

    /**
     * @param  array<string, string|null>  $values
     */
    protected function __construct(array $values) {
        $this->defaultRange = self::value($values, 'fiscal_period_id') === null && self::value($values, 'date_from') === null && self::value($values, 'date_to') === null;
        if ($this->defaultRange) {
            $today               = app(FiscalPeriodService::class)->businessDay(now());
            $values['date_from'] = ReportFiscalYear::startCovering($today);
            $values['date_to']   = $today;
        }
        parent::__construct($values);

        $from = $this->day($values, 'compare_from');
        $to   = $this->day($values, 'compare_to');
        if ($from !== null && $to !== null && $from > $to) {
            throw ValidationException::withMessages(['compare_to' => __('validation.after_or_equal', ['attribute' => 'compare_to', 'date' => 'compare_from'])]);
        }
        $this->comparison = $from === null && $to === null ? null : new DateRange($from, $to);
        $this->onlyActive = ($values['only_active'] ?? null) === '1';
    }

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }

    /**
     * Isian tanggal yang memakai nilai bawaan, untuk ditampilkan di halaman tanpa disimpan. Tanpa tahun fiskal,
     * rentang bawaan tidak punya awal.
     *
     * @return array<string, string>
     */
    public function defaults(): array {
        return $this->defaultRange ? array_filter(['date_from' => $this->range()->from, 'date_to' => $this->range()->to]) : [];
    }

    /** Rentang pembanding; null bila tidak dibandingkan. */
    public function comparison(): ?DateRange {
        return $this->comparison;
    }

    /** Hanya akun yang punya mutasi (opsi tampilan; tidak mengubah angka). */
    public function onlyActive(): bool {
        return $this->onlyActive;
    }

    public function applyTo(Builder $query): Builder {
        return $this->applyScope($this->applyStart($this->applyEnd($query)));
    }

    public function toSummary(): array {
        $summary = parent::toSummary();
        if ($this->comparison?->from !== null) {
            $summary[__('report.filter.compare_from')] = $this->comparison->from;
        }
        if ($this->comparison?->to !== null) {
            $summary[__('report.filter.compare_to')] = $this->comparison->to;
        }
        if ($this->onlyActive) {
            $summary[__('report.filter.only_active')] = __('report.filter.only_active_value');
        }

        return $summary;
    }
}
