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
use App\Models\Service\WorkOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** Spec cancel-workflow-improvements 4m: tautan Stock Entry ke Work Order tersimpan, dan yang batal menolak pengajuan. */
class StockEntryWorkOrderLinkTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    public function test_the_link_is_saved_and_a_canceled_work_order_rejects_store_and_submit(): void {
        $this->setUpFinanceFixtures([StockEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class, WorkOrder::class]);
        $branch = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $user   = User::factory()->create();
        $user->branches()->attach($branch->id);
        BranchScopeCache::forget();
        $inventory = $this->makeInventoryFixture();
        $warehouse = WarehouseFactory::new()->create(['branch_id' => $branch->id]);

        $workOrderId = (string) Str::ulid();
        DB::table('work_orders')->insert([
            'id'         => $workOrderId, 'code' => 'WO-LINK', 'created_by_id' => $user->id, 'branch_id' => $branch->id,
            'status'     => json_encode([FormStatus::SUBMITTED->value]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = [
            'date'               => now()->toDateString(), 'type' => 'item_receipt',
            'referenceable_type' => WorkOrder::class, 'referenceable_id' => $workOrderId,
            'items'              => [[
                'id'               => 'baris-1', 'item' => ['id' => $inventory['variant']->id], 'quantity' => 1,
                'unit'             => ['id' => $inventory['itemUnit']->id], 'basic_rate' => 1000, 'conversion_factor' => 1,
                'target_warehouse' => ['id' => $warehouse->id],
            ]],
        ];
        $permissions = [StockEntry::class => [0 => [['model' => StockEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'submit' => true]]]]];
        $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $branch->id])
            ->actingAs($user);

        $this->post(route('stockEntries.store'), $payload)->assertSessionHasNoErrors();
        $entry = StockEntry::withoutGlobalScopes()->firstOrFail();
        $this->assertSame([WorkOrder::class, $workOrderId], [$entry->referenceable_type, $entry->referenceable_id]);

        DB::table('work_orders')->where('id', $workOrderId)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->putJson(route('stockEntries.submit', $entry->id))->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame($entry->code, StockEntry::withoutGlobalScopes()->findOrFail($entry->id)->code);
        $this->postJson(route('stockEntries.store'), $payload)->assertStatus(422)->assertJsonValidationErrors('referenceable_id');
    }
}
