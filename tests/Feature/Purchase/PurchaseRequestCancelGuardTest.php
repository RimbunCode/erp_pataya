<?php

namespace Tests\Feature\Purchase;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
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
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Keputusan 12: PR tidak bisa dibatalkan selama PO turunannya masih aktif. */
class PurchaseRequestCancelGuardTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach ([PurchaseRequest::class, PurchaseOrder::class, Supplier::class] as $model) {
            $model::initPermissions();
        }
        $this->actingAs(User::factory()->create());
    }

    /** @return array{0: PurchaseRequest, 1: PurchaseOrder} */
    private function makeRequestWithOrder(FormStatus $orderStatus): array {
        $request = PurchaseRequest::create(['date' => now(), 'code' => 'PR-1', 'status' => [FormStatus::TO_ORDER]]);
        $item    = PurchaseRequestItem::create([
            'purchase_request_id' => $request->id,
            'item_variant_id'     => ItemVariant::factory()->create()->id,
            'quantity'            => 5,
        ]);
        $order = PurchaseOrderFactory::new()->create(['status' => [$orderStatus]]);
        PurchaseOrderItem::create([
            'purchase_order_id'  => $order->id,
            'item_id'            => $item->item_variant_id,
            'referenceable_type' => PurchaseRequestItem::class,
            'referenceable_id'   => $item->id,
            'quantity'           => 5,
        ]);

        return [$request, $order];
    }

    /** @return array<string, array{FormStatus}> */
    public static function activeStatuses(): array {
        return ['draft' => [FormStatus::DRAFT], 'approved' => [FormStatus::TO_RECEIVE]];
    }

    #[DataProvider('activeStatuses')]
    public function test_active_purchase_order_blocks_cancel(FormStatus $status): void {
        [$request] = $this->makeRequestWithOrder($status);

        $this->expectException(ValidationException::class);
        app(PurchaseRequestService::class)->cancel($request);
    }

    public function test_cancel_is_allowed_once_the_purchase_order_is_canceled(): void {
        [$request, $order] = $this->makeRequestWithOrder(FormStatus::TO_RECEIVE);
        $order->update(['status' => [FormStatus::CANCELED]]);

        app(PurchaseRequestService::class)->cancel($request);

        $this->assertContains(FormStatus::CANCELED, (array) $request->fresh()->status);
    }

    public function test_an_order_in_another_branch_still_blocks_cancel(): void {
        $user = User::factory()->create();
        $mine = Branch::create(['name' => 'A', 'code' => 'A']);
        $user->branches()->attach($mine->id);
        [$request, $order] = $this->makeRequestWithOrder(FormStatus::TO_RECEIVE);
        $order->forceFill(['branch_id' => Branch::create(['name' => 'B', 'code' => 'B'])->id])->save();
        $this->actingAs($user)->withSession(['currentBranch' => $mine->id]);
        session(['currentBranch' => $mine->id]);

        $this->expectException(ValidationException::class);
        app(PurchaseRequestService::class)->cancel($request);
    }

    public function test_a_purchase_order_cannot_be_created_from_a_canceled_request(): void {
        [$request] = $this->makeRequestWithOrder(FormStatus::CANCELED);
        app(PurchaseRequestService::class)->cancel($request);
        $item = $request->items()->first();

        $this->expectException(ValidationException::class);
        app(PurchaseOrderService::class)->create(['items' => [['referenceable_type' => PurchaseRequestItem::class, 'referenceable_id' => $item->id]]]);
    }
}
