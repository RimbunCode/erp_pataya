<?php

namespace Tests\Feature\Inventory;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** Pilihan gudang tujuan transfer bagi pengguna yang dibatasi cabang. */
class TransferTargetWarehouseLookupTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private User $limited;
    private Branch $active;
    private Warehouse $owned;
    private Warehouse $unowned;
    private Warehouse $disabled;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([StockEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
        $this->active                                   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $branches                                       = [Branch::create(['name' => 'Cabang B', 'code' => 'CB']), Branch::create(['name' => 'Cabang C', 'code' => 'CC']), Branch::create(['name' => 'Cabang D', 'code' => 'CD'])];
        [$this->owned, $this->unowned, $this->disabled] = array_map(fn (Branch $branch) => WarehouseFactory::new()->create(['branch_id' => $branch->id]), $branches);
        $this->limited                                  = User::factory()->create();
        $this->limited->branches()->attach([$this->active->id, $branches[0]->id, $branches[2]->id]);
        $branches[2]->forceFill(['is_disabled' => true])->saveQuietly();
        BranchScopeCache::forget();
    }

    public function test_the_target_picker_lists_usable_branches_only(): void {
        foreach (['model' => [], 'model.selectData' => []] as $route => $extra) {
            $this->lookup($route, $extra)->assertOk()->assertJsonFragment(['id' => $this->owned->id])
                ->assertJsonMissing(['id' => $this->unowned->id])->assertJsonMissing(['id' => $this->disabled->id]);
        }
        // Daftar kosong dari klien tidak membatalkan pilihan lintas cabang.
        $this->lookup('model', ['with' => [], 'fields' => []])->assertJsonFragment(['id' => $this->owned->id]);
        $this->lookup('model', ['id' => $this->owned->id])->assertOk()->assertJsonFragment(['id' => $this->owned->id]);
        $this->lookup('model', ['id' => $this->unowned->id])->assertOk()->assertJsonMissing(['id' => $this->unowned->id]);
    }

    public function test_other_requests_stay_in_the_active_branch(): void {
        foreach (['model', 'model.selectData'] as $route) {
            $this->lookup($route, ['includeGlobalBranch' => false])->assertOk()->assertJsonMissing(['id' => $this->owned->id]);
            $this->lookup($route, ['columns' => ['pic']])->assertOk()->assertJsonMissing(['id' => $this->owned->id]);
            $this->lookup($route, ['with' => ['branch']])->assertOk()->assertJsonMissing(['id' => $this->owned->id]);
            $this->lookup($route, ['cacheMode' => true])->assertOk()->assertJsonMissing(['id' => $this->owned->id]);
            $this->lookup($route, [], ['select' => true, 'read' => true])->assertOk()->assertJsonMissing(['id' => $this->owned->id]);
        }
    }

    public function test_saving_a_transfer_accepts_the_same_targets_as_the_picker(): void {
        $inventory = $this->makeInventoryFixture();
        $source    = WarehouseFactory::new()->create(['branch_id' => $this->active->id]);
        $payload   = fn (string $target) => [
            'date'  => now()->toDateString(), 'type' => 'item_transfer',
            'items' => [[
                'id'               => 'baris-1', 'item' => ['id' => $inventory['variant']->id], 'quantity' => 1,
                'unit'             => ['id' => $inventory['itemUnit']->id], 'basic_rate' => 1000, 'conversion_factor' => 1,
                'source_warehouse' => ['id' => $source->id], 'target_warehouse' => ['id' => $target],
            ]],
        ];
        $actions = ['select' => true, 'read' => true, 'create' => true];

        $this->actAsLimited($actions)->withCookie('lang', 'en')->postJson(route('stockEntries.store'), $payload($this->unowned->id))
            ->assertStatus(422)->assertJsonValidationErrors('items.0.target_warehouse.id');
        $this->actAsLimited($actions)->post(route('stockEntries.store'), $payload($this->owned->id))->assertSessionHasNoErrors();
        $this->assertSame(1, StockEntry::withoutGlobalScopes()->count());
    }

    public function test_a_saved_target_of_another_usable_branch_stays_visible_on_the_form(): void {
        $inventory = $this->makeInventoryFixture();
        $entry     = $this->makeStockEntry([FormStatus::DRAFT], 'item_transfer');
        $entry->forceFill(['branch_id' => $this->active->id])->saveQuietly();
        $entry->items()->create([
            'item_id'  => $inventory['variant']->id, 'item_unit_id' => $inventory['itemUnit']->id, 'conversion_factor' => 1,
            'quantity' => 1, 'target_warehouse_id' => $this->owned->id,
        ]);
        BranchScopeCache::forget();

        $this->withoutVite();
        $this->actAsLimited(['select' => true, 'read' => true])->get(route('stockEntries.show', $entry->id))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('stockEntry.items.0.target_warehouse.id', $this->owned->id)
            ->missing('stockEntry.items.0.target_warehouse.branch')->missing('stockEntry.items.0.target_warehouse.user_id'));

        // Jalur cetak (PDF dan surel) memakai batas yang sama.
        $document = StockEntry::withoutGlobalScopes()->findOrFail($entry->id)->load('items.targetWarehouse');
        $document->reloadTargetWarehouses();
        $target = $document->toArray()['items'][0]['target_warehouse'];
        $this->assertSame($this->owned->name, $target['name']);
        $this->assertArrayNotHasKey('branch', $target);
        $this->assertArrayNotHasKey('user_id', $target);
    }

    /** @param  array<string, bool>  $actions */
    private function actAsLimited(array $actions): static {
        $permissions = [StockEntry::class => [0 => [['model' => StockEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]]];

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->active->id])
            ->actingAs($this->limited);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, bool>  $actions
     */
    private function lookup(string $route, array $overrides = [], array $actions = ['select' => true, 'read' => true, 'create' => true]): TestResponse {
        return $this->actAsLimited($actions)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route($route), ['model' => Warehouse::class, 'includeGlobalBranch' => 'transferTarget', ...$overrides]);
    }
}
