<?php

namespace Tests\Feature\CRM;

use App\Enums\FormStatus;
use App\Models\Asset\AssetService;
use App\Models\CRM\Opportunity;
use App\Models\CRM\Quotation;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Models\User\User;
use Database\Factories\Core\BranchFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sales Order dari Quotation: tautan tersimpan, sumber draft atau batal ditolak, dan Quotation tidak bisa dibatalkan
 * selama Sales Order-nya berlaku (termasuk di cabang lain).
 */
class QuotationSalesOrderLinkTest extends QuotationTestCase {
    private ?string $itemUnitId = null;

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
        return $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->postJson(route('salesOrders.store'), $this->salesOrderPayload(Quotation::class, $quotation->id));
    }

    /** @return array<string, mixed> */
    private function salesOrderPayload(string $sourceType, string $sourceId): array {
        return [
            'date'               => '2026-09-23 03:00:00',
            'customer'           => ['id' => $this->customer->id],
            'customer_branch'    => ['id' => $this->branch->id],
            'referenceable_type' => $sourceType,
            'referenceable_id'   => $sourceId,
            'items'              => [['id' => 'new1', 'item' => ['id' => $this->variant->id], 'unit' => ['id' => $this->itemUnitId ??= $this->makeItemUnit()->id], 'quantity' => 2, 'price' => 100]],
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
            ->assertJsonPath('message', __('core/errors.cancel_downstream_first'));

        $this->setStatus('sales_orders', $salesOrder->id, FormStatus::CANCELED);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('quotations.cancel', $quotation))
            ->assertRedirect();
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

    public function test_submit_cancels_drafts_of_other_users_with_a_json_status(): void {
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);

        $quotation = $this->quotation(FormStatus::SUBMITTED);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $other = SalesOrder::query()->where('referenceable_id', $quotation->id)->firstOrFail();
        DB::table('sales_orders')->where('id', $other->id)->update(['created_by_id' => User::factory()->create()->id]);
        $this->storeSalesOrderFrom($quotation)->assertRedirect();
        $mine = SalesOrder::query()->where('referenceable_id', $quotation->id)->whereKeyNot($other->id)->firstOrFail();

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->putJson(route('salesOrders.submit', $mine))
            ->assertRedirect();

        // Nilai mentah: string polos `canceled` bukan JSON dan ditolak MySQL.
        $this->assertSame('["canceled"]', DB::table('sales_orders')->where('id', $other->id)->value('status'));
    }

    /** @return array<string, array{0: class-string}> */
    public static function otherSalesOrderSources(): array {
        return ['work order' => [WorkOrder::class], 'asset service' => [AssetService::class]];
    }

    /** @param  class-string  $sourceClass */
    #[DataProvider('otherSalesOrderSources')]
    public function test_the_header_source_of_a_sales_order_is_saved(string $sourceClass): void {
        $sourceClass::initPermissions();
        $source = $sourceClass === AssetService::class
            ? AssetService::factory()->create(['branch_id' => $this->branch->id])
            : WorkOrder::create(['code' => 'WO-LINK', 'date' => now(), 'created_by_id' => $this->user->id, 'branch_id' => $this->branch->id]);

        $this->actingAs($this->user)->withSession($this->bothPermissions())
            ->postJson(route('salesOrders.store'), $this->salesOrderPayload($sourceClass, $source->id))
            ->assertRedirect();

        $this->assertDatabaseHas('sales_orders', ['referenceable_type' => $sourceClass, 'referenceable_id' => $source->id]);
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
}
