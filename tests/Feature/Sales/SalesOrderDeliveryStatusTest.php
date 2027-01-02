<?php

namespace Tests\Feature\Sales;

use App\Enums\FormStatus;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Inventory\Unit;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Sales\InternalOrderService;
use App\Services\Sales\SalesOrderService;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Status kirim per baris, dan reservasi saat Tandai Selesai / Buka Kembali. */
class SalesOrderDeliveryStatusTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach ([User::class, FormatingSeries::class, SalesOrder::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        Auth::login(User::factory()->create());
    }

    public function test_service_rows_do_not_keep_an_order_partially_delivered(): void {
        $order = $this->order();
        $order->items()->create(['item_id' => $this->variant(stock: true)->id, 'quantity' => 2, 'delivered_quantity' => 2, 'price' => 0]);
        $order->items()->create(['item_id' => $this->variant(stock: false)->id, 'quantity' => 1, 'price' => 0]);

        app(SalesOrderService::class)->updateSalesOrderStatus($order);

        $this->assertContains(FormStatus::DELIVERED, $order->fresh()->status);
    }

    public function test_over_delivery_of_one_row_does_not_hide_a_shortage_of_another(): void {
        $order = $this->order();
        $order->items()->create(['item_id' => $this->variant(stock: true)->id, 'quantity' => 2, 'delivered_quantity' => 3, 'price' => 0]);
        $order->items()->create(['item_id' => $this->variant(stock: true)->id, 'quantity' => 2, 'delivered_quantity' => 1, 'price' => 0]);

        app(SalesOrderService::class)->updateSalesOrderStatus($order);

        $this->assertContains(FormStatus::PARTIALLY_DELIVERED, $order->fresh()->status);
    }

    public function test_mark_done_releases_the_reservation_and_reopen_holds_the_rest_again(): void {
        $variant   = $this->variant(stock: true);
        $warehouse = WarehouseFactory::new()->create();
        $unit      = Unit::create(['code' => 'PCS-SO', 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit  = ItemUnit::create(['item_id' => $variant->item_id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $stock     = Stock::create(['item_variant_id' => $variant->id, 'warehouse_id' => $warehouse->id, 'item_unit_id' => $itemUnit->id, 'quantity' => 10, 'conversion_factor' => 1, 'stock_queue' => []]);
        $order     = $this->order();
        $order->items()->create(['item_id' => $variant->id, 'source_warehouse_id' => $warehouse->id, 'quantity' => 4, 'price' => 0]);
        $stock->updateDetails('increment', 'reservations', $order->code, 4);

        app(SalesOrderService::class)->markDone($order->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $stock->fresh()->reserved_quantity, 0.0001);

        app(SalesOrderService::class)->reopen($order->fresh());
        $this->assertEqualsWithDelta(4.0, (float) $stock->fresh()->reserved_quantity, 0.0001);
    }

    public function test_a_service_only_order_has_no_delivery_status(): void {
        $order = $this->order();
        $row   = $order->items()->create(['item_id' => $this->variant(stock: false)->id, 'quantity' => 2, 'price' => 0]);

        app(SalesOrderService::class)->onApproved($order->fresh());
        $this->assertSame([FormStatus::TO_BILL], array_values($order->fresh()->status));

        // Status kirim lama dibuang saat dihitung ulang.
        $order->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::TO_BILL]])->saveQuietly();
        $row->update(['billed_quantity' => 2]);
        app(SalesOrderService::class)->updateSalesOrderStatus($order);
        $this->assertSame([FormStatus::BILLED], array_values($order->fresh()->status));

        app(SalesOrderService::class)->markDone($order->fresh());
        $this->assertContains(FormStatus::COMPLETED, $order->fresh()->status);

        app(SalesOrderService::class)->reopen($order->fresh());
        $this->assertSame([FormStatus::BILLED], array_values($order->fresh()->status));
    }

    public function test_a_service_only_internal_order_is_approved_without_delivery_status(): void {
        InternalOrder::initPermissions();
        $order = InternalOrder::create(['code' => 'IO-SVC', 'date' => now()]);
        $order->items()->create(['item_id' => $this->variant(stock: false)->id, 'quantity' => 1]);

        app(InternalOrderService::class)->onApproved($order->fresh());
        $this->assertSame([FormStatus::APPROVED], array_values($order->fresh()->status));

        app(InternalOrderService::class)->updateInternalOrderStatus($order->fresh());
        $this->assertSame([FormStatus::APPROVED], array_values($order->fresh()->status));
    }

    private function variant(bool $stock) {
        return ItemVariantFactory::new()->create(['is_stock_item' => $stock]);
    }

    private function order(): SalesOrder {
        $order = SalesOrder::create(['code' => 'SO-DS-' . fake()->unique()->numerify('####'), 'date' => now()]);
        $order->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::TO_BILL]])->saveQuietly();

        return $order;
    }

    public function test_over_billing_of_one_row_does_not_hide_a_shortage_of_another(): void {
        $order = $this->order();
        $order->items()->create(['item_id' => $this->variant(stock: false)->id, 'quantity' => 2, 'billed_quantity' => 3, 'price' => 0]);
        $order->items()->create(['item_id' => $this->variant(stock: false)->id, 'quantity' => 2, 'billed_quantity' => 1, 'price' => 0]);

        app(SalesOrderService::class)->updateSalesOrderStatus($order);

        $this->assertContains(FormStatus::PARTIALLY_BILLED, $order->fresh()->status);
    }
}
