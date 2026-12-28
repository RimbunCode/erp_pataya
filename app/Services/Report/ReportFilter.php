<?php

namespace App\Services\Report;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Kontrak filter dasar laporan. Kondisi populasi laporan ditulis hanya di sini;
 * jalur tabel (DataTableScope) dan jalur KPI sama-sama memanggil applyTo().
 */
abstract class ReportFilter {
    /**
     * Terapkan seluruh kondisi filter dasar ke builder.
     */
    abstract public function applyTo(Builder $query): Builder;

    /**
     * Ringkasan filter aktif (label => nilai) untuk header export dan isi Ticket.
     *
     * @return array<string, string>
     */
    abstract public function toSummary(): array;

    /**
     * Rentang tanggal atas kolom instan (UTC). Batas hari mengikuti zona waktu perusahaan (keputusan 3, 26 Desember 2026).
     */
    protected function whereDayRange(Builder $query, ?string $from, ?string $to, string $column = 'transaction_date'): Builder {
        $periods = app(FiscalPeriodService::class);

        return $query
            ->when($from, fn (Builder $q, string $day) => $q->where($column, '>=', $periods->storageDayStart($day)))
            ->when($to, fn (Builder $q, string $day) => $q->where($column, '<', $periods->storageDayStart($day, 1)));
    }
}
