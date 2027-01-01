<?php

namespace Tests\Feature\CRM;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Http\Requests\CRM\QuotationRequest;
use App\Http\Requests\Sales\InternalOrderRequest;
use App\Http\Requests\Sales\SalesOrderRequest;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\CRM\Opportunity;
use App\Models\CRM\Quotation;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Unit;
use App\Models\Sales\Customer;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Models\User\User;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Sales\SalesOrderService;
use Database\Factories\Core\BranchFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Sales Order dari Quotation: tautan tersimpan, sumber draft atau batal ditolak, dan Quotation tidak bisa dibatalkan
 * selama Sales Order-nya berlaku (termasuk di cabang lain).
 */
class QuotationSalesOrderLinkTest extends QuotationTestCase {
    private ?string $itemUnitId = null;

    protected function setUp(): void {
        parent::setUp();

        // Barang jasa: payload Sales Order di sini tanpa gudang asal.
        DB::table('item_variants')->where('id', $this->variant->id)->update(['is_stock_item' => false]);
    }

    private function setStatus(string $table, string $id, FormStatus $status): void {
        DB::table($table)->where('id', $id)->update(['status' => json_encode([$status->value])]);
    }

    /** @return array<string, mixed> */
    private function bothPermissions(): array {
        $session = $this->permissionSession();

        $session['permissions'][SalesOrder::class] = [0 => [['model' => SalesOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'submit' => true, 'cancel' => true]]]];

