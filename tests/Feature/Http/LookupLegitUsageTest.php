<?php

namespace Tests\Feature\Http;

use App\Models\Asset\Asset;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentTermTemplate;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\Category;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemBarcode;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Services\Core\Lookup\LookupRelations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026: setiap `with` dan `select` literal yang dikirim frontend harus tetap lolos
 * daftar-izin relasi. Daftar disalin dari `resources/js/Pages` (form dokumen, LinkModel, SelectModel).
 */
class LookupLegitUsageTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
    }

    /**
     * @return array<string, array{0: class-string, 1: list<string>}>
     */
    public static function frontendRelations(): array {
        $invoiceRows = ['currency', 'items', 'items.item', 'items.tax', 'items.unit'];
        $schedules   = ['paymentSchedules', 'paymentSchedules.paymentMethod'];

        return [
            'asset form: item'                  => [Item::class, ['variants']],
            'asset form: purchase receipt item' => [PurchaseReceiptItem::class, ['item.item', 'purchaseReceipt']],
            'asset form: purchase invoice item' => [PurchaseInvoiceItem::class, ['item.item', 'purchaseInvoice']],
            'item variant dropdowns'            => [ItemVariant::class, ['defaultUom', 'item', 'item.category', 'category']],
            'payment method'                    => [PaymentMethod::class, ['defaultAccount']],
            'payment entry: sales invoice'      => [SalesInvoice::class, ['currency', ...$schedules, 'paymentSchedules.paymentMethod.defaultAccount', 'customer', 'debitAccount']],
            'payment entry: purchase invoice'   => [PurchaseInvoice::class, ['currency', ...$schedules, 'paymentSchedules.paymentMethod.defaultAccount', 'supplier', 'creditAccount']],
            'payment term template'             => [PaymentTermTemplate::class, ['items', 'items.paymentMethod']],
            'invoice: purchase order item'      => [PurchaseOrderItem::class, ['item', 'unit', 'tax', 'targetWarehouse', 'targetWarehouse.branch']],
            'invoice: purchase order'           => [PurchaseOrder::class, [...$invoiceRows, ...$schedules, 'supplier', 'items.targetWarehouse', 'items.targetWarehouse.branch']],
            'return: purchase invoice'          => [PurchaseInvoice::class, [...$invoiceRows, 'supplier', 'purchaseOrder', 'creditAccount', 'expenseHeadAccount']],
            'supplier and customer branches'    => [Supplier::class, ['branches']],
            'customer branches'                 => [Customer::class, ['branches']],
            'invoice: sales order item'         => [SalesOrderItem::class, ['item', 'asset', 'unit', 'tax', 'sourceWarehouse', 'sourceWarehouse.branch']],
            'invoice: sales order'              => [SalesOrder::class, [...$invoiceRows, ...$schedules, 'customer', 'customerBranch', 'items.asset', 'items.sourceWarehouse', 'items.sourceWarehouse.branch']],
            'return: sales invoice'             => [SalesInvoice::class, [...$invoiceRows, 'customer', 'customerBranch', 'salesOrder', 'debitAccount', 'items.asset']],
            'delivery: internal order item'     => [InternalOrderItem::class, ['item', 'unit', 'sourceWarehouse', 'sourceWarehouse.branch']],
            'delivery: internal order'          => [InternalOrder::class, ['items', 'branch', 'items.item', 'items.unit', 'items.sourceWarehouse', 'items.sourceWarehouse.branch']],
            'return: delivery note'             => [DeliveryNote::class, ['referenceable', 'referenceTo', 'customer', 'customerBranch', 'items', 'items.referenceable', 'items.asset', 'items.unit', 'items.sourceWarehouse']],
            'category'                          => [Category::class, ['defaultUnit']],
            'item unit'                         => [ItemUnit::class, ['unit']],
            // Form Internal Order juga meminta `defaultUom`, yang tidak ada di ItemBarcode (dibuang oleh daftar-izin).
            'barcode'                        => [ItemBarcode::class, ['item', 'unit']],
            'receipt: purchase receipt'      => [PurchaseReceipt::class, ['purchaseOrder', 'supplier', 'items', 'items.item', 'items.unit', 'items.targetWarehouse']],
            'select model: work order'       => [WorkOrder::class, ['items']],
            'select model: purchase request' => [PurchaseRequest::class, ['items']],
            'asset lookup'                   => [Asset::class, []],
            // Form Finance Engine (pajak banyak per baris, Payment Entry, Penawaran).
            'finance: quotation item'          => [ItemVariant::class, ['defaultUom']],
            'finance: sales order item'        => [SalesOrderItem::class, ['item', 'asset', 'unit', 'tax', 'taxes']],
            'finance: purchase order item'     => [PurchaseOrderItem::class, ['item', 'unit', 'tax', 'taxes']],
            'finance: purchase receipt item'   => [PurchaseReceiptItem::class, ['item', 'unit']],
            'finance: sales order'             => [SalesOrder::class, ['customer', 'customerBranch', 'currency', 'items', 'items.item', 'items.asset', 'items.tax', 'items.taxes', 'items.unit', ...$schedules]],
            'finance: purchase order'          => [PurchaseOrder::class, ['supplier', 'currency', 'items', 'items.item', 'items.tax', 'items.taxes', 'items.unit', ...$schedules]],
            'finance: sales invoice return'    => [SalesInvoice::class, ['customer', 'customerBranch', 'salesOrder', 'debitAccount', 'currency', 'items', 'items.item', 'items.asset', 'items.tax', 'items.taxes', 'items.unit']],
            'finance: purchase invoice return' => [PurchaseInvoice::class, ['supplier', 'purchaseOrder', 'creditAccount', 'expenseHeadAccount', 'currency', 'items', 'items.item', 'items.tax', 'items.taxes', 'items.unit']],
            'finance: payment entry sales'     => [SalesInvoice::class, ['currency', ...$schedules, 'customer']],
            'finance: payment entry purchase'  => [PurchaseInvoice::class, ['currency', ...$schedules, 'supplier']],
        ];
    }

    public function test_select_model_relations_resolve_to_a_target_model(): void {
        // `from.<model>.selects` pada SelectModel (Purchase Order, Purchase Request, Sales Order); `select` butuh model tujuan.
        $this->assertSame(WorkOrderItem::class, LookupRelations::resolve(WorkOrder::class, 'items')['related'] ?? null);
        $this->assertSame(PurchaseRequestItem::class, LookupRelations::resolve(PurchaseRequest::class, 'items')['related'] ?? null);
    }

    /**
     * @param  class-string  $model
     * @param  list<string>  $paths
     */
    #[DataProvider('frontendRelations')]
    public function test_relations_requested_by_the_frontend_are_declared(string $model, array $paths): void {
        $missing = \array_values(\array_filter($paths, fn (string $path) => LookupRelations::resolve($model, $path) === null));

        $this->assertSame([], $missing, $model);
    }
}
