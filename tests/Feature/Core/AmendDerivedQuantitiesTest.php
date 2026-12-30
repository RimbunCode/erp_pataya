<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Amend pesanan tidak boleh membawa jumlah terkirim, diterima, atau tertagih dokumen asal.
 */
class AmendDerivedQuantitiesTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesOrder::class, PurchaseOrder::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
    }

    /** @return array<string, array{0: class-string, 1: class-string, 2: string, 3: list<string>}> */
    public static function orders(): array {
        return [
            'sales order'    => [SalesOrder::class, SalesOrderItem::class, 'sales_order_id', ['delivered_quantity', 'billed_quantity']],
            'purchase order' => [PurchaseOrder::class, PurchaseOrderItem::class, 'purchase_order_id', ['received_quantity', 'billed_quantity']],
        ];
    }

    /**
     * @param  class-string  $orderClass
     * @param  class-string  $itemClass
     * @param  list<string>  $derived
     */
    #[DataProvider('orders')]
    public function test_amended_order_lines_start_from_zero(string $orderClass, string $itemClass, string $foreignKey, array $derived): void {
        $order = $orderClass::create(['code' => 'ORD-AMEND', 'date' => now(), 'created_by_id' => $this->user->id, 'branch_id' => $this->branch->id]);
        $item  = $itemClass::create([$foreignKey => $order->id, 'item_id' => $this->makeInventoryFixture()['variant']->id, 'quantity' => 5]);
        DB::table($item->getTable())->where('id', $item->id)->update(array_fill_keys($derived, 3));

        // Revisi hanya boleh dibuat dari dokumen batal atau ditolak.
        DB::table($order->getTable())->where('id', $order->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $revision = $orderClass::findOrFail($order->id)->amend();

        $line = DB::table($item->getTable())->where($foreignKey, $revision->id)->first();
        $this->assertEqualsWithDelta(5.0, (float) $line->quantity, 0.0001);
        foreach ($derived as $column) {
            $this->assertEqualsWithDelta(0.0, (float) $line->{$column}, 0.0001, $column);
        }
    }
}
