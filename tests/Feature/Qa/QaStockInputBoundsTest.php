<?php

namespace Tests\Feature\Qa;

use App\Http\Requests\Core\ApprovalDecisionRequest;
use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Inventory\ItemRequest;
use App\Http\Requests\Inventory\StockEntryRequest;
use App\Http\Requests\Inventory\UnitRequest;
use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Http\Requests\Purchase\PurchaseReceiptRequest;
use App\Http\Requests\Purchase\PurchaseRequestRequest;
use App\Http\Requests\Sales\InternalOrderRequest;
use App\Http\Requests\Sales\SalesOrderRequest;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\SalesOrder;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** QA 21 Desember 2026: V-27 (nilai ekstrem jadi pesan validasi), V-31 (faktor konversi), V-09 (wajib gudang). */
class QaStockInputBoundsTest extends TestCase {
    use RefreshDatabase;

    /**
     * Galat aturan field asli FormRequest untuk satu field (aturan `exists`/`unique` field lain tidak ikut).
     *
     * @param  class-string  $class
     * @param  array<string, mixed>  $data
     */
    private function failsOn(string $class, array $data, string $ruleKey): bool {
        $request = $class::create('/', 'POST', $data);
        $request->setContainer(app());

        return Validator::make($data, [$ruleKey => $request->rules()[$ruleKey]])->fails();
    }

    /** @return array<string, array{0: class-string, 1: string}> */
    public static function dateFields(): array {
        return [
            'stock entry'      => [StockEntryRequest::class, 'date'],
            'delivery note'    => [DeliveryNoteRequest::class, 'delivery_date'],
            'purchase request' => [PurchaseRequestRequest::class, 'date'],
            'purchase order'   => [PurchaseOrderRequest::class, 'date'],
            'purchase receipt' => [PurchaseReceiptRequest::class, 'date'],
            'sales order'      => [SalesOrderRequest::class, 'date'],
            'internal order'   => [InternalOrderRequest::class, 'date'],
        ];
    }

    #[DataProvider('dateFields')]
    public function test_dates_outside_the_column_range_are_validation_errors(string $class, string $field): void {
        $this->assertTrue($this->failsOn($class, [$field => '1900-01-01'], $field));
        $this->assertTrue($this->failsOn($class, [$field => '2100-01-01'], $field));
        $this->assertTrue($this->failsOn($class, [$field => '10000-01-01'], $field));
        $this->assertTrue($this->failsOn($class, [$field => '12026-01-01T00:00:00.000Z'], $field));
        $this->assertFalse($this->failsOn($class, [$field => '2026-12-21T17:00:00.000Z'], $field));
        $this->assertFalse($this->failsOn($class, [$field => '2026-12-21'], $field));
    }

    /** @return array<string, array{0: class-string}> */
    public static function quantityRequests(): array {
        return array_map(fn (array $case): array => [$case[0]], self::dateFields());
    }

    #[DataProvider('quantityRequests')]
    public function test_extreme_quantities_are_validation_errors(string $class): void {
        $this->assertTrue($this->failsOn($class, ['items' => [['quantity' => '1e300']]], 'items.*.quantity'));
        $this->assertFalse($this->failsOn($class, ['items' => [['quantity' => 1000]]], 'items.*.quantity'));
    }

    #[DataProvider('quantityRequests')]
    public function test_fractional_quantities_are_accepted(string $class): void {
        $this->assertFalse($this->failsOn($class, ['items' => [['quantity' => 0.5]]], 'items.*.quantity'));
        $this->assertTrue($this->failsOn($class, ['items' => [['quantity' => -1]]], 'items.*.quantity'));
        // Penerimaan boleh 0: barang yang tidak datang pada baris PO.
        $this->assertSame($class !== PurchaseReceiptRequest::class, $this->failsOn($class, ['items' => [['quantity' => 0]]], 'items.*.quantity'));
    }

    public function test_fixed_asset_items_need_whole_quantities_on_purchase_documents(): void {
        $asset  = ItemVariantFactory::new()->create(['item_id' => ItemFactory::new()->create(['is_fixed_asset' => true])->id]);
        $common = ItemVariantFactory::new()->create(['item_id' => ItemFactory::new()->create(['is_fixed_asset' => false])->id]);
        $row    = fn (ItemVariant $variant, mixed $quantity): array => ['item' => ['id' => $variant->id], 'quantity' => $quantity];

        $validator = Validator::make([], []);
        InputBounds::assertWholeFixedAssets($validator, [$row($asset, 0.5), $row($asset, '2.5'), $row($asset, '2'), $row($common, 0.5), ['item' => ['id' => strtoupper($asset->id)], 'quantity' => 1.5]]);
        $this->assertSame(['items.0.quantity', 'items.1.quantity', 'items.4.quantity'], $validator->errors()->keys());

        $request = PurchaseRequestRequest::create('/', 'POST', ['items' => [$row($asset, 1.5)]]);
        $request->setContainer(app());
        $validator = Validator::make($request->all(), []);
        $request->withValidator($validator);
        $this->assertSame(['items.0.quantity'], $validator->errors()->keys());
    }

