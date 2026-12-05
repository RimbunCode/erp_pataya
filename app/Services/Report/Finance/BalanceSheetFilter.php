<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter Neraca (Finance Fase 5, Task 5.2-5.3, Requirement 5.1 dan 5.5): tanggal laporan (per tanggal, atau akhir periode
 * fiskal yang dipilih, tidak boleh keduanya; tanpa keduanya hari ini) dan satu tanggal pembanding. Neraca tidak punya awal rentang, jadi
 * `date_from`/`date_to` tidak dibaca.
 */
final class BalanceSheetFilter extends FinanceReportFilter {
    /** Kunci parameter query yang menentukan populasi baris. */
    public const KEYS = ['fiscal_period_id', 'as_of', 'compare_as_of', 'branch_id', 'currency', 'include_legacy'];

    /** Seluruh kunci yang dibaca halaman dan ekspor. */
    public const REQUEST_KEYS = [...self::KEYS, 'only_active'];

    private readonly ?string $compareAsOf;
    private readonly bool $onlyActive;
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
        parent::__construct(array_replace($values, ['date_from' => null, 'date_to' => $asOf]));

        $this->compareAsOf = $this->day($values, 'compare_as_of');
        $this->onlyActive  = ($values['only_active'] ?? null) === '1';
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

    public function compareAsOf(): ?string {
        return $this->compareAsOf;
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

    /** Hanya akun yang saldonya tidak nol (opsi tampilan; tidak mengubah angka). */
    public function onlyActive(): bool {
        return $this->onlyActive;
    }

    public function applyTo(Builder $query): Builder {
        return $this->applyScope($this->applyEnd($query));
    }

    public function toSummary(): array {
        $summary = parent::toSummary();
        unset($summary[__('report.filter.date_from')], $summary[__('report.filter.date_to')]);
        $summary = [__('report.filter.as_of') => $this->asOf()] + $summary;

        if ($this->compareAsOf !== null) {
            $summary[__('report.filter.compare_as_of')] = $this->compareAsOf;
        }
        if ($this->onlyActive) {
            $summary[__('report.filter.only_active')] = __('report.filter.only_with_balance');
        }

        return $summary;
    }
}
