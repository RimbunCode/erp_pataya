<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter laporan atas satu rentang dengan satu rentang pembanding: Laba Rugi dan Arus Kas (Finance Fase 5, Task 5.1,
 * 5.3, dan 6.2; Requirement 1.5 dan 4.3). Tanpa tanggal maupun periode, rentangnya dari awal tahun fiskal yang mencakup
 * hari ini sampai hari ini (tanpa awal bila tidak ada tahun fiskal).
 */
abstract class ComparativePeriodFilter extends FinanceReportFilter {
    private readonly ?DateRange $comparison;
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
            throw ValidationException::withMessages(['compare_to' => __('validation.after_or_equal', ['attribute' => __('report.filter.compare_to'), 'date' => __('report.filter.compare_from')])]);
        }
        $this->comparison = $from === null && $to === null ? null : new DateRange($from, $to);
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

    /** Judul kolom sebuah rentang. */
    public static function periodLabel(DateRange $range): string {
        $key = match (true) {
            $range->from !== null && $range->to !== null => 'between',
            $range->to !== null                          => 'until',
            $range->from !== null                        => 'since',
            default                                      => 'all',
        };

        return __("report.finance.statement.period.{$key}", ['from' => $range->from, 'to' => $range->to]);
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

        return $summary;
    }
}
