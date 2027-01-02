<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\User\User;
use App\Services\Asset\AssetMovementService;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\Lookup\LookupGuard;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        // Tanpa seri kode, simpan gagal lebih dulu dengan pesan lain.
        foreach ([FormatingSeries::class, AssetMovement::class] as $model) {
            $model::initPermissions();
        }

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

    public function test_the_migration_fills_a_movement_with_its_source_branch(): void {
        $locations = array_map(function (string $code): AssetLocation {
            $branch = Branch::create(['name' => "Cabang {$code}", 'code' => $code]);

            return AssetLocation::factory()->create(['branch_id' => $branch->id]);
        }, ['CDD', 'CDE']);
        // Aset sudah berada di tujuan; perpindahannya berasal dari lokasi pertama.
        $asset    = Asset::factory()->create(['asset_location_id' => $locations[1]->id]);
        $movement = AssetMovement::factory()->create(['branch_id' => null]);
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id, 'asset_id' => $asset->id,
            'source_location_id' => $locations[0]->id, 'target_location_id' => $locations[1]->id,
        ]);

        (require database_path('migrations/2026_12_31_200002_fill_branch_on_asset_movements_and_value_adjustments.php'))->up();

        $this->assertSame($locations[0]->branch_id, DB::table('asset_movements')->where('id', $movement->id)->value('branch_id'));
    }

    public function test_the_generic_lookup_of_movement_rows_follows_the_movement_branch(): void {
        [$own, $other] = array_map(fn (string $code): Branch => Branch::create(['name' => "Cabang {$code}", 'code' => $code]), ['CDF', 'CDG']);
        foreach ([$own, $other] as $branch) {
            $movement = AssetMovement::factory()->create(['branch_id' => $branch->id]);
            AssetMovementItem::factory()->create(['asset_movement_id' => $movement->id]);
        }
        $user = User::factory()->create();
        $user->branches()->attach($own->id);
        BranchScopeCache::forget();
        $this->actingAs($user);
        session(['currentBranch' => $own->id]);
        LookupGuard::activate(request());

        $rows = AssetMovementItem::query()->get();

        $this->assertCount(1, $rows);
        $this->assertSame($own->id, DB::table('asset_movements')->where('id', $rows->first()->asset_movement_id)->value('branch_id'));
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
