<?php

namespace Database\Seeders;

use App\Models\Finances\FiscalYear;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Tahun buku kalender (Januari sampai Desember, tahun pajak bawaan di Indonesia) untuk tahun ini dan tahun depan. Hanya pada
 * pemasangan yang tahun bukunya belum pernah dibuat atau yang memakai tahun kalender; tahun buku lain tidak disentuh.
 */
class FiscalYearSeeder extends Seeder {
    public function run(): void {
        $custom = FiscalYear::query()->get(['start_date', 'end_date'])
            ->contains(fn (FiscalYear $year): bool => $year->start_date->format('m-d') !== '01-01' || $year->end_date->format('m-d') !== '12-31');
        if ($custom) {
            return;
        }

        $periods = app(FiscalPeriodService::class);
        $year    = (int) substr($periods->businessDay(CarbonImmutable::now()), 0, 4);

        foreach ([$year, $year + 1] as $target) {
            $covered = FiscalYear::query()
                ->where('name', (string) $target)
                ->orWhere(fn ($query) => $query->whereDate('start_date', '<=', "{$target}-12-31")->whereDate('end_date', '>=', "{$target}-01-01"))
                ->exists();
            if (! $covered) {
                $periods->generateYear($target);
            }
        }
    }
}