        return $session;
    }

    private function quotation(FormStatus $status): Quotation {
        $quotation = $this->storeQuotation();
        $this->setStatus('quotations', $quotation->id, $status);

        return $quotation;
    }

    private function storeSalesOrderFrom(Quotation $quotation): TestResponse {
        return $this->storeSalesOrder(Quotation::class, $quotation->id);
    }

    /** SQLite tidak punya `json_overlaps`, dipakai halaman Sales Order. */
    private function shimJsonOverlaps(): void {
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);
    }

    private function submitSalesOrder(SalesOrder $salesOrder): TestResponse {
        return $this->actingAs($this->user)->withSession($this->bothPermissions())->putJson(route('salesOrders.submit', $salesOrder));
    }

    private function storeSalesOrder(string $sourceType, string $sourceId): TestResponse {
        return $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->postJson(route('salesOrders.store'), $this->salesOrderPayload($sourceType, $sourceId));
    }

    /** @return array<string, mixed> */
    private function salesOrderPayload(string $sourceType, string $sourceId): array {
        return [
            'date'               => '2026-09-23 03:00:00',
            'customer'           => ['id' => $this->customer->id],
            'customer_branch'    => ['id' => Branch::query()->where('branchable_type', Customer::class)->where('branchable_id', $this->customer->id)->firstOrFail()->id],
            'referenceable_type' => $sourceType,
            'referenceable_id'   => $sourceId,
            'items'              => [['id' => 'new1', 'item' => ['id' => $this->variant->id], 'unit' => ['id' => $this->itemUnitId ??= $this->makeItemUnit()->id], 'tax' => ['id' => $this->taxIdForPayload()], 'quantity' => 2, 'price' => 100]],
        ];
    }

    public function test_a_quotation_with_an_active_sales_order_cannot_be_canceled(): void {
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();

        $salesOrder = DB::table('sales_orders')->where('referenceable_id', $quotation->id)->first();
        $this->assertNotNull($salesOrder, 'tautan Quotation harus tersimpan');
        $this->assertSame(Quotation::class, $salesOrder->referenceable_type);
        $this->setStatus('sales_orders', $salesOrder->id, FormStatus::TO_DELIVER);
        DB::table('sales_orders')->where('id', $salesOrder->id)->update(['branch_id' => BranchFactory::new()->create(['code' => 'OTH'])->id]);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('quotations.cancel', $quotation))
            ->assertStatus(422)
            ->assertJsonPath('message', SourceDocumentGuard::dependentsMessage($quotation->fresh()));

        $this->setStatus('sales_orders', $salesOrder->id, FormStatus::CANCELED);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('quotations.cancel', $quotation))
            ->assertRedirect();
    }

    public function test_a_submitted_sales_order_answers_status_before_field_errors(): void {
        $this->storeSalesOrderFrom($this->quotation(FormStatus::SUBMITTED))->assertRedirect();
        $salesOrder = SalesOrder::query()->firstOrFail();
        $this->setStatus('sales_orders', $salesOrder->id, FormStatus::TO_DELIVER);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('salesOrders.update', $salesOrder), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status')
            ->assertJsonMissingValidationErrors('items');
    }

    public function test_a_source_id_without_its_type_is_rejected(): void {
        // Dibuat lebih dulu: `storeQuotation()` mengirim permintaan dengan sesi tanpa izin Sales Order.
        $quotation = $this->quotation(FormStatus::SUBMITTED);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->postJson(route('salesOrders.store'), ['referenceable_type' => null] + $this->salesOrderPayload(Quotation::class, $quotation->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors('referenceable_type');
    }

    public function test_source_type_and_id_are_required_together(): void {
        foreach ([SalesOrderRequest::class, InternalOrderRequest::class, QuotationRequest::class] as $request) {
            $rules = Arr::only((new $request)->rules(), ['referenceable_type', 'referenceable_id']);

            $this->assertTrue(Validator::make(['referenceable_id' => 'x'], $rules)->errors()->has('referenceable_type'), $request);
            $this->assertTrue(Validator::make(['referenceable_type' => 'x'], $rules)->errors()->has('referenceable_id'), $request);
            $this->assertTrue(Validator::make(['referenceable_type' => null, 'referenceable_id' => null], $rules)->passes(), $request);
        }
    }

    public function test_the_order_flag_stays_while_another_sales_order_is_submitted(): void {
        InternalOrder::initPermissions();
        $source = $this->source(AssetService::class, FormStatus::APPROVED);
        $orders = [];
        foreach ([1, 2] as $ignored) {
            $this->storeSalesOrder(AssetService::class, $source->id)->assertRedirect();
            $order    = SalesOrder::query()->where('referenceable_id', $source->id)->whereNotIn('id', array_column($orders, 'id'))->firstOrFail();
            $orders[] = $order;
            $this->setStatus('sales_orders', $order->id, FormStatus::TO_DELIVER);
        }

        foreach ([true, false] as $index => $expected) {
            app(SalesOrderService::class)->cancel($orders[$index]->fresh());
            $this->assertSame($expected, $source->fresh()->additional_data['order']);
        }
    }

    public function test_the_order_flag_is_computed_after_commit_and_keeps_other_keys(): void {
        InternalOrder::initPermissions();
        $source = $this->source(AssetService::class, FormStatus::APPROVED);
        $this->storeSalesOrder(AssetService::class, $source->id)->assertRedirect();
        $order = SalesOrder::query()->where('referenceable_id', $source->id)->firstOrFail();
        $this->setStatus('sales_orders', $order->id, FormStatus::TO_DELIVER);
        $order = $order->fresh()->load('referenceable');
        // Ditulis pihak lain sesudah relasi dimuat.
        DB::table('asset_services')->where('id', $source->id)->update(['additional_data' => json_encode(['order' => true, 'lain' => 1])]);

        DB::transaction(function () use ($order, $source): void {
            app(SalesOrderService::class)->cancel($order);
            $this->assertTrue($source->fresh()->additional_data['order'], 'belum dihitung sebelum commit');
        });

        $this->assertFalse($source->fresh()->additional_data['order']);
        $this->assertSame(1, $source->fresh()->additional_data['lain']);
    }

    public function test_the_prefill_from_a_quotation_line_without_a_unit_uses_a_factor_one_unit(): void {
        $this->shimJsonOverlaps();
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        DB::table('quotation_items')->where('quotation_id', $quotation->id)->update(['item_unit_id' => null]);
        $this->itemUnitId ??= $this->makeItemUnit()->id;
        $box = Unit::create(['code' => 'BOX', 'name' => 'Box', 'conversion_factor' => 1, 'is_default' => false]);
        ItemUnit::create(['item_id' => $this->variant->item_id, 'unit_id' => $box->id, 'conversion_factor' => 12]);
        DB::table('item_variants')->where('id', $this->variant->id)->update(['default_unit_id' => $box->id]);

        $unit = $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->withHeaders(['X-Inertia' => 'true'])
            ->get(route('salesOrders.create', ['ref' => "quotation/{$quotation->id}"]))
            ->assertOk()
            ->json('props.defaultData.items.0.unit');
        $this->flushHeaders();
        $this->assertEqualsWithDelta(1.0, (float) $unit['conversion_factor'], 0.0001);

        // Sales Order tanpa diubah dapat diajukan.
        $this->itemUnitId = $unit['id'];
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $this->submitSalesOrder(SalesOrder::query()->firstOrFail())->assertRedirect();
    }

    public function test_the_early_status_check_reads_the_document_from_a_string_route_id(): void {
        $this->storeSalesOrderFrom($this->quotation(FormStatus::SUBMITTED))->assertRedirect();
        $salesOrder = SalesOrder::query()->firstOrFail();
        $route      = new Route('PUT', 'documents/{salesOrder}', []);
        $route->bind(Request::create("documents/{$salesOrder->id}", 'PUT'));
        request()->setRouteResolver(fn () => $route);
        $controller = (new ReflectionClass(SalesOrderController::class))->newInstanceWithoutConstructor();
        (new ReflectionClass(Controller::class))->getProperty('model')->setValue($controller, SalesOrder::class);

        // Draft lolos.
        $controller->assertDocumentStatusBeforeValidation('update');

        $this->setStatus('sales_orders', $salesOrder->id, FormStatus::TO_DELIVER);
        $this->expectException(ValidationException::class);
        $controller->assertDocumentStatusBeforeValidation('update');
    }

    public function test_a_quotation_line_without_a_unit_counts_as_factor_one(): void {
        $this->shimJsonOverlaps();
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        DB::table('quotation_items')->where('quotation_id', $quotation->id)->update(['item_unit_id' => null]);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $salesOrder = SalesOrder::query()->firstOrFail();
        DB::table('sales_order_items')->where('sales_order_id', $salesOrder->id)->update(['conversion_factor' => 12]);

        // Quotation 2, Sales Order 2 box = 24.
        $this->submitSalesOrder($salesOrder)->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_a_draft_or_canceled_quotation_is_rejected_as_source(): void {
        foreach ([FormStatus::DRAFT, FormStatus::CANCELED] as $status) {
            $quotation = $this->quotation($status);

            $this->storeSalesOrderFrom($quotation)->assertStatus(422)->assertJsonValidationErrors('referenceable_id');
            $this->assertSame(0, DB::table('sales_orders')->where('referenceable_id', $quotation->id)->count());
        }
    }

    public function test_a_sales_order_whose_quotation_was_canceled_cannot_be_submitted(): void {
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $salesOrder = SalesOrder::query()->where('referenceable_id', $quotation->id)->firstOrFail();
        $this->setStatus('quotations', $quotation->id, FormStatus::CANCELED);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('salesOrders.submit', $salesOrder))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_a_sales_order_from_a_quotation_can_be_submitted_and_canceled(): void {
        // SQLite tidak punya `json_overlaps`, dipakai `SalesOrderService::submit()`.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);

        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $salesOrder = SalesOrder::query()->where('referenceable_id', $quotation->id)->firstOrFail();
        $http       = fn () => $this->actingAs($this->user)->withSession($this->bothPermissions());

        $http()->putJson(route('salesOrders.submit', $salesOrder))->assertRedirect();
        $this->assertTrue((bool) ($quotation->fresh()->additional_data['order'] ?? false));

        $http()->putJson(route('salesOrders.cancel', $salesOrder))->assertRedirect();
        $this->assertFalse((bool) ($quotation->fresh()->additional_data['order'] ?? true));
    }

    public function test_a_sales_order_for_another_customer_than_the_quotation_is_rejected(): void {
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $salesOrder     = SalesOrder::query()->where('referenceable_id', $quotation->id)->firstOrFail();
        $this->customer = CustomerFactory::new()->create();

        $this->storeSalesOrderFrom($quotation)->assertStatus(422)->assertJsonValidationErrors('customer.id');

        DB::table('sales_orders')->where('id', $salesOrder->id)->update(['customer_id' => $this->customer->id]);
        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('salesOrders.submit', $salesOrder))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_submit_keeps_other_drafts_and_rejects_the_next_one_beyond_the_quotation(): void {
        $this->shimJsonOverlaps();
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $other = SalesOrder::query()->where('referenceable_id', $quotation->id)->firstOrFail();
        DB::table('sales_orders')->where('id', $other->id)->update(['created_by_id' => User::factory()->create()->id]);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $mine = SalesOrder::query()->where('referenceable_id', $quotation->id)->whereKeyNot($other->id)->firstOrFail();

        $this->submitSalesOrder($mine)->assertRedirect();
        $this->assertTrue($quotation->fresh()->additional_data['order']);
        $this->assertSame('["draft"]', DB::table('sales_orders')->where('id', $other->id)->value('status'));
        // Quotation 2, sudah dipesan 2.
        $this->submitSalesOrder($other)->assertStatus(422)->assertJsonValidationErrors('items');

        $this->setStatus('sales_orders', $mine->id, FormStatus::CANCELED);
        $this->submitSalesOrder($other)->assertRedirect();
    }

    public function test_a_consumed_item_held_by_two_drafts_is_rejected_for_the_second_submit(): void {
        $this->shimJsonOverlaps();
        InternalOrder::initPermissions();
        $service  = $this->source(AssetService::class, FormStatus::APPROVED);
        $consumed = AssetServiceConsumedItem::create(['asset_service_id' => $service->id, 'item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnitId ??= $this->makeItemUnit()->id, 'quantity' => 100, 'valuation_rate' => 1]);
        $orders   = [];
        foreach ([1, 2] as $ignored) {
            $this->storeSalesOrder(AssetService::class, $service->id)->assertRedirect();
            $order    = SalesOrder::query()->where('referenceable_id', $service->id)->whereNotIn('id', array_column($orders, 'id'))->firstOrFail();
            $orders[] = $order;
            DB::table('sales_order_items')->where('sales_order_id', $order->id)->update(['referenceable_type' => AssetServiceConsumedItem::class, 'referenceable_id' => $consumed->id]);
        }

        $this->submitSalesOrder($orders[0])->assertRedirect();
        $this->submitSalesOrder($orders[1])->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_work_order_quantity_limits_the_sales_orders_together(): void {
        $this->shimJsonOverlaps();
        $workOrder = $this->source(WorkOrder::class, FormStatus::PENDING);
        WorkOrderItem::create(['work_order_id' => $workOrder->id, 'item_variant_id' => $this->variant->id, 'quantity' => 3, 'conversion_factor' => 1]);
        $this->storeSalesOrder(WorkOrder::class, $workOrder->id)->assertRedirect();
        $first = SalesOrder::query()->where('referenceable_id', $workOrder->id)->firstOrFail();
        $this->storeSalesOrder(WorkOrder::class, $workOrder->id)->assertRedirect();
        $second = SalesOrder::query()->where('referenceable_id', $workOrder->id)->whereKeyNot($first->id)->firstOrFail();

        // Sebagian (2 dari 3) lolos, 2 berikutnya berlebih.
        $this->submitSalesOrder($first)->assertRedirect();
        $this->submitSalesOrder($second)->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_asset_service_spare_parts_limit_the_sales_order(): void {
        $this->shimJsonOverlaps();
        InternalOrder::initPermissions();
        $service = $this->source(AssetService::class, FormStatus::APPROVED);
        AssetServiceConsumedItem::create(['asset_service_id' => $service->id, 'item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnitId ??= $this->makeItemUnit()->id, 'quantity' => 1, 'valuation_rate' => 1]);
        $this->storeSalesOrder(AssetService::class, $service->id)->assertRedirect();
        $salesOrder = SalesOrder::query()->where('referenceable_id', $service->id)->firstOrFail();

        $this->submitSalesOrder($salesOrder)->assertStatus(422)->assertJsonValidationErrors('items');
    }

    /** @return array<string, array{0: class-string}> */
    public static function otherSalesOrderSources(): array {
        return ['work order' => [WorkOrder::class], 'asset service' => [AssetService::class]];
    }

    /** @param  class-string  $sourceClass */
    private function source(string $sourceClass, FormStatus $status): Model {
        $sourceClass::initPermissions();
        $source = $sourceClass === AssetService::class
            ? AssetService::factory()->create(['branch_id' => $this->branch->id])
            : WorkOrder::create(['code' => 'WO-' . Str::random(6), 'date' => now(), 'created_by_id' => $this->user->id, 'branch_id' => $this->branch->id]);
        $this->setStatus($source->getTable(), $source->id, $status);

        return $source;
    }

    /** @param  class-string  $sourceClass */
    #[DataProvider('otherSalesOrderSources')]
    public function test_the_header_source_of_a_sales_order_is_saved_and_blocks_its_cancel(string $sourceClass): void {
        InternalOrder::initPermissions();
        $source = $this->source($sourceClass, FormStatus::APPROVED);

        $this->storeSalesOrder($sourceClass, $source->id)->assertRedirect();

        $this->assertDatabaseHas('sales_orders', ['referenceable_type' => $sourceClass, 'referenceable_id' => $source->id]);
        $salesOrderId = DB::table('sales_orders')->where('referenceable_id', $source->id)->value('id');
        $this->setStatus('sales_orders', $salesOrderId, FormStatus::TO_DELIVER);
        $this->assertTrue($source->hasActiveDownstream());
        $session                              = $this->bothPermissions();
        $session['permissions'][$sourceClass] = [0 => [['model' => $sourceClass, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'cancel' => true]]]];
        $route                                = $sourceClass === AssetService::class ? 'assetServices.cancel' : 'workOrders.cancel';
        $this->actingAs($this->user)->withSession($session)
            ->putJson(route($route, $source->id))
            ->assertStatus(422)
            ->assertJsonPath('message', SourceDocumentGuard::dependentsMessage($source->fresh()));

        $this->setStatus('sales_orders', $salesOrderId, FormStatus::CANCELED);
        $this->assertFalse($source->hasActiveDownstream());
    }

    /** @param  class-string  $sourceClass */
    #[DataProvider('otherSalesOrderSources')]
    public function test_a_draft_or_canceled_source_is_rejected(string $sourceClass): void {
        foreach ([FormStatus::DRAFT, FormStatus::CANCELED] as $status) {
            $source = $this->source($sourceClass, $status);

            $this->storeSalesOrder($sourceClass, $source->id)->assertStatus(422)->assertJsonValidationErrors('referenceable_id');
        }
    }

    public function test_a_sales_order_line_alone_blocks_canceling_its_asset_service(): void {
        InternalOrder::initPermissions();
        $service = $this->source(AssetService::class, FormStatus::APPROVED);
        $this->storeSalesOrder(Quotation::class, $this->quotation(FormStatus::SUBMITTED)->id)->assertRedirect();
        $salesOrderId = DB::table('sales_orders')->value('id');
        $this->setStatus('sales_orders', $salesOrderId, FormStatus::TO_DELIVER);
        DB::table('sales_order_items')->where('sales_order_id', $salesOrderId)->update(['referenceable_type' => AssetService::class, 'referenceable_id' => $service->id]);

        $this->assertTrue($service->hasActiveDownstream());
    }

    public function test_a_work_order_is_marked_ordered_only_when_its_quantity_is_used_up(): void {
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);
        $workOrder = $this->source(WorkOrder::class, FormStatus::PENDING);
        WorkOrderItem::create(['work_order_id' => $workOrder->id, 'item_variant_id' => $this->variant->id, 'quantity' => 4, 'conversion_factor' => 1]);

        foreach ([false, true] as $usedUp) {
            // Tiap Sales Order memuat 2 dari 4.
            $this->storeSalesOrder(WorkOrder::class, $workOrder->id)->assertRedirect();
            $salesOrder = SalesOrder::query()->whereJsonContains('status', FormStatus::DRAFT->value)->where('referenceable_id', $workOrder->id)->firstOrFail();
            $this->actingAs($this->user)->withSession($this->bothPermissions())
                ->putJson(route('salesOrders.submit', $salesOrder))
                ->assertRedirect();

            $this->assertSame($usedUp, (bool) ($workOrder->fresh()->additional_data['order'] ?? false));
        }
    }

    public function test_repeated_work_order_items_share_the_ordered_quantity(): void {
        $workOrder = $this->source(WorkOrder::class, FormStatus::PENDING);
        foreach ([3, 2] as $quantity) {
            // Sebagian sudah dipindahkan: `remaining_quantity` (stok siap dikurangi dipindahkan) bukan sisa pesanan.
            WorkOrderItem::create(['work_order_id' => $workOrder->id, 'item_variant_id' => $this->variant->id, 'quantity' => $quantity, 'transferred_quantity' => 1, 'conversion_factor' => 1]);
        }
        $this->assertEqualsWithDelta(5.0, WorkOrder::findOrFail($workOrder->id)->unorderedLines()->sum('quantity'), 0.0001);
        $this->storeSalesOrder(WorkOrder::class, $workOrder->id)->assertRedirect();
        DB::table('sales_orders')->where('referenceable_id', $workOrder->id)->update(['status' => json_encode([FormStatus::TO_DELIVER->value])]);
        DB::table('sales_order_items')->update(['quantity' => 3, 'conversion_factor' => 1]);

        $this->assertEqualsWithDelta(2.0, WorkOrder::findOrFail($workOrder->id)->unorderedLines()->sum('quantity'), 0.0001);
    }

    public function test_the_asset_service_source_of_an_internal_order_is_saved(): void {
        InternalOrder::initPermissions();
        $service = $this->source(AssetService::class, FormStatus::APPROVED);
        $unitId  = $this->makeItemUnit()->id;
        DB::table('item_variants')->where('id', $this->variant->id)->update(['is_stock_item' => false]);
        $session                                      = $this->permissionSession();
        $session['permissions'][InternalOrder::class] = [0 => [['model' => InternalOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true, 'create' => true]]]];

        $this->actingAs($this->user)->withSession($session)
            ->postJson(route('internalOrders.store'), [
                'date'               => '2026-09-23 03:00:00',
                'referenceable_type' => AssetService::class,
                'referenceable_id'   => $service->id,
                'items'              => [['id' => 'new1', 'item' => ['id' => $this->variant->id], 'unit' => ['id' => $unitId], 'quantity' => 1]],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('internal_orders', ['referenceable_type' => AssetService::class, 'referenceable_id' => $service->id]);
    }

    public function test_the_opportunity_source_of_a_quotation_is_saved(): void {
        Opportunity::initPermissions();
        $opportunity = Opportunity::create(['title' => 'Peluang']);

        $quotation = $this->storeQuotation(['referenceable_type' => Opportunity::class, 'referenceable_id' => $opportunity->id]);

        $this->assertSame(Opportunity::class, $quotation->referenceable_type);
        $this->assertSame($opportunity->id, $quotation->referenceable_id);
    }

    public function test_an_unusable_source_is_rejected_instead_of_dropped(): void {
        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->postJson(route('salesOrders.store'), $this->salesOrderPayload(Customer::class, $this->customer->id))
            ->assertStatus(422)
            ->assertJsonValidationErrors('referenceable_id');
    }

    public function test_a_sales_order_can_be_submitted_after_the_opportunity_behind_its_quotation_was_deleted(): void {
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);
        Opportunity::initPermissions();
        $opportunity = Opportunity::create(['title' => 'Peluang']);
        $quotation   = $this->storeQuotation(['referenceable_type' => Opportunity::class, 'referenceable_id' => $opportunity->id]);
        $this->setStatus('quotations', $quotation->id, FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $salesOrder = SalesOrder::query()->where('referenceable_id', $quotation->id)->firstOrFail();
        $opportunity->delete();

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('salesOrders.submit', $salesOrder))
            ->assertRedirect();
    }

    /** W5A-18: cabang perusahaan bukan cabang pelanggan. */
    public function test_a_branch_that_is_not_the_customers_is_refused(): void {
        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $payload   = [...$this->salesOrderPayload(Quotation::class, $quotation->id), 'customer_branch' => ['id' => $this->branch->id]];

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->postJson(route('salesOrders.store'), $payload)
            ->assertJsonValidationErrors('customer_branch.id');
    }
}
