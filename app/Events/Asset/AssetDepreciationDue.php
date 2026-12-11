<?php

namespace App\Events\Asset;

use App\Models\Asset\AssetDepreciationSchedule;
use Illuminate\Foundation\Events\Dispatchable;

class AssetDepreciationDue {
    use Dispatchable;

    /**
     * Penanda catch-up pada keterangan jurnal: kode aset, tanggal jadwal asli, dan penyebab (`hard_closed`, `soft_closed`,
     * `no_period`). Jadwal aslinya tetap tercatat di `schedule_date` baris jadwal.
     */
    public static function catchUpNote(AssetDepreciationSchedule $schedule, string $reason): string {
        return __('asset/depreciationCatchUp.note', [
            'asset'  => (string) ($schedule->asset?->code ?: $schedule->asset?->asset_name ?: $schedule->asset_id),
            'date'   => $schedule->schedule_date->toDateString(),
            'reason' => __('asset/depreciationCatchUp.reasons.' . $reason),
        ]);
    }

    public function __construct(
        public readonly AssetDepreciationSchedule $schedule,
        public readonly \DateTimeInterface $transactionDate,
        /** Pengguna yang memicu posting (ulangan dari Status Posting); kosong untuk perintah terjadwal. */
        public readonly ?string $approvedById = null,
        /** Keterangan jurnal; terisi penanda catch-up bila jadwal dikejar ke periode terbuka (Task 11.2). */
        public readonly ?string $description = null,
    ) {}
}
