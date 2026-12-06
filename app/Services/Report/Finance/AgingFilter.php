<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter umur piutang/utang (Finance Fase 5, Task 7.1, Requirement 7.1): tanggal laporan (per tanggal, atau akhir periode
 * fiskal yang dipilih, tidak boleh keduanya; tanpa keduanya hari ini), cabang, dan mata uang (hanya mata uang dasar).
 * Tidak ada pilihan jurnal legacy: sub-ledger pihak selalu memuatnya.
 */
final class AgingFilter extends FinanceReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = ['fiscal_period_id', 'as_of', 'branch_id', 'currency'];

    private readonly bool $defaultAsOf;

    /**
     * @param  array<string, string|null>  $values
     */
    protected function __construct(array $values) {
        $asOf   = $this->day($values, 'as_of');
        $period = self::value($values, 'fiscal_period_id');
        if ($asOf !== null && $period !== null) {
            throw ValidationException::withMessages(['as_of' => __('report.filter.as_of_with_period')]);
        }
        $this->defaultAsOf = $asOf === null && $period === null;
        if ($this->defaultAsOf) {
            $asOf = app(FiscalPeriodService::class)->businessDay(now());
        }
        parent::__construct(array_replace($values, ['date_from' => null, 'date_to' => $asOf, 'include_legacy' => null]));
    }

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self($values);
    }

    /** Tanggal laporan (`Y-m-d` zona perusahaan). */
    public function asOf(): string {
        return (string) parent::range()->to;
    }

    /**
     * Isian tanggal yang memakai nilai bawaan, untuk ditampilkan di halaman tanpa disimpan.
     *
     * @return array<string, string>
     */
    public function defaults(): array {
        return $this->defaultAsOf ? ['as_of' => $this->asOf()] : [];
    }

    /** Seluruh baris sampai tanggal laporan, juga bila tanggalnya berasal dari periode fiskal. */
    public function range(): DateRange {
        return new DateRange(to: $this->asOf());
    }

    public function applyTo(Builder $query): Builder {
        return $this->applyScope($this->applyEnd($query));
    }

    public function toSummary(): array {
        $summary = parent::toSummary();
        unset($summary[__('report.filter.date_from')], $summary[__('report.filter.date_to')]);

        return [__('report.filter.as_of') => $this->asOf()] + $summary;
    }
}
