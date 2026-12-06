<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter Rekap Pajak (Finance Fase 5, Task 8.1, Requirement 8 dan U-5-38): satu masa pajak (bulan kalender zona
 * perusahaan, `Y-m`; tanpa isian: bulan berjalan), cabang, dan mata uang (hanya mata uang dasar). Masa pajak adalah
 * bulan kalender, jadi periode fiskal dan rentang tanggal bebas tidak ditawarkan; aturan penolakan kombinasi keduanya
 * tidak berlaku di sini. Tidak ada pilihan jurnal legacy: rekap memuat semua baris pajak.
 *
 * Cabang diambil dari DOKUMEN sumber (faktur penjualan/pembelian), bukan dari baris jurnal, karena jurnal otomatis belum
 * membawa cabang (G1); aturannya sama untuk semua bagian laporan (U-5-26, U-5-38).
 */
final class TaxSummaryFilter extends FinanceReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = ['month', 'branch_id', 'currency'];

    private readonly string $month;
    private readonly bool $defaultMonth;

    /**
     * @param  array<string, string|null>  $values
     */
    protected function __construct(array $values) {
        $month = self::value($values, 'month');
        if ($month !== null && preg_match('/^(19|20|21)\d{2}-(0[1-9]|1[0-2])$/D', $month) !== 1) {
            throw ValidationException::withMessages(['month' => __('validation.date_format', ['attribute' => 'month', 'format' => 'Y-m'])]);
        }
        $this->defaultMonth = $month === null;
        $this->month        = $month ?? substr(app(FiscalPeriodService::class)->businessDay(now()), 0, 7);

        $first = "{$this->month}-01";
        $last  = CarbonImmutable::parse($first)->endOfMonth()->toDateString();
        parent::__construct(array_replace($values, ['date_from' => $first, 'date_to' => $last, 'fiscal_period_id' => null, 'include_legacy' => null]));
    }

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }

    /** Masa pajak, `Y-m`. */
    public function month(): string {
        return $this->month;
    }

    /** Hari pertama masa pajak (`Y-m-d` zona perusahaan). */
    public function firstDay(): string {
        return (string) $this->range()->from;
    }

    /** Hari terakhir masa pajak (`Y-m-d` zona perusahaan). */
    public function lastDay(): string {
        return (string) $this->range()->to;
    }

    /**
     * Isian bulan yang memakai nilai bawaan, untuk ditampilkan di halaman tanpa disimpan.
     *
     * @return array<string, string>
     */
    public function defaults(): array {
        return $this->defaultMonth ? ['month' => $this->month] : [];
    }

    /**
     * Baris pajak (berversi aturan) pada masa pajak. Pembatasan cabang dilakukan pembangun menurut dokumen sumber, bukan
     * di sini.
     */
    public function applyTo(Builder $query): Builder {
        $periods = app(FiscalPeriodService::class);
        $column  = $query->getModel()->qualifyColumn('transaction_date');

        return $query
            ->whereNotNull($query->getModel()->qualifyColumn('tax_rule_version_id'))
            ->where($column, '>=', $periods->storageDayStart($this->firstDay()))
            ->where($column, '<', $periods->storageDayStart($this->lastDay(), 1));
    }

    public function toSummary(): array {
        $summary = parent::toSummary();
        unset($summary[__('report.filter.date_from')], $summary[__('report.filter.date_to')]);

        return [__('report.filter.tax_month') => $this->month] + $summary;
    }
}
