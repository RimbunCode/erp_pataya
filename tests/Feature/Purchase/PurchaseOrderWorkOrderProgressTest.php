<?php

namespace Tests\Feature\Purchase;

use App\Enums\FormStatus;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Purchase\Supplier;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Models\User\User;
use App\Services\Purchase\PurchaseOrderService;
use App\Services\Purchase\PurchaseRequestService;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Keputusan 31: PR dari Work Order yang menjadi PO ikut mengubah progres Work Order. */
class PurchaseOrderWorkOrderProgressTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach ([PurchaseRequest::class, PurchaseOrder::class, Supplier::class, WorkOrder::class] as $model) {
            $model::initPermissions();
        }
        $this->actingAs(User::factory()->create());
    }

    private function approveOrder(Model $source, float $quantity): PurchaseOrder {
        $order = PurchaseOrderFactory::new()->create();
        PurchaseOrderItem::create([
            'purchase_order_id'  => $order->id,
            'item_id'            => ItemVariant::factory()->create()->id,
            'referenceable_type' => $source::class,
            'referenceable_id'   => $source->id,
            'quantity'           => $quantity,
        ]);
        app(PurchaseOrderService::class)->onApproved($order);

        return $order;
    }

    public function test_request_and_direct_orders_add_up_on_the_work_order_item(): void {
        $workOrderId = (string) Str::ulid();
        DB::table('work_orders')->insert(['id' => $workOrderId, 'code' => 'WO-1', 'created_by_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]);
        $workItem = WorkOrderItem::create([
            'work_order_id'   => $workOrderId,
            'item_variant_id' => ItemVariant::factory()->create()->id,
            'quantity'        => 10,
        ]);
        $request     = PurchaseRequest::create(['date' => now(), 'code' => 'PR-1', 'status' => [FormStatus::TO_ORDER]]);
        $requestItem = PurchaseRequestItem::create([
            'purchase_request_id' => $request->id,
            'item_variant_id'     => $workItem->item_variant_id,
            'referenceable_type'  => WorkOrderItem::class,
            'referenceable_id'    => $workItem->id,
            'quantity'            => 6,
        ]);

        $this->approveOrder($requestItem, 2);
        $this->approveOrder($requestItem->fresh(), 3);
        $this->assertEquals(5.0, $workItem->fresh()->ordered_quantity);

        $direct = $this->approveOrder($workItem->fresh(), 4);
        $this->assertEquals(9.0, $workItem->fresh()->ordered_quantity);

        $last = $this->approveOrder($requestItem->fresh(), 1);
        $this->assertEquals(10.0, $workItem->fresh()->ordered_quantity);

        // PO yang dibatalkan dan ditolak keluar dari hitungan, lewat PR maupun langsung.
        app(PurchaseOrderService::class)->cancel($last);
        $this->assertEquals(9.0, $workItem->fresh()->ordered_quantity);
        app(PurchaseOrderService::class)->onRejected($direct);
        $this->assertEquals(5.0, $workItem->fresh()->ordered_quantity);
    }

    public function test_ordering_a_spare_part_of_an_asset_service_marks_it_waiting_and_can_be_approved(): void {
        $part = AssetServiceConsumedItem::factory()->create();
        $part->assetService->update(['status' => [FormStatus::NEED_CONFIRMATION]]);
        $unit = $part->itemUnit;

        // Nomor PR memakai kode cabang.
        $branch  = Branch::create(['name' => 'Cabang Servis', 'code' => 'SVC']);
        $request = app(PurchaseRequestService::class)->create([
            'branch'    => ['code' => $branch->code],
            'branch_id' => $branch->id,
            'date'      => now(),
            'items'     => [[
                'id'                 => 'row-1',
                'item'               => ['id' => $part->item_id, 'code' => 'PART'],
                'unit'               => ['id' => $unit->id, 'name' => 'Pieces'],
                'quantity'           => 1,
                'referenceable_type' => AssetServiceConsumedItem::class,
                'referenceable_id'   => $part->id,
            ]],
        ]);
        $this->assertContains(FormStatus::WAITING_PARTS, $part->assetService->fresh()->status);

        // Ubah dokumen juga menandainya.
        $part->assetService->fresh()->update(['status' => [FormStatus::NEED_CONFIRMATION]]);
        $this->assertSame([FormStatus::NEED_CONFIRMATION], $part->assetService->fresh()->status);
        app(PurchaseRequestService::class)->update($request, [
            'date'  => now(),
            'items' => [[
                'id'       => $request->items()->value('id'),
                'item'     => ['id' => $part->item_id, 'code' => 'PART'],
                'unit'     => ['id' => $unit->id, 'name' => 'Pieces'],
                'quantity' => 1,
            ]],
        ]);
        $this->assertContains(FormStatus::WAITING_PARTS, $part->assetService->fresh()->status);

        $this->approveOrder($part->fresh(), 1);
    }
}
