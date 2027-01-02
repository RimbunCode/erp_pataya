<?php

namespace App\Listeners\Asset\Rental;

use App\Enums\AssetMovementPurpose;
use App\Events\Asset\AssetSoldViaDelivery;
use App\Models\Asset\Asset;
use App\Models\Inventory\DeliveryNoteItem;
use App\Services\Asset\AssetMovementService;
use Illuminate\Support\Facades\DB;

class MarkAssetSoldFromDelivery {
    public function __construct(private AssetMovementService $assetMovementService) {}

    public function handle(AssetSoldViaDelivery $event): void {
        DB::transaction(function () use ($event): void {
            $line = $event->line;
            // Urutan kunci: header SO, baris SO (keduanya sudah dikunci persetujuan Delivery Note), aset, baris DN.
            $asset = Asset::withoutGlobalScope('branch')->whereKey($line->asset_id)->lockForUpdate()->firstOrFail();
            if (DeliveryNoteItem::query()->whereKey($line->getKey())->lockForUpdate()->value('processed_at') !== null) {
                return;
            }

            $line->setRelation('asset', $asset);
            $asset->addSoldQuantity($line->quantity);
            $this->assetMovementService->createFromRentalSale($line, AssetMovementPurpose::SELL);
            $line->update(['processed_at' => now()]);
        });
    }
}