    public function test_rejecting_an_approval_requires_a_reason(): void {
        $rules = (new ApprovalDecisionRequest)->rules();
        $this->assertTrue(Validator::make(['decision' => 'reject'], $rules)->errors()->has('notes'));
        $this->assertTrue(Validator::make(['decision' => 'reject', 'notes' => null], $rules)->errors()->has('notes'));
        $this->assertTrue(Validator::make(['decision' => 'reject', 'notes' => 'Harga salah'], $rules)->passes());
        $this->assertTrue(Validator::make(['decision' => 'approve', 'notes' => null], $rules)->passes());
    }

    public function test_rent_cannot_end_before_it_starts(): void {
        $rent = fn (int $to): array => ['rent_date' => ['from' => now()->addDays(10)->toDateString(), 'to' => now()->addDays($to)->toDateString()]];

        $this->assertTrue($this->failsOn(SalesOrderRequest::class, $rent(9), 'rent_date.to'));
        $this->assertFalse($this->failsOn(SalesOrderRequest::class, $rent(10), 'rent_date.to'));
    }

    public function test_rent_dates_of_a_draft_can_move_earlier(): void {
        $fails = function (?int $storedStart, int $from, int $to): bool {
            $data    = ['rent_date' => ['from' => now()->addDays($from)->toDateString(), 'to' => now()->addDays($to)->toDateString()]];
            $request = SalesOrderRequest::create('/', 'PUT', $data);
            $request->setContainer(app());
            $order = $storedStart === null ? null : (new SalesOrder)->forceFill(['start_date' => now()->addDays($storedStart)]);
            $request->setRouteResolver(fn () => tap(new Route('PUT', '/', []), function (Route $route) use ($request, $order): void {
                $route->bind($request);
                $route->setParameter('salesOrder', $order);
            }));

            return Validator::make($data, ['rent_date.to' => $request->rules()['rent_date.to']])->fails();
        };

        $this->assertFalse($fails(10, 5, 8), 'dimajukan, masih di masa depan');
        $this->assertFalse($fails(-20, -20, -5), 'draft yang sudah mulai');
        $this->assertTrue($fails(10, -8, -5), 'seluruhnya sudah lewat');
        $this->assertTrue($fails(null, -8, -5), 'sewa baru yang sudah berakhir');
    }

    public function test_extreme_prices_and_document_totals_are_validation_errors(): void {
        $this->assertTrue($this->failsOn(PurchaseOrderRequest::class, ['items' => [['rate' => 1e20]]], 'items.*.rate'));
        $this->assertTrue($this->failsOn(SalesOrderRequest::class, ['items' => [['price' => 1e20]]], 'items.*.price'));
        $this->assertTrue($this->failsOn(StockEntryRequest::class, ['items' => [['basic_rate' => 1e20]]], 'items.*.basic_rate'));

        // Masing-masing di bawah batas, hasil kalinya tidak muat di kolom jurnal.
        $huge = [['quantity' => 1e8, 'rate' => 1e11, 'price' => 1e11, 'basic_rate' => 1e11]];
        foreach ([PurchaseOrderRequest::class, SalesOrderRequest::class, StockEntryRequest::class] as $class) {
            $this->assertTrue($this->failsOn($class, ['items' => $huge], 'items'), $class);
            $this->assertFalse($this->failsOn($class, ['items' => [['quantity' => 10, 'rate' => 1000, 'price' => 1000, 'basic_rate' => 1000]]], 'items'), $class);
        }
        $this->assertTrue($this->failsOn(PurchaseOrderRequest::class, ['exchange_rate' => 100000, 'items' => [['quantity' => 1e6, 'rate' => 1e6]]], 'items'), 'kurs ikut dihitung');
    }

    public function test_conversion_factor_must_be_positive_and_may_be_fractional(): void {
        $cases = [
            [UnitRequest::class, 'conversion_factor', fn ($value) => ['conversion_factor' => $value]],
            [ItemRequest::class, 'uoms.*.conversion_factor', fn ($value) => ['uoms' => [['conversion_factor' => $value]]]],
            [StockEntryRequest::class, 'items.*.conversion_factor', fn ($value) => ['items' => [['conversion_factor' => $value]]]],
        ];
        foreach ($cases as [$class, $key, $data]) {
            $this->assertTrue($this->failsOn($class, $data(0), $key), "{$class} 0");
            $this->assertTrue($this->failsOn($class, $data(-1), $key), "{$class} -1");
            $this->assertFalse($this->failsOn($class, $data(0.5), $key), "{$class} 0.5");
        }
    }

    public function test_stock_entry_requires_the_warehouse_that_matches_its_type(): void {
        $expected = [
            'item_issue'       => [true, false],
            'item_consumption' => [true, false],
            'item_receipt'     => [false, true],
            'item_transfer'    => [true, true],
        ];
        $rules = (new StockEntryRequest)->rules();
        $only  = array_intersect_key($rules, array_flip(['items.*.source_warehouse.id', 'items.*.target_warehouse.id']));

        foreach ($expected as $type => [$source, $target]) {
            $errors = Validator::make(['type' => $type, 'items' => [['quantity' => 1]]], $only)->errors();
            $this->assertSame([$source, $target], [$errors->has('items.0.source_warehouse.id'), $errors->has('items.0.target_warehouse.id')], $type);
        }
    }
}
