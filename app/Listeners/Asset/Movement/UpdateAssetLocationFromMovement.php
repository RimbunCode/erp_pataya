<?php

namespace App\Listeners\Asset\Movement;

use App\Enums\AssetMovementPurpose;
use App\Enums\FormStatus;
use App\Events\Asset\AssetMovementApproved;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetMovementItem;
use Illuminate\Support\Facades\DB;

class UpdateAssetLocationFromMovement {
    public function handle(AssetMovementApproved $event): void {
        DB::transaction(function () use ($event) {
            // Urut aset, urutan kunci yang sama dengan pembatalan.
            foreach ($event->movement->items->sortBy('asset_id') as $item) {
                $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($item->asset_id);
                $item->setRelation('asset', $asset);
                $this->applyToAsset($asset, $item, $event->movement->purpose);
            }
        });
    }

    private function applyToAsset(Asset $asset, AssetMovementItem $item, AssetMovementPurpose $purpose): void {
        $before = $asset->movementState();

        if ($item->target_location_id) {
            $asset->asset_location_id = $item->target_location_id;
        }
        // Pengembalian mengosongkan pemegang (keputusan pemilik produk 26 Desember 2026, no. 41), kecuali diisi pemegang baru.
        if ($item->to_custodian_id || $purpose === AssetMovementPurpose::RECEIPT) {
            $asset->custodian_id = $item->to_custodian_id;
        }

        $statusValues = array_map(fn (FormStatus $s) => $s->value, $asset->status ?? []);

        $statusValues = match ($purpose) {
            AssetMovementPurpose::ISSUE, AssetMovementPurpose::TRANSFER_AND_ISSUE => array_values(array_unique([...$statusValues, FormStatus::ISSUED->value])),
            AssetMovementPurpose::RECEIPT                                         => array_values(array_diff($statusValues, [FormStatus::ISSUED->value])),
            default                                                               => $statusValues,
        };

        $asset->status = array_map(fn (string $v) => FormStatus::from($v), $statusValues);
        $asset->save();

        // `sequence`: urutan penerapan per aset (diberikan di bawah kunci aset), dipakai pembatalan.
        $sequence = (int) AssetMovementItem::where('asset_id', $asset->id)->whereNotNull('applied_state')->get()->max('applied_state.sequence') + 1;
        $item->forceFill(['applied_state' => ['before' => $before, 'after' => $asset->movementState(), 'sequence' => $sequence]])->save();
    }
}
