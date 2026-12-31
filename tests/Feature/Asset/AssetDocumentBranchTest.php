<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Services\Asset\AssetMovementService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Perpindahan dan penyesuaian nilai memakai cabang asetnya (Aturan Cabang). */
class AssetDocumentBranchTest extends TestCase {
    use RefreshDatabase;

    public function test_movement_and_value_adjustment_take_the_asset_branch(): void {
        $branch   = Branch::create(['name' => 'Cabang Dokumen Aset', 'code' => 'CDA']);
        $location = AssetLocation::factory()->create(['branch_id' => $branch->id]);
        $asset    = Asset::factory()->create(['asset_location_id' => $location->id]);

        $adjustment = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'branch_id' => null]);
        $movement   = AssetMovement::factory()->create(['branch_id' => null]);
        AssetMovementItem::factory()->create(['asset_movement_id' => $movement->id, 'asset_id' => $asset->id]);
        $movement->syncBranchFromAssets();

        $this->assertSame($branch->id, $adjustment->branch_id);
        $this->assertSame($branch->id, $movement->fresh()->branch_id);
    }

    public function test_a_movement_with_assets_from_two_branches_is_refused_on_save_and_on_submit(): void {
        $assets = array_map(function (string $code): Asset {
            $branch   = Branch::create(['name' => "Cabang {$code}", 'code' => $code]);
            $location = AssetLocation::factory()->create(['branch_id' => $branch->id]);

            return Asset::factory()->create(['asset_location_id' => $location->id, 'status' => [FormStatus::ACTIVE]]);
        }, ['CDB', 'CDC']);
        $items = array_map(fn (Asset $asset): array => ['asset_id' => $asset->id], $assets);

        $this->assertRefused(fn () => app(AssetMovementService::class)->create(['purpose' => 'receipt', 'transaction_date' => '2026-06-01', 'items' => $items]));
        $this->assertSame(0, AssetMovement::withoutGlobalScope('branch')->count());

        $movement = AssetMovement::factory()->create(['purpose' => 'receipt', 'status' => [FormStatus::DRAFT]]);
        foreach ($assets as $asset) {
            AssetMovementItem::factory()->create([
                'asset_movement_id' => $movement->id, 'asset_id' => $asset->id, 'source_location_id' => $asset->asset_location_id, 'target_location_id' => null,
            ]);
        }
        $this->assertRefused(fn () => app(AssetMovementService::class)->submit($movement->fresh()));
    }

    private function assertRefused(Closure $action): void {
        try {
            $action();
            $this->fail('Aset dari dua cabang harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(__('asset/movement.mixed_source_branches'), $e->errors()['items'][0]);
        }
    }
}
