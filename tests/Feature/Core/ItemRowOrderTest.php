<?php

namespace Tests\Feature\Core;

use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\CRM\Quotation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Models\User\User;
use App\Services\Asset\AssetServiceService;
use App\Services\Purchase\PurchaseRequestService;
use App\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Keputusan 32: urutan baris barang hasil geser disimpan. */
class ItemRowOrderTest extends TestCase {
    use RefreshDatabase;

    /** @return array<string, array{class-string, string}> */
    public static function documents(): array {
        return collect([
            SalesOrder::class, InternalOrder::class, Quotation::class, SalesInvoice::class, DeliveryNote::class, PurchaseRequest::class,
            PurchaseOrder::class, PurchaseReceipt::class, PurchaseInvoice::class, StockEntry::class, WorkOrder::class,
        ])->mapWithKeys(fn (string $model) => [class_basename($model) => [$model, 'items']])
            ->put('AssetService', [AssetService::class, 'consumedItems'])->all();
    }

    #[DataProvider('documents')]
    public function test_item_relation_is_ordered_by_position_then_id(string $model, string $relation): void {
        $query  = (new $model)->{$relation}();
        $table  = $query->getRelated()->getTable();
        $orders = array_column($query->getQuery()->getQuery()->orders, 'column');

        $this->assertSame(["{$table}.position", "{$table}.id"], $orders);
        $this->assertTrue(Schema::hasColumn($table, 'position'));
    }

    public function test_number_rows_ignores_the_position_sent_by_the_client(): void {
        $this->assertSame([0, 1], array_column(Utils::numberRows([5 => ['position' => 9], 2 => []]), 'position'));
    }

    public function test_reordered_purchase_request_rows_stay_reordered(): void {
        PurchaseRequest::initPermissions();
        $this->actingAs(User::factory()->create());
        $branch = Branch::create(['name' => 'A', 'code' => 'A']);
        $row    = function (string $code, ?string $id = null): array {
            $variant = ItemVariant::factory()->create(['code' => $code]);

            return ['id' => $id ?? Str::random(5), 'item' => ['id' => $variant->id, 'code' => $code], 'unit' => ['id' => null], 'quantity' => 1];
        };
        $data        = ['date' => now(), 'branch' => ['code' => 'A'], 'branch_id' => $branch->id];
        $service     = app(PurchaseRequestService::class);
        $request     = $service->create([...$data, 'items' => [$row('ONE'), $row('TWO')]]);
        [$one, $two] = $request->items()->get()->all();

        $service->update($request, [...$data, 'items' => [$row('TWO', $two->id), $row('NEW'), $row('ONE', $one->id)]]);

        $this->assertSame(['TWO', 'NEW', 'ONE'], $request->items()->pluck('item_name')->all());
    }

    public function test_reordered_service_parts_stay_reordered(): void {
        AssetService::initPermissions();
        $this->actingAs(User::factory()->create());
        $service = AssetService::factory()->create(['asset_id' => Asset::factory()->create()->id]);
        $first   = AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id]);
        $second  = AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id]);
        $row     = fn (AssetServiceConsumedItem $part) => ['id' => $part->id, 'item' => ['id' => $part->item_id], 'unit' => ['id' => $part->item_unit_id], 'quantity' => 1];

        app(AssetServiceService::class)->update($service, ['consumedItems' => [$row($second), $row($first)]]);

        $this->assertSame([$second->id, $first->id], $service->consumedItems()->pluck('id')->all());
    }
}
