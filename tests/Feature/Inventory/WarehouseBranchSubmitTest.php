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
use App\Rules\UsableWarehouse;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** Gudang diperiksa ulang saat ajukan, juga untuk draft yang disimpan pengguna lain. */
class WarehouseBranchSubmitTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([StockEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
    }

    public function test_limited_user_cannot_submit_a_draft_using_a_warehouse_of_another_branch(): void {
        $inventory = $this->makeInventoryFixture();
        $branch    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $user      = User::factory()->create();
        $user->branches()->attach($branch->id);
        BranchScopeCache::forget();

        $entry = $this->makeStockEntry([FormStatus::DRAFT], 'item_receipt');
        $entry->forceFill(['branch_id' => $branch->id])->saveQuietly();
        $entry->items()->create([
            'item_id'  => $inventory['variant']->id, 'item_unit_id' => $inventory['itemUnit']->id, 'conversion_factor' => 1,
            'quantity' => 1, 'target_warehouse_id' => $inventory['warehouse']->id,
        ]);
        $permissions = [StockEntry::class => [0 => [['model' => StockEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'submit' => true]]]]];

        $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $branch->id])
            ->withCookie('lang', 'en')->actingAs($user)
            ->putJson(route('stockEntries.submit', $entry->id))
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame([FormStatus::DRAFT], $entry->fresh()->status);

        // Pemeriksaan ulang di bawah kunci memakai aturan yang sama.
        $this->expectException(ValidationException::class);
        DB::transaction(fn () => UsableWarehouse::assertDocument($entry->fresh(), locked: true));
    }
}
