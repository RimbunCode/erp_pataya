<?php

namespace Tests\Feature\Inventory;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

class ItemVariantStockInfoTest extends TestCase {
    use InsertsReportData, RefreshDatabase;

    private User $user;
    private string $own;
    private string $other;

    protected function setUp(): void {
        parent::setUp();
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $this->own   = $this->reportBranch(false);
        $this->other = $this->reportBranch(false);
        $this->user  = User::factory()->create();
        $this->user->branches()->sync([$this->own]);
        BranchScopeCache::forget();
    }

    /** @param  array<class-string, array<string, bool>>  $grants */
    private function info(array $grants, string $warehouseId): TestResponse {
        $permissions = [];
        foreach ($grants as $model => $actions) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }

        return $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->own])
            ->postJson(route('itemVariants.info'), ['data' => [[
                'id'               => 'row',
                'item'             => ['id' => $this->reportItemVariant()],
                'source_warehouse' => ['id' => $warehouseId],
            ]]]);
    }

    public function test_requires_item_or_sales_order_permission(): void {
        $this->info([], $this->reportWarehouse($this->own))->assertForbidden();
    }

    public function test_item_variant_reader_gets_stock_of_a_usable_branch(): void {
        $this->info([ItemVariant::class => ['select' => true]], $this->reportWarehouse($this->own))
            ->assertOk()->assertJsonPath('row.available_stock', 0);
    }

    public function test_sales_order_author_gets_stock_of_a_usable_branch(): void {
        $this->info([SalesOrder::class => ['create' => true]], $this->reportWarehouse($this->own))->assertOk();
    }

    public function test_warehouse_of_an_unusable_branch_is_not_found(): void {
        $this->info([SalesOrder::class => ['create' => true]], $this->reportWarehouse($this->other))->assertNotFound();
    }

    public function test_main_branch_user_is_not_limited(): void {
        $this->user->branches()->sync([Branch::create(['name' => 'Utama', 'code' => 'UTM', 'is_main_branch' => true])->id]);
        BranchScopeCache::forget();

        $this->info([SalesOrder::class => ['write' => true]], $this->reportWarehouse($this->other))->assertOk();
    }
}
