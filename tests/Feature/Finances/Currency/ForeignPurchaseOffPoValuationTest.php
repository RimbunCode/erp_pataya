<?php

namespace Tests\Feature\Finances\Currency;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Purchase\Invoice\PurchaseOrderItemBillingChanged;
use App\Events\Purchase\Order\PurchaseOrderBillStatusRecalculationRequested;
use App\Events\Purchase\Order\PurchaseOrderReceiveStatusRecalculationRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Events\Purchase\Request\PurchaseRequestReceiveStatusRecalculationRequested;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Finances\Account;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Purchase\PurchaseReceiptService;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Purchase\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Finance Fase 4 (keputusan pemilik produk 13 Desember 2026): jalur baris receipt di luar PO, item bebas, dan
 * ALUR-2 item bebas (dengan faktor konversi) untuk Purchase Invoice valas menilai stok dalam mata uang dasar.
 * Fixture: USD 100 per unit, kurs 15.000 -> rate dasar 1.500.000.
 */
class ForeignPurchaseOffPoValuationTest extends TestCase {
    use CreatesExchangeRates, RefreshDatabase;

    private PurchaseInvoiceService $invoiceService;
    private PurchaseReceiptService $receiptService;
    private User $user;
    private Warehouse $warehouse;
    private PurchaseOrder $po;
    private ItemVariant $yVariant;
    private ItemUnit $yUnit;
    private Account $credit;
    private Account $expense;

    protected function setUp(): void {
        parent::setUp();
        $this->invoiceService = new PurchaseInvoiceService;
        $this->receiptService = new PurchaseReceiptService;

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        if (! Schema::hasColumns('accounts', ['lft', 'rgt', 'depth'])) {
            Schema::table('accounts', function ($table) {
                $table->unsignedInteger('lft')->default(0);
                $table->unsignedInteger('rgt')->default(0);
                $table->unsignedInteger('depth')->default(0);
            });
        }
        foreach ([FormatingSeries::class, Supplier::class, PurchaseOrder::class, PurchaseReceipt::class, PurchaseInvoice::class, StockLedgerEntry::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        CountryFactory::new()->create(['code' => 'IDN']);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();

        Event::fake([
            PurchaseReceiptGeneralLedgerPostingRequested::class,
            PurchaseOrderReceiveStatusRecalculationRequested::class,
            PurchaseRequestReceiveStatusRecalculationRequested::class,
            FixedAssetItemApproved::class,
            PurchaseInvoiceGeneralLedgerPostingRequested::class,
            PurchaseOrderBillStatusRecalculationRequested::class,
            PurchaseOrderItemBillingChanged::class,
        ]);

        $this->user = User::factory()->create();
        $this->user->branches()->attach(Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true])->id);
        $this->warehouse = WarehouseFactory::new()->create();
        $this->actingAs($this->user);

        $item     = ItemFactory::new()->create(['is_fixed_asset' => false]);
        $variant  = ItemVariantFactory::new()->create(['item_id' => $item->id]);
        $unit     = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $variant->update(['default_unit_id' => $unit->id]);
        $this->yVariant = $variant;
        $this->yUnit    = $itemUnit;

        $this->credit  = Account::create(['account_name' => 'Accounts Payable', 'account_number' => '2000', 'root_type' => 'liability', 'report_type' => 'balance_sheet']);
        $this->expense = Account::create(['account_name' => 'Expense Head', 'account_number' => '5000', 'root_type' => 'expense', 'report_type' => 'profit_and_loss']);

        $this->po = BaseModel::withoutEvents(fn () => PurchaseOrderFactory::new()->create([
            'supplier_id' => SupplierFactory::new()->create()->id,
            'status'      => [FormStatus::SUBMITTED],
        ]));
    }

