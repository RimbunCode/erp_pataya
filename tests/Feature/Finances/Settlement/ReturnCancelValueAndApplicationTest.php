<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseSetting;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesSetting;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Pembatalan retur Sales/Purchase Invoice: pemeriksaan NILAI tagihan (selain kuantitas) dan jejak penerapan tagihan yang
 * disimpan saat persetujuan (B-2), keputusan pemilik produk 12 Desember 2026.
 */
class ReturnCancelValueAndApplicationTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    private function billedOf(string $table, string $id): float {
        return (float) DB::table($table)->where('id', $id)->value('billed_quantity');
    }

    /** SO satu baris (qty 1, nilai 1000) yang sudah tertagih penuh oleh faktur asal. */
    private function billedSalesOrderItem(): array {
        SalesOrder::initPermissions();
        $order = BaseModel::withoutEvents(fn () => SalesOrderFactory::new()->create(['status' => [FormStatus::TO_DELIVER, FormStatus::BILLED]]));
        $item  = (string) Str::ulid();
        DB::table('sales_order_items')->insert([
            'id'         => $item, 'sales_order_id' => $order->id, 'item_id' => ItemVariant::factory()->create()->id,
            'quantity'   => 1, 'billed_quantity' => 1, 'price' => 1000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$order, $item];
    }

    private function purchaseOrderItem(object $original, float $billed): string {
        $id = (string) Str::ulid();
        DB::table('purchase_order_items')->insert([
            'id'       => $id, 'purchase_order_id' => $this->purchaseOrder->id, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => 1, 'billed_quantity' => $billed, 'rate' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->purchaseOrder->update(['status' => [FormStatus::BILLED]]);

        return $id;
    }

    private function offPoReceiptRow(object $original, float $quantity, float $billed): string {
        $receiptId = (string) Str::ulid();
        $headerId  = (string) Str::ulid();
        DB::table('purchase_receipts')->insert(['id' => $headerId, 'date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_receipt_items')->insert([
            'id'       => $receiptId, 'purchase_receipt_id' => $headerId, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => $quantity, 'billed_quantity' => $billed, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $receiptId;
    }

    /** Retur Sales disetujui terhadap baris SO bernilai 1000; faktur lain menagih ulang baris itu sebesar `$rebilledValue`. */
    private function salesReturnWithRebilledValue(float $rebilledValue): array {
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $return            = $this->draftSalesReturn($original->fresh(), 1000);
        DB::table('sales_invoices')->where('id', $return->id)->update(['sales_order_id' => $order->id]);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['sales_order_item_id' => $orderId]);
        app(SalesInvoiceService::class)->onApproved($return->fresh());

        $rebill = $this->bookedSalesInvoice($rebilledValue, null, null);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $rebill->id)->update(['sales_order_item_id' => $orderId]);
        // Kuantitas tertagih sengaja tetap di dalam batas: yang diuji hanya nilainya.
        DB::table('sales_order_items')->where('id', $orderId)->update(['billed_quantity' => 0]);

        return [$return, $orderId, $rebill];
    }

    private function assertValueRefused(callable $cancel): void {
        try {
            $cancel();
            $this->fail('Pembatalan yang melewati toleransi nilai tagihan harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
            $this->assertSame(__('finances/returnAgainst.cancel_exceeds_billing_value_tolerance', ['tolerance' => 0]), $e->errors()['status'][0]);
        }
    }

    public function test_canceling_a_sales_return_is_refused_when_the_billed_value_would_exceed_the_tolerance(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return, $orderId] = $this->salesReturnWithRebilledValue(1500);

        $this->assertValueRefused(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame(0.0, $this->billedOf('sales_order_items', $orderId));
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_canceling_a_sales_return_passes_when_the_billed_value_stays_within_the_tolerance(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return, $orderId] = $this->salesReturnWithRebilledValue(1000);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId));
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_a_higher_tolerance_lets_the_same_sales_cancel_pass(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 100]);
        [$return] = $this->salesReturnWithRebilledValue(1500);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_without_a_tolerance_the_sales_value_is_never_checked(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => null]);
        [$return] = $this->salesReturnWithRebilledValue(5000);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_a_value_refused_sales_cancel_writes_nothing(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return] = $this->salesReturnWithRebilledValue(1500);

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(update|insert|delete)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->assertValueRefused(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame([], $writes);
    }

    private function purchaseReturnWithRebilledValue(float $rebilledValue): array {
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $poItemId = $this->purchaseOrderItem($original, 1);
        $return   = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());

        $rebill = $this->bookedPurchaseInvoice($rebilledValue, null, null);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $rebill->id)->update(['purchase_order_item_id' => $poItemId]);
        DB::table('purchase_order_items')->where('id', $poItemId)->update(['billed_quantity' => 0]);

        return [$return, $poItemId, $rebill];
    }

    public function test_canceling_a_purchase_return_is_refused_when_the_billed_value_would_exceed_the_tolerance(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return, $poItemId] = $this->purchaseReturnWithRebilledValue(1500);

        $this->assertValueRefused(fn () => app(PurchaseInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame(0.0, $this->billedOf('purchase_order_items', $poItemId));
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_canceling_a_purchase_return_passes_when_the_billed_value_stays_within_the_tolerance(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return, $poItemId] = $this->purchaseReturnWithRebilledValue(1000);

        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('purchase_order_items', $poItemId));
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    // ------------------------------------------------------------------ B-2: jejak penerapan saat persetujuan

    public function test_approving_a_sales_return_records_the_path_and_the_applied_quantity(): void {
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $return            = $this->draftSalesReturn($original->fresh(), 1000);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['sales_order_item_id' => $orderId]);
        DB::table('sales_invoices')->where('id', $return->id)->update(['sales_order_id' => $order->id]);

        app(SalesInvoiceService::class)->onApproved($return->fresh());

        $row = DB::table('return_billing_applications')->where('return_id', $return->id)->sole();
        $this->assertSame('order_item', $row->target_type);
        $this->assertSame($orderId, $row->target_id);
        $this->assertSame(1.0, (float) $row->applied_quantity);
    }

    public function test_a_free_line_return_records_no_target(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->bookedSalesReturn($original, 400);

        $row = DB::table('return_billing_applications')->where('return_id', $return->id)->sole();
        $this->assertSame('none', $row->target_type);
        $this->assertNull($row->target_id);
        $this->assertSame(0.0, (float) $row->applied_quantity);
    }

    public function test_canceling_restores_exactly_what_a_clipped_receipt_row_lost(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 0.4);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);

        app(PurchaseInvoiceService::class)->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('purchase_receipt_items', $receiptId));
        $row = DB::table('return_billing_applications')->where('return_id', $return->id)->sole();
        $this->assertSame('receipt_item', $row->target_type);
        $this->assertSame(0.4, (float) $row->applied_quantity);

        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(0.4, $this->billedOf('purchase_receipt_items', $receiptId), 'bukan kuantitas retur penuh');
    }

    public function test_canceling_does_not_fall_to_the_receipt_row_when_the_po_item_is_soft_deleted_after_approval(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 1);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $poItemId = $this->purchaseOrderItem($original, 1);
        $return   = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());
        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId), 'persetujuan memakai jalur PO Item');

        DB::table('purchase_order_items')->where('id', $poItemId)->update(['deleted_at' => now()]);
        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId), 'baris receipt tidak pernah dikurangi persetujuan, jadi tidak ditambah');
    }

    public function test_a_return_without_a_record_still_cancels_with_the_old_behavior(): void {
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $return            = $this->draftSalesReturn($original->fresh(), 1000);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['sales_order_item_id' => $orderId]);
        DB::table('sales_invoices')->where('id', $return->id)->update(['sales_order_id' => $order->id]);
        app(SalesInvoiceService::class)->onApproved($return->fresh());
        DB::table('return_billing_applications')->where('return_id', $return->id)->delete();

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId));
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    // ------------------------------------------------------------------ tambahan review (12 Desember 2026)

    public function test_a_cancelled_billing_invoice_is_not_counted_in_the_value_check(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return, , $rebill] = $this->salesReturnWithRebilledValue(1500);
        $this->assertValueRefused(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        app(SalesInvoiceService::class)->cancel($rebill->fresh());
        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_other_active_partial_returns_reduce_the_value_after_cancel(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $returns           = [];
        foreach ([400, 600] as $amount) {
            $return = $this->draftSalesReturn($original->fresh(), $amount);
            DB::table('sales_invoices')->where('id', $return->id)->update(['sales_order_id' => $order->id]);
            DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['sales_order_item_id' => $orderId]);
            app(SalesInvoiceService::class)->onApproved($return->fresh());
            $returns[] = $return;
        }
        $rebill = $this->bookedSalesInvoice(1700, null, null);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $rebill->id)->update(['sales_order_item_id' => $orderId]);
        DB::table('sales_order_items')->where('id', $orderId)->update(['billed_quantity' => 0]);

        // 1700 ditagih ulang, retur 600 masih berlaku: sesudah retur 400 batal nilainya 1100 > 1000.
        $this->assertValueRefused(fn () => app(SalesInvoiceService::class)->cancel($returns[0]->fresh()));

        DB::table('sales_invoice_items')->where('sales_invoice_id', $rebill->id)->update(['price' => 1500]);
        app(SalesInvoiceService::class)->cancel($returns[0]->fresh());
        $this->assertContains(FormStatus::CANCELED, $returns[0]->fresh()->status);
    }

    public function test_a_second_cancel_of_a_return_with_a_record_changes_nothing(): void {
        [$return, $orderId] = $this->salesReturnWithRebilledValue(1000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 100]);
        $stale = $return->fresh();

        app(SalesInvoiceService::class)->cancel($return->fresh());
        $billed = $this->billedOf('sales_order_items', $orderId);
        app(SalesInvoiceService::class)->cancel($stale);

        $this->assertSame($billed, $this->billedOf('sales_order_items', $orderId));
    }

    public function test_the_value_check_uses_the_base_currency_when_the_order_currency_differs(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $original = $this->bookedPurchaseInvoice(1000, '15500', 'USD');
        $poItemId = $this->purchaseOrderItem($original, 1);
        DB::table('purchase_orders')->where('id', $this->purchaseOrder->id)->update(['currency_code' => 'EUR', 'exchange_rate' => 17000]);
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());
        $rebill = $this->bookedPurchaseInvoice(1200, '15500', 'USD');
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $rebill->id)->update(['purchase_order_item_id' => $poItemId]);
        DB::table('purchase_order_items')->where('id', $poItemId)->update(['billed_quantity' => 0]);

        // Nilai PO 1000 x 17000 = 17.000.000; tagihan ulang 1200 x 15500 = 18.600.000.
        $this->assertValueRefused(fn () => app(PurchaseInvoiceService::class)->cancel($return->fresh()));

        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $rebill->id)->update(['rate' => 1000]);
        app(PurchaseInvoiceService::class)->cancel($return->fresh());
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_a_value_refused_purchase_cancel_writes_nothing(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$return] = $this->purchaseReturnWithRebilledValue(1500);

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(update|insert|delete)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->assertValueRefused(fn () => app(PurchaseInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame([], $writes);
    }

    public function test_a_purchase_return_without_a_record_still_cancels_with_the_old_receipt_behavior(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 1);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('purchase_receipt_items', $receiptId));
        DB::table('return_billing_applications')->where('return_id', $return->id)->delete();

        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId));
    }
}
