<?php

namespace Tests\Feature\Purchase;

use App\Enums\FormStatus;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use App\Services\Purchase\PurchaseOrderService;
use App\Services\Purchase\PurchaseRequestService;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Keputusan 31 Desember 2026: PO batal atau ditolak melepas `ordered_quantity` baris PR. */
class PurchaseOrderRequestReleaseTest extends TestCase {
    use RefreshDatabase;

    private PurchaseRequest $request;
    private PurchaseRequestItem $requestItem;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $table) {
            if (! Schema::hasColumn($table['name'], 'is_example')) {
                Schema::table($table['name'], fn ($blueprint) => $blueprint->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, PurchaseRequest::class, PurchaseOrder::class, Supplier::class] as $model) {
            $model::initPermissions();
        }
        $this->actingAs(User::factory()->create());

        $this->request     = PurchaseRequest::create(['date' => now(), 'code' => 'PR-1', 'status' => [FormStatus::TO_ORDER]]);
        $this->requestItem = PurchaseRequestItem::create([
            'purchase_request_id' => $this->request->id,
            'item_variant_id'     => ItemVariant::factory()->create()->id,
            'quantity'            => 24,
        ]);
    }

    private function approveOrder(float $quantity, float $factor = 1): PurchaseOrder {
        $order = PurchaseOrderFactory::new()->create();
        PurchaseOrderItem::create([
            'purchase_order_id'  => $order->id,
            'item_id'            => $this->requestItem->item_variant_id,
            'referenceable_type' => PurchaseRequestItem::class,
            'referenceable_id'   => $this->requestItem->id,
            'quantity'           => $quantity,
            'conversion_factor'  => $factor,
        ]);
        app(PurchaseOrderService::class)->onApproved($order);

        return $order;
    }

    private function assertOrdered(float $ordered): void {
        $item = $this->requestItem->fresh();
        $this->assertEquals($ordered, $item->ordered_quantity);
        $this->assertEquals(24 - $ordered, $item->unordered_quantity);
    }

    public function test_canceled_and_rejected_orders_release_the_request_line(): void {
        $first  = $this->approveOrder(1, 12);
        $second = $this->approveOrder(5);
        $this->assertOrdered(17);

        app(PurchaseOrderService::class)->cancel($first->fresh());
        $this->assertOrdered(5);

        app(PurchaseOrderService::class)->onRejected($second->fresh());
        $this->assertOrdered(0);
        $this->assertContains(FormStatus::TO_ORDER->value, $this->request->fresh()->append_status->all());

        // PR tanpa PO berlaku boleh dibatalkan.
        DB::transaction(fn () => app(PurchaseRequestService::class)->cancel($this->request->fresh()));
        $this->assertContains(FormStatus::CANCELED, $this->request->fresh()->status);
    }

    public function test_an_amended_order_is_not_counted_twice(): void {
        $order = $this->approveOrder(2);
        app(PurchaseOrderService::class)->cancel($order->fresh());

        $revision = $order->fresh()->amend();
        app(PurchaseOrderService::class)->onApproved($revision);

        $this->assertOrdered(2);
    }

    public function test_an_order_from_a_request_no_longer_in_effect_cannot_be_submitted_or_approved(): void {
        $order = $this->approveOrder(2);
        app(PurchaseOrderService::class)->cancel($order->fresh());
        $revision = $order->fresh()->amend();

        foreach ([
            'source_request_canceled'      => FormStatus::CANCELED,
            'source_request_not_in_effect' => FormStatus::REJECTED,
        ] as $message => $status) {
            $this->request->forceFill(['status' => [$status]])->saveQuietly();

            foreach (['submit', 'onApproved'] as $action) {
                try {
                    app(PurchaseOrderService::class)->{$action}($revision->fresh());
                    $this->fail("{$action} harus ditolak.");
                } catch (ValidationException $exception) {
                    $this->assertSame(__("purchase/purchaseOrder.{$message}"), $exception->errors()['items'][0]);
                }
            }
        }

        $this->assertContains(FormStatus::DRAFT, $revision->fresh()->status);
        $this->assertOrdered(0);
    }

    public function test_an_amended_request_starts_with_nothing_ordered(): void {
        DB::table('purchase_request_items')->where('id', $this->requestItem->id)->update(['ordered_quantity' => 5]);
        $this->request->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();

        $revision = $this->request->fresh()->amend();

        $this->assertEquals(0.0, $revision->items()->firstOrFail()->ordered_quantity);
    }

    public function test_saving_a_partially_selected_document_keeps_submitted_at(): void {
        DB::table('purchase_requests')->where('id', $this->request->id)->update(['submitted_at' => '2026-01-02 03:04:05']);

        $partial         = PurchaseRequest::query()->select(['id', 'code', 'status'])->findOrFail($this->request->id);
        $partial->status = [FormStatus::TO_ORDER, FormStatus::PARTIALLY_ORDERED];
        $partial->save();

        $this->assertSame('2026-01-02 03:04:05', $this->request->fresh()->submitted_at->format('Y-m-d H:i:s'));
    }
}
