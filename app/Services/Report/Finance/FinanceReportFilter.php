<?php

namespace App\Services\Report\Finance;

use App\Models\Core\Branch;
use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\ReportFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Filter bersama laporan keuangan (Finance Fase 5, Task 3.2, Requirement 1.5): rentang tanggal atau periode fiskal (tidak boleh keduanya),
 * cabang (dibatasi cabang pengguna), mata uang tampilan, dan opsi jurnal legacy tak seimbang. Tanggal adalah hari
 * kalender zona perusahaan. `applyTo` bekerja pada builder `LedgerLineRow`.
 */
abstract class FinanceReportFilter extends ReportFilter {
    /** Kunci parameter query yang dibaca semua laporan keuangan. */
    public const BASE_KEYS = ['date_from', 'date_to', 'fiscal_period_id', 'branch_id', 'currency', 'include_legacy'];

    private readonly DateRange $range;
    private readonly ?string $fiscalPeriodName;
    private readonly ?string $branchId;
    private readonly ?string $currency;
    private readonly bool $includeLegacyUnbalanced;
    private readonly bool $includeClosing;

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     *
     * @throws ValidationException bila tanggal, periode, atau mata uang tidak sah
     */
    protected function __construct(array $values) {
        $this->includeLegacyUnbalanced = ($values['include_legacy'] ?? null) !== '0';
        // Jurnal penutup tahun buku dikecualikan dari isi Laba Rugi, mutasi Neraca Saldo, dan Arus Kas kecuali dipilih (Requirement 6.7).
        $this->includeClosing = ($values['include_closing'] ?? null) === '1';
        // Cabang selalu disaring lewat hak pengguna, apa pun isi request atau sesi filter.
        $this->branchId = app(FinanceBranchScope::class)->resolve(self::value($values, 'branch_id'));
        $this->currency = $this->resolveCurrency(self::value($values, 'currency'));

        $periodId = self::value($values, 'fiscal_period_id');
        if ($periodId !== null) {
            // Tidak ada yang diabaikan diam-diam: pengguna tidak boleh salah membaca rentang.
            foreach (['date_from', 'date_to'] as $key) {
                if (self::value($values, $key) !== null) {
                    throw ValidationException::withMessages([$key => __('report.filter.period_with_dates')]);
                }
            }
            $period = FiscalPeriod::query()->find($periodId);
            if ($period === null) {
                throw ValidationException::withMessages(['fiscal_period_id' => __('validation.exists', ['attribute' => 'fiscal_period_id'])]);
            }
            $this->fiscalPeriodName = $period->name;
            $this->range            = new DateRange($period->start_date->toDateString(), $period->end_date->toDateString());

            return;
        }

        $this->fiscalPeriodName = null;
        $from                   = $this->day($values, 'date_from');
        $to                     = $this->day($values, 'date_to');
        if ($from !== null && $to !== null && $from > $to) {
            throw ValidationException::withMessages(['date_to' => __('validation.after_or_equal', ['attribute' => __('report.filter.date_to'), 'date' => __('report.filter.date_from')])]);
        }
        $this->range = new DateRange($from, $to);
    }

    public function range(): DateRange {
        return $this->range;
    }

    /** Cabang efektif; null = semua cabang. */
    public function branchId(): ?string {
        return $this->branchId;
    }

    /** Mata uang tampilan; saat ini hanya mata uang dasar (null bila tidak dipilih). Tidak mengubah populasi baris. */
    public function currency(): ?string {
        return $this->currency;
    }

    public function includeLegacyUnbalanced(): bool {
        return $this->includeLegacyUnbalanced;
    }

    /**
     * Opsi "sertakan jurnal penutup" (Finance Fase 6, Requirement 6.7): hanya dibaca laporan yang membuka opsinya (Laba Rugi,
     * Neraca Saldo, Arus Kas); laporan lain tidak punya kuncinya, jadi bernilai false.
     */
    public function includeClosing(): bool {
        return $this->includeClosing;
    }

    /** Cabang dan opsi legacy. */
    protected function applyScope(Builder $query): Builder {
        return $query
            ->when($this->branchId, fn (Builder $q, string $value) => $q->where($q->getModel()->qualifyColumn('branch_id'), $value))
            ->when(! $this->includeLegacyUnbalanced, fn (Builder $q) => $q->where('legacy_unbalanced', 0));
    }

    /** Batas atas rentang: baris sebelum awal hari sesudah `to`. */
    protected function applyEnd(Builder $query): Builder {
        return $query->when($this->range->to, fn (Builder $q, string $day) => $q->where('transaction_date', '<', app(FiscalPeriodService::class)->storageDayStart($day, 1)));
    }

    /** Batas bawah rentang. */
    protected function applyStart(Builder $query): Builder {
        return $query->when($this->range->from, fn (Builder $q, string $day) => $q->where('transaction_date', '>=', app(FiscalPeriodService::class)->storageDayStart($day)));
    }

    public function toSummary(): array {
        $summary = [];

        if ($this->fiscalPeriodName !== null) {
            $summary[__('report.filter.fiscal_period')] = $this->fiscalPeriodName;
        }
        if ($this->range->from !== null) {
            $summary[__('report.filter.date_from')] = $this->range->from;
        }
        if ($this->range->to !== null) {
            $summary[__('report.filter.date_to')] = $this->range->to;
        }
        if ($this->branchId !== null) {
            $summary[__('report.filter.branch')] = (string) (Branch::query()->withoutGlobalScope('country')->select(['id', 'name'])->find($this->branchId)?->name ?? $this->branchId);
        }
        if ($this->currency !== null) {
            $summary[__('report.filter.currency')] = $this->currency;
        }
        if (! $this->includeLegacyUnbalanced) {
            $summary[__('report.filter.legacy_unbalanced')] = __('report.filter.excluded');
        }
        if ($this->includeClosing) {
            $summary[__('report.filter.closing_journals')] = __('report.filter.included');
        }

        return $summary;
    }

    /**
     * @param  array<string, string|null>  $values
     */
    protected static function value(array $values, string $key): ?string {
        $value = $values[$key] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * @param  array<string, string|null>  $values
     */
    protected function day(array $values, string $key): ?string {
        $day = self::value($values, $key);
        if ($day !== null && ! DateRange::isDay($day)) {
            throw ValidationException::withMessages([$key => __('validation.date_format', ['attribute' => $key, 'format' => 'Y-m-d'])]);
        }

        return $day;
    }

    /**
     * Angka laporan hanya tersedia dalam mata uang dasar. Mata uang lain ditolak agar angka dasar tidak pernah tampil
     * berlabel mata uang lain (menunggu keputusan pemilik produk soal arti "mata uang (tampilan)").
     */
    private function resolveCurrency(?string $currency): ?string {
        if ($currency === null) {
            return null;
        }
        if ($currency !== app(JournalService::class)->baseCurrency()[0]) {
            throw ValidationException::withMessages(['currency' => __('validation.in', ['attribute' => 'currency'])]);
        }

        return $currency;
    }
}
