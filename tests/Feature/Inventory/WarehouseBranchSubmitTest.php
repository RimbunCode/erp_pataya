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
use App\Models\Sales\InternalOrder;
use App\Models\User\User;
use App\Rules\UsableWarehouse;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\WarehouseFactory;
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

        $this->setUpFinanceFixtures([InternalOrder::class, StockEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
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
            ->assertStatus(422)->assertJsonValidationErrors('items.0.target_warehouse.id');

        $this->assertSame([FormStatus::DRAFT], $entry->fresh()->status);

        // Pemeriksaan ulang di bawah kunci memakai aturan yang sama.
        $this->expectException(ValidationException::class);
        DB::transaction(fn () => UsableWarehouse::assertDocument($entry->fresh(), locked: true));
    }

    public function test_the_source_warehouse_must_be_in_the_document_branch_even_for_a_main_branch_user(): void {
        $inventory = $this->makeInventoryFixture();
        $branch    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->actingAs($this->user);
        $entry = $this->makeStockEntry([FormStatus::DRAFT], 'item_issue');
        $entry->forceFill(['branch_id' => $branch->id])->saveQuietly();
        $entry->items()->create([
            'item_id'  => $inventory['variant']->id, 'item_unit_id' => $inventory['itemUnit']->id, 'conversion_factor' => 1,
            'quantity' => 1, 'source_warehouse_id' => $inventory['warehouse']->id,
        ]);

        try {
            UsableWarehouse::assertDocument($entry->fresh());
            $this->fail('Gudang sumber cabang lain harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.source_warehouse.id', $e->errors());
        }

        $entry->forceFill(['branch_id' => $this->branch->id])->saveQuietly();
        UsableWarehouse::assertDocument($entry->fresh());
    }

    public function test_saving_enforces_the_document_branch_and_updating_keeps_it(): void {
        $inventory = $this->makeInventoryFixture();
        $branch    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $other     = WarehouseFactory::new()->create(['branch_id' => $branch->id]);
        $this->user->branches()->attach($branch->id);
        BranchScopeCache::forget();
        $permissions = [StockEntry::class => [0 => [['model' => StockEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true]]]]];
        $as          = fn (string $branchId) => $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $branchId])
            ->withCookie('lang', 'en')->actingAs($this->user);
        $payload = fn (string $type, array $warehouses) => [
            'date'  => now()->toDateString(), 'type' => $type,
            'items' => [[
                'id'   => 'baris-1', 'item' => ['id' => $inventory['variant']->id], 'quantity' => 1,
                'unit' => ['id' => $inventory['itemUnit']->id], 'basic_rate' => 1000, 'conversion_factor' => 1, ...$warehouses,
            ]],
        ];

        $as($this->branch->id)->postJson(route('stockEntries.store'), $payload('item_issue', ['source_warehouse' => ['id' => $other->id]]))
            ->assertStatus(422)->assertJsonValidationErrors('items.0.source_warehouse.id');
        $this->assertSame(0, StockEntry::withoutGlobalScopes()->count());

        // Tujuan transfer boleh cabang lain yang boleh dipakai.
        $transfer                            = $payload('item_transfer', ['source_warehouse' => ['id' => $inventory['warehouse']->id], 'target_warehouse' => ['id' => $other->id]]);
        $transfer['items'][0]['description'] = 'Uraian baris';
        $as($this->branch->id)->post(route('stockEntries.store'), $transfer)->assertSessionHasNoErrors();
        $entry = StockEntry::withoutGlobalScopes()->sole();
        $this->assertSame('Uraian baris', $entry->items()->value('description'));

        // Pengguna cabang utama mengubah dari cabang lain: dokumen tidak berpindah.
        $transfer['items'][0]['id'] = $entry->items()->value('id');
        $as($branch->id)->put(route('stockEntries.update', $entry->id), $transfer)->assertSessionHasNoErrors();
        $this->assertSame($this->branch->id, $entry->fresh()->branch_id);
    }

    public function test_internal_order_keeps_its_branch_and_takes_source_warehouses_only_from_it(): void {
        $inventory = $this->makeInventoryFixture();
        $branch    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $other     = WarehouseFactory::new()->create(['branch_id' => $branch->id]);
        $this->user->branches()->attach($branch->id);
        BranchScopeCache::forget();
        $permissions = [InternalOrder::class => [0 => [['model' => InternalOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true]]]]];
        $as          = fn (string $branchId) => $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $branchId])
            ->withCookie('lang', 'en')->actingAs($this->user);
        $payload = fn (string $warehouseId, string $rowId = 'baris-1') => [
            'date'  => now()->toDateString(),
            'items' => [[
                'id'   => $rowId, 'item' => ['id' => $inventory['variant']->id], 'quantity' => 1,
                'unit' => ['id' => $inventory['itemUnit']->id], 'source_warehouse' => ['id' => $warehouseId],
            ]],
        ];

        $as($this->branch->id)->postJson(route('internalOrders.store'), $payload($other->id))
            ->assertStatus(422)->assertJsonValidationErrors('items.0.source_warehouse.id');
        $this->assertSame(0, InternalOrder::withoutGlobalScopes()->count());

        $withNotes                            = $payload($inventory['warehouse']->id);
        $withNotes['external_note']           = 'Catatan luar';
        $withNotes['items'][0]['description'] = 'Uraian baris';
        $as($this->branch->id)->post(route('internalOrders.store'), $withNotes)->assertSessionHasNoErrors();
        $order = InternalOrder::withoutGlobalScopes()->sole();
        $this->assertSame('Catatan luar', $order->external_note);
        $this->assertSame('Uraian baris', $order->items()->value('description'));

        // Pengguna cabang utama mengubah dari cabang lain: dokumen tidak berpindah.
        $as($branch->id)->put(route('internalOrders.update', $order->id), $payload($inventory['warehouse']->id, $order->items()->value('id')))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->branch->id, $order->fresh()->branch_id);

        // Pengajuan ulang dijawab galat status, bukan galat gudang.
        $order->items()->update(['source_warehouse_id' => $other->id]);
        $order->forceFill(['status' => [FormStatus::APPROVED]])->saveQuietly();
        $permissions[InternalOrder::class][0][0]['permissions']['submit'] = true;
        $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->withCookie('lang', 'en')->actingAs($this->user)
            ->putJson(route('internalOrders.submit', $order->id))
            ->assertStatus(422)->assertJsonValidationErrors('status')->assertJsonMissingValidationErrors('items.0.source_warehouse.id');
    }
}
