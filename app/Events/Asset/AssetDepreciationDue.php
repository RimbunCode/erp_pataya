<?php

namespace App\Events\Asset;

use App\Models\Asset\AssetDepreciationSchedule;
use Illuminate\Foundation\Events\Dispatchable;

class AssetDepreciationDue {
    use Dispatchable;

    public function __construct(
        public readonly AssetDepreciationSchedule $schedule,
        public readonly \DateTimeInterface $transactionDate,
        /** Pengguna yang memicu posting (ulangan dari Status Posting); kosong untuk perintah terjadwal. */
        public readonly ?string $approvedById = null,
        /** Keterangan jurnal; terisi penanda catch-up bila jadwal dikejar ke periode terbuka (Task 11.2). */
        public readonly ?string $description = null,
    ) {}
}
