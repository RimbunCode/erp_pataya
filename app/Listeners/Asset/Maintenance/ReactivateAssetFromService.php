<?php

namespace App\Listeners\Asset\Maintenance;

use App\Events\Asset\AssetServiceCompleted;
use App\Services\Asset\AssetServiceService;

class ReactivateAssetFromService {
    public function __construct(private AssetServiceService $assetServiceService) {}

    public function handle(AssetServiceCompleted $event): void {
        $this->assetServiceService->releaseAssetOf($event->assetService);
    }
}
