<?php

namespace App\Services\Asset\Depreciation;

use App\Models\Asset\Asset;
use Carbon\Carbon;

/** Periode jadwal penyusutan: dihitung dari tanggal mulai, jadi akhir bulan tidak bergeser (31 Jan, 28 Feb, 31 Mar). */
trait SplitsDepreciationPeriods {
    private function periodDate(Asset $asset, int $period): Carbon {
        return Carbon::parse($asset->depreciation_start_date ?? $asset->available_for_use_date)
            ->addMonthsNoOverflow((int) $asset->frequency_of_depreciation * $period);
    }

    /** Tarif WDV diisi per tahun (persen); tarif satu periode mengikuti frekuensinya, tidak melewati 100%. */
    private function periodRate(Asset $asset): float {
        return min(1.0, (float) $asset->rate_of_depreciation / 100 * (int) $asset->frequency_of_depreciation / 12);
    }

    /** Dibulatkan dua langkah: sisa hitungan float (48870,374999...) tidak boleh menurunkan nilai setengah sen. */
    private function bookValueShare(float $bookValue, float $rate): float {
        return round(round($bookValue * $rate, 6), 2);
    }

    /** @return list<int> nomor periode (mulai 0) yang belum dibukukan di saldo awal */
    private function pendingPeriods(Asset $asset): array {
        $booked = max(0, (int) $asset->opening_number_of_booked_depreciations);
        $total  = (int) $asset->total_number_of_depreciations;

        return $booked < $total ? range($booked, $total - 1) : [];
    }
}
