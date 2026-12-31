<?php

namespace Tests\Feature\Inventory;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/** Total stok di halaman Item mengikuti cabang gudang. */
class ItemTotalStockBranchTest extends TestCase {
    use InsertsReportData, RefreshDatabase;

    public function test_total_counts_only_the_active_branch_unless_it_is_the_main_branch(): void {
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $this->withoutVite();
        Item::initPermissions();

        $own       = $this->reportBranch(false);
        $main      = $this->reportBranch(true);
        $variantId = $this->reportItemVariant();
        $unitId    = $this->reportItemUnit($variantId);
        foreach ([$own => 3, $this->reportBranch(false) => 5] as $branch => $quantity) {
            $this->reportInsertRow('stocks', [
                'id'                => (string) Str::ulid(),
                'item_variant_id'   => $variantId,
                'warehouse_id'      => $this->reportWarehouse($branch),
                'item_unit_id'      => $unitId,
                'quantity'          => $quantity,
                'conversion_factor' => 1,
                'is_example'        => 0,
            ]);
        }
        $item = ItemVariant::findOrFail($variantId)->item_id;

        foreach ([[$own, 3.0], [$main, 8.0]] as [$active, $total]) {
            $user = User::factory()->create();
            $user->branches()->sync([$active]);
            BranchScopeCache::forget();

            $variants = $this->actingAs($user)
                ->withSession([
                    'permissions'         => [Item::class => [0 => [['model' => Item::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]],
                    'permissions_version' => '0|0|0|0',
                    'currentBranch'       => $active,
                ])
                ->get(route('items.show', $item), [
                    'X-Inertia'                   => 'true',
                    'X-Inertia-Partial-Component' => 'Inventory/Items/Show',
                    'X-Inertia-Partial-Data'      => 'variants',
                ])
                ->assertOk()
                ->json('props.variants');

            $this->assertEquals($total, $variants[0]['total_stock']);
            $this->assertArrayNotHasKey('stocks', $variants[0]);
        }
    }
}
