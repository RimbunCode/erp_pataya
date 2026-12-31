<?php

namespace Tests\Feature\Sales;

use App\Enums\FormStatus;
use App\Http\Requests\Sales\SalesOrderRequest;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\Customer;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Models\User\User;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\SourceQuantityGuard;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SalesOrderRequestReferenceableTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        // Pemeriksaan sparepart terpakai membaca kolom status kedua jenis pesanan.
        SalesOrder::initPermissions();
        InternalOrder::initPermissions();
    }

    /**
     * Validasi HANYA field referenceable (bagian custom withValidator() spec
     * asset-service-billing), tidak ikut memvalidasi field lain di rules()
     * (unit/tax/source_warehouse dst — di luar scope task ini).
     */
    private function validateReferenceable(array $item): Validator {
        // Pajak baris wajib (kecuali aturan tanpa pajak): isi agar tes ini fokus pada aturan lain.
        $data = ['items' => [$item + ['tax' => ['id' => (string) Str::ulid()]]]];

        $validator = ValidatorFacade::make($data, [
            'items.*.referenceable.type' => ['nullable', 'string'],
            'items.*.referenceable.id'   => ['nullable', 'string'],
        ]);

        $request = SalesOrderRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $request->withValidator($validator);

        return $validator;
    }

    #[Test]
    public function rejects_referenceable_asset_service_not_approved(): void {
        $assetService = AssetService::factory()->create(['status' => [FormStatus::DRAFT]]);

        $validator = $this->validateReferenceable([
            'id'            => (string) Str::ulid(),
            'referenceable' => ['type' => AssetService::class, 'id' => $assetService->id],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('items.0.referenceable.id', $validator->errors()->toArray());
    }

    #[Test]
    public function accepts_referenceable_asset_service_approved(): void {
        $assetService = AssetService::factory()->create(['status' => [FormStatus::APPROVED]]);

        $validator = $this->validateReferenceable([
            'id'            => (string) Str::ulid(),
            'referenceable' => ['type' => AssetService::class, 'id' => $assetService->id],
        ]);

        $this->assertFalse($validator->fails());
    }

    #[Test]
    public function only_submitted_orders_hold_a_consumed_item(): void {
        $consumedItem = AssetServiceConsumedItem::factory()->create();
        $consumedItem->assetService->update(['status' => [FormStatus::APPROVED]]);
        SalesOrder::initPermissions();
        InternalOrder::initPermissions();
        $salesOrder = SalesOrder::create([
            'code'          => 'SO-HOLD',
            'status'        => [FormStatus::DRAFT],
            'date'          => now(),
            'customer_id'   => Customer::query()->create(['name' => 'B', 'is_disabled' => false])->id,
            'created_by_id' => User::factory()->create()->id,
        ]);
        SalesOrderItem::create([
            'sales_order_id'     => $salesOrder->id,
            'item_id'            => ItemVariant::factory()->create()->id,
            'quantity'           => 1,
            'price'              => 0,
            'referenceable_type' => AssetServiceConsumedItem::class,
            'referenceable_id'   => $consumedItem->id,
        ]);
        $row = ['id' => (string) Str::ulid(), 'referenceable' => ['type' => AssetServiceConsumedItem::class, 'id' => $consumedItem->id]];

        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $status) {
            $salesOrder->update(['status' => [$status]]);
            $this->assertFalse($this->validateReferenceable($row)->fails(), $status->value);
        }

        $salesOrder->update(['status' => [FormStatus::NEED_APPROVAL]]);
        $this->assertTrue($this->validateReferenceable($row)->fails());
    }

    #[Test]
    public function rejects_the_same_consumed_item_on_two_rows(): void {
        SalesOrder::initPermissions();
        InternalOrder::initPermissions();
        $consumedItem = AssetServiceConsumedItem::factory()->create();
        $consumedItem->assetService->update(['status' => [FormStatus::APPROVED]]);
        $row  = ['referenceable' => ['type' => AssetServiceConsumedItem::class, 'id' => $consumedItem->id], 'tax' => ['id' => (string) Str::ulid()]];
        $data = ['items' => [['id' => 'a'] + $row, ['id' => 'b'] + $row]];

        $validator = ValidatorFacade::make($data, ['items.*.referenceable.id' => ['nullable', 'string']]);
        $request   = SalesOrderRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $request->withValidator($validator);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('items.1.referenceable.id', $validator->errors()->toArray());
    }

    #[Test]
    public function rejects_referenceable_consumed_item_already_used(): void {
        $consumedItem = AssetServiceConsumedItem::factory()->create();
        $consumedItem->assetService->update(['status' => [FormStatus::APPROVED]]);

        SalesOrder::initPermissions();
        $salesOrder = SalesOrder::create([
            'code'          => 'SO-EXISTING',
            'status'        => [FormStatus::TO_DELIVER],
            'date'          => now(),
            'customer_id'   => Customer::query()->create(['name' => 'B', 'is_disabled' => false])->id,
            'created_by_id' => User::factory()->create()->id,
        ]);
        SalesOrderItem::create([
            'sales_order_id'     => $salesOrder->id,
            'item_id'            => ItemVariant::factory()->create()->id,
            'quantity'           => 1,
            'price'              => 0,
            'referenceable_type' => AssetServiceConsumedItem::class,
            'referenceable_id'   => $consumedItem->id,
        ]);

        $validator = $this->validateReferenceable([
            'id'            => (string) Str::ulid(),
            'referenceable' => ['type' => AssetServiceConsumedItem::class, 'id' => $consumedItem->id],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('items.0.referenceable.id', $validator->errors()->toArray());
    }

    #[Test]
    public function accepts_referenceable_consumed_item_not_yet_used(): void {
        $consumedItem = AssetServiceConsumedItem::factory()->create();
        $consumedItem->assetService->update(['status' => [FormStatus::APPROVED]]);

        $validator = $this->validateReferenceable([
            'id'            => (string) Str::ulid(),
            'referenceable' => ['type' => AssetServiceConsumedItem::class, 'id' => $consumedItem->id],
        ]);

        $this->assertFalse($validator->fails());
    }

    #[Test]
    public function null_referenceable_behaves_like_normal_item_row(): void {
        $validator = $this->validateReferenceable([
            'id' => (string) Str::ulid(),
        ]);

        $this->assertFalse($validator->fails());
    }

    #[Test]
    public function orders_referring_a_work_order_line_cannot_exceed_its_quantity(): void {
        SalesOrder::initPermissions();
        WorkOrder::initPermissions();
        $workOrderId = (string) Str::ulid();
        DB::table('work_orders')->insert(['id' => $workOrderId, 'created_by_id' => User::factory()->create()->id, 'code' => 'WO-SO', 'created_at' => now(), 'updated_at' => now()]);
        $line  = WorkOrderItem::create(['work_order_id' => $workOrderId, 'item_variant_id' => ItemVariant::factory()->create()->id, 'quantity' => 2]);
        $order = SalesOrder::create(['code' => 'SO-WO', 'created_by_id' => User::factory()->create()->id, 'date' => now(), 'status' => [FormStatus::DRAFT]]);
        SalesOrderItem::create([
            'sales_order_id'     => $order->id,
            'item_id'            => $line->item_variant_id,
            'quantity'           => 3,
            'price'              => 0,
            'referenceable_type' => WorkOrderItem::class,
            'referenceable_id'   => $line->id,
        ]);

        $this->assertNotEmpty(SourceQuantityGuard::errors($order));
    }

    /** Aturan Cabang: rujukan baris mengikuti keterlihatan sumber header. */
    #[Test]
    public function a_work_order_line_of_another_branch_is_reported_as_unavailable(): void {
        WorkOrder::initPermissions();
        $mine  = Branch::create(['name' => 'Cabang A', 'code' => 'A', 'is_main_branch' => false]);
        $other = Branch::create(['name' => 'Cabang B', 'code' => 'B', 'is_main_branch' => false]);
        $user  = User::factory()->create();
        $user->branches()->attach($mine->id);
        $this->actingAs($user);
        session(['currentBranch' => $mine->id]);

        foreach ([[$mine, false], [$other, true]] as [$branch, $rejected]) {
            $workOrderId = (string) Str::ulid();
            DB::table('work_orders')->insert(['id' => $workOrderId, 'created_by_id' => User::factory()->create()->id, 'code' => "WO-{$branch->code}", 'branch_id' => $branch->id, 'created_at' => now(), 'updated_at' => now()]);
            $line = WorkOrderItem::create(['work_order_id' => $workOrderId, 'item_variant_id' => ItemVariant::factory()->create()->id, 'quantity' => 2]);

            $validator = $this->validateReferenceable([
                'id'            => (string) Str::ulid(),
                'item'          => ['id' => $line->item_variant_id],
                'referenceable' => ['type' => WorkOrderItem::class, 'id' => $line->id],
            ]);

            $this->assertSame($rejected, \in_array(__('sales/salesOrder.work_order_line_invalid'), $validator->errors()->get('items.0.item.id'), true));
        }
    }

    #[Test]
    public function a_canceled_work_order_referred_by_a_line_blocks_submission(): void {
        WorkOrder::initPermissions();
        $workOrderId = (string) Str::ulid();
        DB::table('work_orders')->insert(['id' => $workOrderId, 'created_by_id' => User::factory()->create()->id, 'code' => 'WO-X', 'status' => json_encode([FormStatus::APPROVED->value]), 'created_at' => now(), 'updated_at' => now()]);
        $line  = WorkOrderItem::create(['work_order_id' => $workOrderId, 'item_variant_id' => ItemVariant::factory()->create()->id, 'quantity' => 2]);
        $order = SalesOrder::create(['code' => 'SO-WOX', 'created_by_id' => User::factory()->create()->id, 'date' => now(), 'status' => [FormStatus::DRAFT]]);
        SalesOrderItem::create([
            'sales_order_id'     => $order->id,
            'item_id'            => $line->item_variant_id,
            'quantity'           => 1,
            'price'              => 0,
            'referenceable_type' => WorkOrderItem::class,
            'referenceable_id'   => $line->id,
        ]);
        $this->assertNull(SourceDocumentGuard::workOrderLineProblem($order->id));

        DB::table('work_orders')->where('id', $workOrderId)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->assertNotNull(SourceDocumentGuard::workOrderLineProblem($order->id, SourceDocumentGuard::VOIDED));
    }
}
