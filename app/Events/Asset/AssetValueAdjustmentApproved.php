<?php

namespace App\Events\Asset;

use App\Models\Asset\AssetValueAdjustment;
use Illuminate\Foundation\Events\Dispatchable;

class AssetValueAdjustmentApproved {
    use Dispatchable;

    public function __construct(
        public readonly AssetValueAdjustment $adjustment,
        public readonly \DateTimeInterface $transactionDate,
        /** Pengguna yang memicu posting; listener memeriksa izin periode soft close atas pengguna ini (mode antrean). */
        public readonly ?string $approvedById = null,
    ) {}
}
