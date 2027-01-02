<?php

namespace App\Listeners\Asset\Rental;

use App\Enums\AssetMovementPurpose;
use App\Events\Asset\AssetRentalReturnApproved;
use App\Models\Asset\Asset;
use App\Models\Inventory\DeliveryNoteItem;
use App\Services\Asset\AssetMovementService;
use Illuminate\Support\Facades\DB;

class ReturnAssetFromRent {
    public function __construct(private AssetMovementService $assetMovementService) {}

    public function handle(AssetRentalReturnApproved $event): void {
        DB::transaction(function () use ($event): void {
            $line = $event->line;
            // Urutan kunci sama dengan `MarkAssetSoldFromDelivery`: aset, lalu baris DN.
            $asset = Asset::withoutGlobalScope('branch')->whereKey($line->asset_id)->lockForUpdate()->firstOrFail();
            if (DeliveryNoteItem::query()->whereKey($line->getKey())->lockForUpdate()->value('processed_at') !== null) {
                return;
            }

            $line->setRelation('asset', $asset);
            $asset->removeRentedQuantity($line->quantity);
            $this->assetMovementService->createFromRentalSale($line, AssetMovementPurpose::RETURN_FROM_RENT);
            $line->update(['processed_at' => now()]);
        });
    }
}
