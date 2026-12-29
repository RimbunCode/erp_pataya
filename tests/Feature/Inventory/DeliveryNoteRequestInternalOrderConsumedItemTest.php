<?php

namespace Tests\Feature\Inventory;

use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\Customer;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Requirement 3.4, spec asset-service-internal-order: validasi
 * DeliveryNoteItem.quantity tidak melebihi AssetServiceConsumedItem.quantity
 * sebelumnya hanya berlaku utk baris referenceable_type=SalesOrderItem — baris
 * dari InternalOrderItem di-skip tanpa validasi apapun. Sekarang disamakan.
 */
class DeliveryNoteRequestInternalOrderConsumedItemTest extends TestCase {
    use RefreshDatabase;

    private function makeInternalOrderItemForConsumedItem(float $consumedQuantity): InternalOrderItem {
        $assetService = AssetService::factory()->create();
        $consumedItem = AssetServiceConsumedItem::factory()->create([
            'asset_service_id' => $assetService->id,
            'quantity'         => $consumedQuantity,
        ]);

        InternalOrder::initPermissions();
        $internalOrder = InternalOrder::create([
            'code'          => fake()->unique()->bothify('IO-####'),
            'date'          => now(),
            'created_by_id' => User::factory()->create()->id,
        ]);

        return InternalOrderItem::create([
            'internal_order_id'  => $internalOrder->id,
            'item_id'            => ItemVariant::factory()->create()->id,
            'quantity'           => $consumedQuantity,
            'referenceable_type' => AssetServiceConsumedItem::class,
            'referenceable_id'   => $consumedItem->id,
        ]);
    }

    private function validate(array $item): Validator {
        $data = ['items' => [$item]];

        $validator = ValidatorFacade::make($data, [
            'items.*.referenceable_type' => ['nullable', 'string'],
            'items.*.referenceable_id'   => ['nullable', 'string'],
            'items.*.quantity'           => ['nullable', 'numeric'],
        ]);

        $request = DeliveryNoteRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $request->withValidator($validator);

        return $validator;
    }

    #[Test]
    public function rejects_quantity_exceeding_consumed_item_from_internal_order(): void {
        $ioItem = $this->makeInternalOrderItemForConsumedItem(5);

        $validator = $this->validate([
            'id'                 => (string) Str::ulid(),
            'referenceable_type' => InternalOrderItem::class,
            'referenceable_id'   => $ioItem->id,
            'quantity'           => 10,
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('items.0.quantity', $validator->errors()->toArray());
    }

    #[Test]
    public function checks_every_sourced_row_with_a_fixed_number_of_unit_queries(): void {
        $io = $this->makeInternalOrderItemForConsumedItem(5);
        SalesOrder::initPermissions();
        $consumed = AssetServiceConsumedItem::factory()->create(['asset_service_id' => AssetService::factory()->create()->id, 'quantity' => 5]);
        $so       = SalesOrderItem::create([
            'sales_order_id'     => SalesOrder::create([
                'code'          => fake()->unique()->bothify('SO-####'),
                'date'          => now(),
                'customer_id'   => Customer::query()->create(['name' => 'C-' . Str::random(8), 'is_disabled' => false])->id,
                'created_by_id' => User::factory()->create()->id,
            ])->id,
            'item_id'            => ItemVariant::factory()->create()->id,
            'quantity'           => 5,
            'price'              => 0,
            'referenceable_type' => AssetServiceConsumedItem::class,
            'referenceable_id'   => $consumed->id,
        ]);
        // Baris pesanan longgar, supaya hanya batas sparepart yang bisa menolak.
        DB::table('internal_order_items')->where('id', $io->id)->update(['quantity' => 100]);
        DB::table('sales_order_items')->where('id', $so->id)->update(['quantity' => 100]);
        $row = fn (string $class, string $id, float $quantity): array => ['id' => (string) Str::ulid(), 'referenceable_type' => $class, 'referenceable_id' => $id, 'quantity' => $quantity, 'source_warehouse' => ['id' => 'w1'], 'unit' => ['id' => (string) Str::ulid()]];
        $run = function (array $rows): array {
            $data      = ['items' => $rows];
            $validator = ValidatorFacade::make($data, ['items.*.quantity' => ['nullable', 'numeric']]);
            $request   = DeliveryNoteRequest::create('/', 'POST', $data);
            $request->setContainer(app());
            $request->withValidator($validator);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $errors  = $validator->errors()->toArray();
            $queries = count(array_filter(DB::getQueryLog(), fn (array $log): bool => str_contains($log['query'], 'item_units')));
            DB::disableQueryLog();

            return [$errors, $queries];
        };

        [$errors, $two] = $run([$row(InternalOrderItem::class, $io->id, 5), $row(SalesOrderItem::class, $so->id, 6)]);
        $this->assertArrayNotHasKey('items.0.quantity', $errors);
        $this->assertArrayHasKey('items.1.quantity', $errors);

        [, $four] = $run([$row(InternalOrderItem::class, $io->id, 1), $row(SalesOrderItem::class, $so->id, 1), $row(InternalOrderItem::class, $io->id, 1), $row(SalesOrderItem::class, $so->id, 1)]);
        $this->assertSame($two, $four);
    }

    #[Test]
    public function accepts_quantity_within_consumed_item_from_internal_order(): void {
        $ioItem = $this->makeInternalOrderItemForConsumedItem(5);

        $validator = $this->validate([
            'id'                 => (string) Str::ulid(),
            'referenceable_type' => InternalOrderItem::class,
            'referenceable_id'   => $ioItem->id,
            'quantity'           => 5,
            'source_warehouse'   => ['id' => 'w1'],
            'unit'               => ['id' => 'u1'],
        ]);

        $this->assertFalse($validator->fails());
    }
}
