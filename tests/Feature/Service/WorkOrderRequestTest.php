<?php

namespace Tests\Feature\Service;

use App\Enums\FormStatus;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use App\Models\Service\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

class WorkOrderRequestTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    #[Test]
    public function form_rules_apply_to_unknown_levels_and_a_row_unit_must_belong_to_its_item(): void {
        $this->setUpFinanceFixtures([WorkOrder::class, Unit::class, Item::class, ItemVariant::class]);
        $fixture = $this->makeInventoryFixture();
        $foreign = ItemUnit::create(['item_id' => Item::factory()->create()->id, 'unit_id' => $fixture['itemUnit']->unit_id, 'conversion_factor' => 12]);
        $id      = (string) Str::ulid();
        DB::table('work_orders')->insert([
            'id'         => $id, 'code' => 'WO-REQ', 'created_by_id' => $this->user->id, 'branch_id' => $this->branch->id,
            'status'     => json_encode([FormStatus::DRAFT->value]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $permissions = [WorkOrder::class => [0 => [['model' => WorkOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'submit' => true]]]]];
        $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id]);
        $payload = ['items' => [['id' => 'baris-1', 'item' => ['id' => $fixture['variant']->id], 'unit' => ['id' => $foreign->id], 'quantity' => 1]]];

        $this->putJson(route('workOrders.update', ['workOrder' => $id, 'level' => 'foo']), $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['date', 'items.0.unit.id']);
    }
}
