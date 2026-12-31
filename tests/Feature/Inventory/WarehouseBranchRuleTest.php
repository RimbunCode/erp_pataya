<?php

namespace Tests\Feature\Inventory;

use App\Models\Core\Branch;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use App\Rules\UsableWarehouse;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Gudang pada dokumen harus di cabang yang boleh dipakai pengguna; pengguna cabang utama tidak dibatasi. */
class WarehouseBranchRuleTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Warehouse $own;
    private Warehouse $other;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        $this->branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $branchB       = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->own     = WarehouseFactory::new()->create(['branch_id' => $this->branchA->id]);
        $this->other   = WarehouseFactory::new()->create(['branch_id' => $branchB->id]);
    }

    private function passes(Branch $branch, Warehouse $warehouse): bool {
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);
        BranchScopeCache::forget();
        $this->actingAs($user);
        session(['currentBranch' => $branch->id]);

        return Validator::make(['w' => $warehouse->id], ['w' => [new UsableWarehouse]])->passes();
    }

    public function test_limited_user_uses_warehouses_of_own_branches_only(): void {
        $this->assertTrue($this->passes($this->branchA, $this->own));
        $this->assertFalse($this->passes($this->branchA, $this->other));
    }

    public function test_main_branch_user_is_not_limited(): void {
        $main = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);

        $this->assertTrue($this->passes($main, $this->other));
    }
}