    private function approveStandaloneReceipt(float $quantity = 6): PurchaseReceiptItem {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'              => 'PR-' . fake()->unique()->randomNumber(8),
            'date'              => now(),
            'purchase_order_id' => $this->po->id,
            'created_by_id'     => $this->user->id,
        ]));
        $row = PurchaseReceiptItem::create([
            'purchase_receipt_id' => $receipt->id,
            'item_id'             => $this->yVariant->id,
            'item_unit_id'        => $this->yUnit->id,
            'quantity'            => $quantity,
            'target_warehouse_id' => $this->warehouse->id,
        ]);
        $this->receiptService->onApproved($receipt);
        $receipt->forceFill(['submitted_at' => now(), 'status' => [FormStatus::RECEIVED]])->save();
        ModelConnection::create(['model_type' => PurchaseOrder::class, 'model_id' => $this->po->id, 'reference_type' => PurchaseReceipt::class, 'reference_id' => $receipt->id]);

        return $row->fresh();
    }

    /**
     * @param  array<string, mixed>  $itemAttrs
     * @param  array<string, mixed>  $invoiceAttrs
     */
    private function makeForeignInvoice(array $itemAttrs, array $invoiceAttrs = []): PurchaseInvoiceItem {
        $invoice = BaseModel::withoutEvents(fn () => PurchaseInvoice::create([
            'code'                    => 'PI-' . fake()->unique()->randomNumber(8),
            'date'                    => now(),
            'purchase_order_id'       => $this->po->id,
            'credit_account_id'       => $this->credit->id,
            'expanse_head_account_id' => $this->expense->id,
            'created_by_id'           => $this->user->id,
            'currency_code'           => 'USD',
            'base_currency_code'      => 'IDR',
            'exchange_rate'           => 15000,
            ...$invoiceAttrs,
        ]));
        $invoiceItem = PurchaseInvoiceItem::create(['purchase_invoice_id' => $invoice->id, ...$itemAttrs]);

        $this->invoiceService->onApproved($invoice);
        $invoice->forceFill(['submitted_at' => now()])->save();
        ModelConnection::create(['model_type' => PurchaseOrder::class, 'model_id' => $this->po->id, 'reference_type' => PurchaseInvoice::class, 'reference_id' => $invoice->id]);

        return $invoiceItem->fresh();
    }

    private function yStock(): Stock {
        return Stock::where('item_variant_id', $this->yVariant->id)->where('warehouse_id', $this->warehouse->id)->firstOrFail();
    }

    private function valuedEntry(): StockLedgerEntry {
        return StockLedgerEntry::where('item_id', $this->yVariant->id)->where('referenceable_type', PurchaseReceipt::class)->where('is_valuated', true)->firstOrFail();
    }

    #[Test]
    public function receipt_row_invoice_values_stock_in_base_currency(): void {
        $row = $this->approveStandaloneReceipt(6);

        $this->makeForeignInvoice(['purchase_receipt_item_id' => $row->id, 'item_id' => $row->item_id, 'quantity' => 6, 'rate' => 100]);

        $this->assertEqualsWithDelta(9000000.0, (float) $this->valuedEntry()->change_in_stock_value, 1e-4);
        $this->assertEqualsWithDelta(1500000.0, (float) $this->yStock()->stock_queue[0]['rate'], 1e-4);
        Event::assertDispatched(PurchaseInvoiceGeneralLedgerPostingRequested::class, fn ($e) => abs($e->totalStockGL - 9000000.0) < 1e-4);
    }

    #[Test]
    public function free_item_invoice_values_stock_in_base_currency(): void {
        $this->approveStandaloneReceipt(6);

        $this->makeForeignInvoice(['item_id' => $this->yVariant->id, 'quantity' => 10, 'rate' => 100]);

        $this->assertEqualsWithDelta(9000000.0, (float) $this->valuedEntry()->change_in_stock_value, 1e-4);
        Event::assertDispatched(PurchaseInvoiceGeneralLedgerPostingRequested::class, fn ($e) => abs($e->totalStockGL - 9000000.0) < 1e-4);
    }

    #[Test]
    public function alur2_free_item_with_conversion_factor_values_receipt_in_base_currency_per_stock_unit(): void {
        // 5 unit faktur berfaktor 2 = 10 unit stok; USD 100 per unit faktur => 750.000 per unit stok.
        $this->makeForeignInvoice(['item_id' => $this->yVariant->id, 'quantity' => 5, 'rate' => 100, 'conversion_factor' => 2]);

        $this->approveStandaloneReceipt(6);

        $queue = $this->yStock()->stock_queue;
        $this->assertTrue($queue[0]['is_valuated']);
        $this->assertEqualsWithDelta(750000.0, (float) $queue[0]['rate'], 1e-4);
        Event::assertDispatched(PurchaseReceiptGeneralLedgerPostingRequested::class, fn ($e) => abs($e->totalRatesForGL - 4500000.0) < 1e-4);
    }

    #[Test]
    public function inverse_rate_with_eight_decimals_is_applied_as_stored(): void {
        $row = $this->approveStandaloneReceipt(1);

        // Kurs kebalikan disimpan 1/15800 pada 8 digit (0,00006329); rate dokumen 15.800.000 => nilai dasar 999,9982.
        $this->makeForeignInvoice(['purchase_receipt_item_id' => $row->id, 'item_id' => $row->item_id, 'quantity' => 1, 'rate' => 15800000], ['exchange_rate' => '0.00006329']);

        $this->assertEqualsWithDelta(15800000 * 0.00006329, (float) $this->yStock()->stock_queue[0]['rate'], 1e-6);
    }

    #[Test]
    public function cancelling_a_foreign_invoice_returns_the_stock_to_the_receipt_price(): void {
        $row  = $this->approveStandaloneReceipt(6);
        $item = $this->makeForeignInvoice(['purchase_receipt_item_id' => $row->id, 'item_id' => $row->item_id, 'quantity' => 6, 'rate' => 100]);
        $item->purchaseInvoice->forceFill(['status' => [FormStatus::UNPAID]])->save();

        $this->invoiceService->cancel($item->purchaseInvoice->fresh());

        // Keputusan 29 Desember 2026. Barang di luar PO diterima tanpa harga, jadi kembali belum dinilai.
        $this->assertEqualsWithDelta(0.0, (float) $this->yStock()->stock_queue[0]['rate'], 1e-4);
        $this->assertFalse($this->yStock()->stock_queue[0]['is_valuated']);
    }
}
