<?php

namespace App\Services\Report;

use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pembangun deret waktu untuk grafik garis laporan (spec modul-laporan, Req 1.2,
 * 10.5, dan 12.5).
 *
 * Menerima builder yang sudah difilter dengan ReportFilter yang sama dengan tabel
 * dan KPI, lalu mengagregasi nilai per tanggal zona perusahaan. Tanggal tanpa baris tidak
 * dimunculkan, dan rentang tanpa data menghasilkan deret kosong, bukan error.
 */
final class ReportTimeSeries {
    /**
     * @param  string  $dateColumn  kolom tanggal (sudah pasti ada di view/tabel sumber)
     * @param  string  $valueExpression  ekspresi SQL yang dijumlahkan per tanggal
     * @return list<array{date: string, value: float}>
     */
    public function build(Builder $query, string $dateColumn, string $valueExpression): array {
        $timezone = app(FiscalPeriodService::class)->companyTimezone();
        $storage  = (string) config('app.timezone');

        // Dijumlahkan per instan di SQL, lalu per hari zona perusahaan di PHP: `CONVERT_TZ` butuh tabel zona MySQL dan
        // tidak ada di SQLite.
        return $query
            ->selectRaw("{$dateColumn} AS period, COALESCE(SUM({$valueExpression}), 0) AS total")
            ->groupBy('period')
            ->orderBy('period')
            ->toBase()
            ->get()
            ->groupBy(fn ($row) => $row->period === null ? '' : CarbonImmutable::parse($row->period, $storage)->setTimezone($timezone)->toDateString())
            ->map(fn ($rows, $day) => ['date' => (string) $day, 'value' => (float) $rows->sum('total')])
            ->values()
            ->all();
    }
}
