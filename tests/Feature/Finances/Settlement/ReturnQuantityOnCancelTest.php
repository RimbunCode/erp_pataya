<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseSetting;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesSetting;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Pembatalan retur Sales/Purchase Invoice mengembalikan jumlah yang sudah diretur pada baris faktur asal
 * (`returned_quantity`), sehingga baris itu dapat diretur lagi; tanpa pembatalan ganda yang membuatnya negatif dan
 * tanpa menyentuh retur yang tidak pernah disetujui.
 */
class ReturnQuantityOnCancelTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    private function returnedOf(string $table, string $id): float {
        return (float) DB::table($table)->where('id', $id)->value('returned_quantity');
    }

    public function test_canceling_a_sales_return_gives_the_returned_quantity_back(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $return   = $this->bookedSalesReturn($original, 400);
        $this->assertSame(0.4, $this->returnedOf('sales_invoice_items', $itemId));

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(0.0, $this->returnedOf('sales_invoice_items', $itemId));
        $this->assertSame(1.0, (float) DB::table('sales_invoice_items')->where('id', $itemId)->value('unreturned_quantity'));
    }

    public function test_the_full_quantity_can_be_returned_again_after_the_return_is_canceled(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $return   = $this->bookedSalesReturn($original, 1000);
        $this->assertSame(1.0, $this->returnedOf('sales_invoice_items', $itemId));

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $again = $this->draftSalesReturn($original->fresh(), 1000);
        app(SalesInvoiceService::class)->onApproved($again);

        $this->assertSame(1.0, $this->returnedOf('sales_invoice_items', $itemId));
        $this->assertContains(FormStatus::RETURNED, $again->fresh()->status);
    }

    public function test_canceling_one_of_two_returns_keeps_the_other_returns_quantity(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $first    = $this->bookedSalesReturn($original, 300);
        $this->bookedSalesReturn($original->fresh(), 200);
        $this->assertSame(0.5, $this->returnedOf('sales_invoice_items', $itemId));

        app(SalesInvoiceService::class)->cancel($first->fresh());

        $this->assertSame(0.2, $this->returnedOf('sales_invoice_items', $itemId));
    }

    public function test_canceling_twice_never_makes_the_returned_quantity_negative(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $first    = $this->bookedSalesReturn($original, 300);
        $this->bookedSalesReturn($original->fresh(), 200);
        $stale = $first->fresh();

        app(SalesInvoiceService::class)->cancel($first->fresh());
        // Instans basi yang dibaca sebelum pembatalan pertama: status di basis data sudah `canceled`, jadi tidak boleh
        // mengurangi lagi.
        app(SalesInvoiceService::class)->cancel($stale);

        $this->assertSame(0.2, $this->returnedOf('sales_invoice_items', $itemId));
    }

    public function test_canceling_a_return_that_was_never_approved_leaves_the_returned_quantity(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $this->bookedSalesReturn($original, 300);
        $pending = $this->draftSalesReturn($original->fresh(), 200);

        app(SalesInvoiceService::class)->cancel($pending);

        $this->assertSame(0.3, $this->returnedOf('sales_invoice_items', $itemId));
    }

    public function test_a_rejected_sales_return_never_added_to_the_returned_quantity(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $pending  = $this->draftSalesReturn($original, 300);

        app(SalesInvoiceService::class)->onRejected($pending);
        app(SalesInvoiceService::class)->cancel($pending->fresh());

        $this->assertSame(0.0, $this->returnedOf('sales_invoice_items', $itemId));
    }

    public function test_canceling_a_full_return_puts_the_original_status_back(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->bookedSalesReturn($original, 1000);
        $this->assertContains(FormStatus::PAID, $original->fresh()->status);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $status = $original->fresh()->status;
        $this->assertContains(FormStatus::UNPAID, $status);
        $this->assertNotContains(FormStatus::PAID, $status);
    }

    public function test_canceling_one_of_two_returns_keeps_the_original_partially_returned_status(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $first    = $this->bookedSalesReturn($original, 600);
        $this->bookedSalesReturn($original->fresh(), 400);
        $this->assertContains(FormStatus::PAID, $original->fresh()->status);

        app(SalesInvoiceService::class)->cancel($first->fresh());

        $status = $original->fresh()->status;
        $this->assertContains(FormStatus::PARTIALLY_PAID, $status);
        $this->assertNotContains(FormStatus::PAID, $status);
    }

    public function test_canceling_a_purchase_return_gives_the_returned_quantity_back(): void {
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $first    = $this->bookedPurchaseReturn($original, 300);
        $this->bookedPurchaseReturn($original->fresh(), 200);
        $this->assertSame(0.5, $this->returnedOf('purchase_invoice_items', $itemId));
        $stale = $first->fresh();

        app(PurchaseInvoiceService::class)->cancel($first->fresh());
        app(PurchaseInvoiceService::class)->cancel($stale);

        $this->assertSame(0.2, $this->returnedOf('purchase_invoice_items', $itemId));
    }

    public function test_canceling_a_full_purchase_return_allows_returning_again_and_restores_the_status(): void {
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $return   = $this->bookedPurchaseReturn($original, 1000);
        $this->assertContains(FormStatus::PAID, $original->fresh()->status);

        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(0.0, $this->returnedOf('purchase_invoice_items', $itemId));
        $this->assertContains(FormStatus::UNPAID, $original->fresh()->status);
        $again = $this->draftPurchaseReturn($original->fresh(), 1000);
        app(PurchaseInvoiceService::class)->onApproved($again->fresh());
        $this->assertSame(1.0, $this->returnedOf('purchase_invoice_items', $itemId));
    }

    public function test_a_failing_cancel_leaves_the_returned_quantity_unchanged(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 800));
        $return = $this->bookedSalesReturn($original->fresh(), 500);
        $this->approve($this->receipt($return, 100, null, ['payment_type' => 'pay']));
        $itemId = $original->items()->sole()->id;

        try {
            app(SalesInvoiceService::class)->cancel($return->fresh());
            $this->fail('Retur yang sudah dikembalikan dananya tidak boleh dibatalkan.');
        } catch (ValidationException) {
        }

        $this->assertSame(0.5, $this->returnedOf('sales_invoice_items', $itemId));
    }

    // ------------------------------------------------------------------ tagihan SO/PO dan baris receipt

    private function billedOf(string $table, string $id): float {
        return (float) DB::table($table)->where('id', $id)->value('billed_quantity');
    }

    /** SO satu baris (qty 1) yang sudah tertagih penuh oleh faktur asal; status tagihan SO `billed`. */
    private function billedSalesOrderItem(): array {
        SalesOrder::initPermissions();
        $order = BaseModel::withoutEvents(fn () => SalesOrderFactory::new()->create(['status' => [FormStatus::TO_DELIVER, FormStatus::BILLED]]));
        $item  = (string) Str::ulid();
        DB::table('sales_order_items')->insert([
            'id'       => $item, 'sales_order_id' => $order->id, 'item_id' => ItemVariant::factory()->create()->id,
            'quantity' => 1, 'billed_quantity' => 1, 'price' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$order, $item];
    }

    private function linkSalesReturn(object $return, SalesOrder $order, string $orderItemId): void {
        DB::table('sales_invoices')->where('id', $return->id)->update(['sales_order_id' => $order->id]);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['sales_order_item_id' => $orderItemId]);
    }

    public function test_canceling_a_sales_return_gives_the_order_billing_back_and_repeated_cycles_do_not_drift(): void {
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $service           = app(SalesInvoiceService::class);

        foreach ([1, 2, 3] as $cycle) {
            $return = $this->draftSalesReturn($original->fresh(), 1000);
            $this->linkSalesReturn($return, $order, $orderId);
            $service->onApproved($return->fresh());

            $this->assertSame(0.0, $this->billedOf('sales_order_items', $orderId), "putaran {$cycle}: retur mengurangi tagihan");
            $this->assertContains(FormStatus::TO_BILL, $order->fresh()->status);

            $stale = $return->fresh();
            $service->cancel($return->fresh());
            $service->cancel($stale);

            $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId), "putaran {$cycle}: pembatalan mengembalikan tagihan");
            $this->assertSame(0.0, $this->returnedOf('sales_invoice_items', $original->items()->sole()->id));
            $this->assertContains(FormStatus::BILLED, $order->fresh()->status);
            $this->assertNotContains(FormStatus::TO_BILL, $order->fresh()->status);
        }
    }

    public function test_canceling_a_purchase_return_gives_the_po_billing_back_and_repeated_cycles_do_not_drift(): void {
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $poItemId = (string) Str::ulid();
        DB::table('purchase_order_items')->insert([
            'id'       => $poItemId, 'purchase_order_id' => $this->purchaseOrder->id, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => 1, 'billed_quantity' => 1, 'rate' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->purchaseOrder->update(['status' => [FormStatus::BILLED]]);
        $service = app(PurchaseInvoiceService::class);

        foreach ([1, 2] as $cycle) {
            $return = $this->draftPurchaseReturn($original->fresh(), 1000);
            DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
            $service->onApproved($return->fresh());

            $this->assertSame(0.0, $this->billedOf('purchase_order_items', $poItemId), "putaran {$cycle}");
            $this->assertContains(FormStatus::TO_BILL, $this->purchaseOrder->fresh()->status);

            $stale = $return->fresh();
            $service->cancel($return->fresh());
            $service->cancel($stale);

            $this->assertSame(1.0, $this->billedOf('purchase_order_items', $poItemId), "putaran {$cycle}");
            $this->assertSame(0.0, $this->returnedOf('purchase_invoice_items', $original->items()->sole()->id));
            $this->assertContains(FormStatus::BILLED, $this->purchaseOrder->fresh()->status);
        }
    }

    public function test_canceling_an_off_po_purchase_return_gives_the_receipt_row_billing_back(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = (string) Str::ulid();
        $headerId  = (string) Str::ulid();
        DB::table('purchase_receipts')->insert(['id' => $headerId, 'date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_receipt_items')->insert([
            'id'       => $receiptId, 'purchase_receipt_id' => $headerId, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => 1, 'billed_quantity' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $service = app(PurchaseInvoiceService::class);

        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        $service->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('purchase_receipt_items', $receiptId));

        $stale = $return->fresh();
        $service->cancel($return->fresh());
        $service->cancel($stale);

        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId));
    }

    // ------------------------------------------------------------------ status faktur asal, mode lain

    public function test_with_the_settlement_switch_on_canceling_one_of_two_returns_keeps_the_others_credit_and_status(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->makeSchedule($original, 1000);
        $first = $this->bookedSalesReturn($original->fresh(), 300);
        $this->bookedSalesReturn($original->fresh(), 200);
        $itemId = $original->items()->sole()->id;
        $this->assertSame(500.0, $original->fresh()->credited_amount);

        app(SalesInvoiceService::class)->cancel($first->fresh());

        $origin = $original->fresh();
        $this->assertSame([200.0, 800.0], [$origin->credited_amount, $origin->outstanding_amount]);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $origin->status);
        $this->assertNotContains(FormStatus::PAID, $origin->status);
        $this->assertSame(0.2, $this->returnedOf('sales_invoice_items', $itemId));
    }

    public function test_a_partially_paid_original_stays_partially_paid_after_its_return_is_canceled(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 300));
        $return = $this->bookedSalesReturn($original->fresh(), 400);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $origin = $original->fresh();
        $this->assertContains(FormStatus::PARTIALLY_PAID, $origin->status);
        $this->assertSame(300.0, $origin->paid_amount);
        $this->assertSame(0.0, $this->returnedOf('sales_invoice_items', $original->items()->sole()->id));
    }

    // ------------------------------------------------------------------ baris receipt: over-bill dan jalur soft-delete

    /** Baris receipt di luar PO yang ditunjuk baris faktur asal; `$billed` boleh melebihi `$quantity` (over-bill yang sah). */
    private function offPoReceiptRow(object $original, float $quantity, float $billed, bool $deleted = false): string {
        $receiptId = (string) Str::ulid();
        $headerId  = (string) Str::ulid();
        DB::table('purchase_receipts')->insert(['id' => $headerId, 'date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_receipt_items')->insert([
            'id'       => $receiptId, 'purchase_receipt_id' => $headerId, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => $quantity, 'billed_quantity' => $billed, 'deleted_at' => $deleted ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $receiptId;
    }

    public function test_canceling_an_off_po_return_restores_exactly_what_the_approval_took_including_over_bill(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 2);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $service = app(PurchaseInvoiceService::class);

        foreach ([1, 2] as $cycle) {
            $return = $this->draftPurchaseReturn($original->fresh(), 1000);
            $service->onApproved($return->fresh());
            $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId), "putaran {$cycle}: persetujuan");

            $service->cancel($return->fresh());
            $this->assertSame(2.0, $this->billedOf('purchase_receipt_items', $receiptId), "putaran {$cycle}: over-bill tidak boleh hilang");
        }
    }

    public function test_the_restorer_takes_the_receipt_path_when_the_po_item_is_soft_deleted_like_the_approval_does(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 1);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $poItemId = (string) Str::ulid();
        DB::table('purchase_order_items')->insert([
            'id'       => $poItemId, 'purchase_order_id' => $this->purchaseOrder->id, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => 1, 'billed_quantity' => 1, 'rate' => 1000, 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $service = app(PurchaseInvoiceService::class);

        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
        $service->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('purchase_receipt_items', $receiptId));
        $this->assertSame(1.0, $this->billedOf('purchase_order_items', $poItemId));

        $service->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId));
        $this->assertSame(1.0, $this->billedOf('purchase_order_items', $poItemId));
    }

    public function test_the_restorer_falls_back_to_the_return_rows_receipt_when_the_original_rows_receipt_is_soft_deleted(): void {
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $deletedId = $this->offPoReceiptRow($original, 1, 1, deleted: true);
        $ownId     = $this->offPoReceiptRow($original, 1, 1);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $deletedId]);
        $service = app(PurchaseInvoiceService::class);

        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_receipt_item_id' => $ownId]);
        $service->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('purchase_receipt_items', $ownId));

        $service->cancel($return->fresh());

        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $ownId));
        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $deletedId));
    }

    public function test_canceling_a_return_leaves_the_returned_quantity_of_a_soft_deleted_original_row_alone(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $itemId   = $original->items()->sole()->id;
        $this->bookedSalesReturn($original, 300);
        $pending = $this->draftSalesReturn($original->fresh(), 200);
        DB::table('sales_invoice_items')->where('id', $itemId)->update(['deleted_at' => now()]);
        $service = app(SalesInvoiceService::class);

        $service->onApproved($pending->fresh());
        $this->assertSame(0.3, $this->returnedOf('sales_invoice_items', $itemId), 'persetujuan tidak menambah baris asal yang terhapus');

        $service->cancel($pending->fresh());

        $this->assertSame(0.3, $this->returnedOf('sales_invoice_items', $itemId));
    }

    // ------------------------------------------------------------------ urutan kunci persetujuan dan pembatalan retur

    /**
     * Mencatat kunci baris (`FOR UPDATE`) dan penulisan baris dalam urutan terjadinya. SQLite tidak punya `FOR UPDATE`,
     * jadi tata bahasa kuerinya diganti sementara agar kunci tampil sebagai komentar yang dapat dibaca pendengar kueri.
     *
     * @return list<array{table: string, bindings: array<int, mixed>}>
     */
    private function recordRowLocks(callable $callback): array {
        $connection = DB::connection();
        $original   = $connection->getQueryGrammar();
        $grammar    = new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(QueryBuilder $query, $value) {
                return $value === true ? ' /* row-lock */' : '';
            }
        };
        $connection->setQueryGrammar($grammar);

        $log = [];
        DB::listen(function ($query) use (&$log): void {
            $isLock  = str_contains($query->sql, '/* row-lock */');
            $isWrite = preg_match('/^\s*(update|delete)\b/i', $query->sql) === 1;
            if (! $isLock && ! $isWrite) {
                return;
            }
            preg_match('/(?:from|update)\s+"([a-z_]+)"/i', $query->sql, $match);
            $log[] = ['table' => $match[1] ?? '', 'bindings' => $query->bindings];
        });

        try {
            $callback();
        } finally {
            $connection->setQueryGrammar($original);
        }

        return $log;
    }

    /** @param list<array{table: string, bindings: array<int, mixed>}> $log */
    private function firstTouch(array $log, string $table, string $id): int {
        return $this->findTouch($log, $table, $id) ?? $this->fail("Tidak ada kunci/penulisan pada {$table} untuk {$id}.");
    }

    /** @param list<array{table: string, bindings: array<int, mixed>}> $log */
    private function findTouch(array $log, string $table, string $id): ?int {
        foreach ($log as $index => $entry) {
            if ($entry['table'] === $table && \in_array($id, $entry['bindings'], true)) {
                return $index;
            }
        }

        return null;
    }

    /** @return array{0: SalesInvoice, 1: string, 2: string, 3: SalesOrder, 4: string} retur, id faktur asal, id baris asal, SO, id SO Item */
    private function salesReturnScenario(bool $switchOn): array {
        if ($switchOn) {
            $this->enableSettlement();
        }
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        if ($switchOn) {
            $this->makeSchedule($original, 1000);
        }
        $return = $this->draftSalesReturn($original->fresh(), 1000);
        $this->linkSalesReturn($return, $order, $orderId);

        return [$return, $original->id, $original->items()->sole()->id, $order, $orderId];
    }

    /** Urutan kunci global: header SO, faktur asal, item asal, lalu item SO. */
    private function assertSalesLockOrder(array $log, string $originId, string $originItemId, string $orderItemId, string $orderId): void {
        $invoice   = $this->firstTouch($log, 'sales_invoices', $originId);
        $item      = $this->firstTouch($log, 'sales_invoice_items', $originItemId);
        $orderItem = $this->firstTouch($log, 'sales_order_items', $orderItemId);
        $order     = $this->firstTouch($log, 'sales_orders', $orderId);

        $this->assertLessThan($invoice, $order, 'header SO dikunci sebelum faktur asal');
        $this->assertLessThan($item, $invoice, 'faktur asal dikunci sebelum item asal');
        $this->assertLessThan($orderItem, $item, 'item asal dikunci sebelum item SO');
    }

    public static function switchModes(): array {
        return ['sakelar mati' => [false], 'sakelar nyala' => [true]];
    }

    #[DataProvider('switchModes')]
    public function test_approving_a_sales_return_locks_documents_in_the_global_order(bool $switchOn): void {
        [$return, $originId, $originItemId, $order, $orderItemId] = $this->salesReturnScenario($switchOn);

        $log = $this->recordRowLocks(fn () => app(SalesInvoiceService::class)->onApproved($return->fresh()));

        $this->assertSalesLockOrder($log, $originId, $originItemId, $orderItemId, $order->id);
    }

    #[DataProvider('switchModes')]
    public function test_canceling_a_sales_return_locks_documents_in_the_global_order(bool $switchOn): void {
        [$return, $originId, $originItemId, $order, $orderItemId] = $this->salesReturnScenario($switchOn);
        app(SalesInvoiceService::class)->onApproved($return->fresh());

        $log = $this->recordRowLocks(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $this->assertSalesLockOrder($log, $originId, $originItemId, $orderItemId, $order->id);
    }

    #[DataProvider('switchModes')]
    public function test_approving_and_canceling_a_purchase_return_lock_documents_in_the_global_order(bool $switchOn): void {
        if ($switchOn) {
            $this->enableSettlement();
        }
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $poItemId = (string) Str::ulid();
        DB::table('purchase_order_items')->insert([
            'id'       => $poItemId, 'purchase_order_id' => $this->purchaseOrder->id, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => 1, 'billed_quantity' => 1, 'rate' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($switchOn) {
            $this->makeSchedule($original, 1000);
        }
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
        $originItemId = $original->items()->sole()->id;
        $service      = app(PurchaseInvoiceService::class);

        $approve = $this->recordRowLocks(fn () => $service->onApproved($return->fresh()));
        $cancel  = $this->recordRowLocks(fn () => $service->cancel($return->fresh()));

        foreach (['persetujuan' => $approve, 'pembatalan' => $cancel] as $name => $log) {
            $invoice   = $this->firstTouch($log, 'purchase_invoices', $original->id);
            $item      = $this->firstTouch($log, 'purchase_invoice_items', $originItemId);
            $orderItem = $this->firstTouch($log, 'purchase_order_items', $poItemId);
            $order     = $this->firstTouch($log, 'purchase_orders', $this->purchaseOrder->id);

            $this->assertLessThan($item, $invoice, "{$name}: faktur asal dikunci sebelum item asal");
            $this->assertLessThan($orderItem, $item, "{$name}: item asal dikunci sebelum item PO");
            $this->assertLessThan($invoice, $order, "{$name}: header PO dikunci sebelum faktur asal");
        }
    }

    public function test_approving_and_canceling_an_invoice_lock_the_order_header_first(): void {
        [$order, $orderItemId] = $this->billedSalesOrderItem();
        $invoice               = $this->makeSalesInvoice($this->receivable, $this->sales, [
            'customer_id' => $this->customerId, 'amount' => 1000, 'sales_order_id' => $order->id,
        ], ['quantity' => 1, 'price' => 1000, 'tax_rate' => 0, 'sales_order_item_id' => $orderItemId]);
        $sales = app(SalesInvoiceService::class);

        $approveSales = $this->recordRowLocks(fn () => $sales->onApproved($invoice));
        $cancelSales  = $this->recordRowLocks(fn () => $sales->cancel($invoice->fresh()));

        foreach ([$approveSales, $cancelSales] as $log) {
            $header = $this->firstTouch($log, 'sales_orders', $order->id);
            foreach ([['sales_invoices', $invoice->id], ['sales_order_items', $orderItemId]] as [$table, $id]) {
                $this->assertLessThan($this->findTouch($log, $table, $id) ?? PHP_INT_MAX, $header, "header SO sebelum {$table}");
            }
        }

        $purchase        = null;
        $approvePurchase = $this->recordRowLocks(function () use (&$purchase): void {
            $purchase = $this->bookedPurchaseInvoice(1000, null, null);
        });
        $cancelPurchase = $this->recordRowLocks(fn () => app(PurchaseInvoiceService::class)->cancel($purchase->fresh()));

        foreach ([$approvePurchase, $cancelPurchase] as $log) {
            $header = $this->firstTouch($log, 'purchase_orders', $this->purchaseOrder->id);
            $this->assertLessThan($this->findTouch($log, 'purchase_invoices', $purchase->id) ?? PHP_INT_MAX, $header, 'header PO sebelum faktur');
        }
    }

    public function test_canceling_a_return_locks_the_original_and_every_credit_target_invoice_in_one_ordered_batch(): void {
        $this->enableSettlement();
        $other    = $this->bookedSalesInvoice(250, null, null);
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->assertLessThan($original->id, $other->id, 'faktur target kredit dibuat lebih dulu, id-nya lebih kecil');
        $this->approve($this->receipt($original, 1000));
        $return = $this->bookedSalesReturn($original->fresh(), 300);
        app(PaymentAllocationService::class)->allocateCredit($return->fresh(), [AllocationInput::for($other, 250)]);
        $this->assertSame(250.0, $other->fresh()->credited_amount);
        $itemId = $original->items()->sole()->id;

        $log = $this->recordRowLocks(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $otherLock    = $this->firstTouch($log, 'sales_invoices', $other->id);
        $originalLock = $this->firstTouch($log, 'sales_invoices', $original->id);
        $item         = $this->firstTouch($log, 'sales_invoice_items', $itemId);
        $this->assertLessThan($originalLock, $otherLock, 'faktur diurut menurut id');
        $this->assertLessThan($item, $originalLock, 'semua faktur dikunci sebelum item asal');
        $this->assertSame(0.0, $other->fresh()->credited_amount);
    }

    /**
     * Retur dua baris yang urutan barisnya terbalik terhadap urutan id: baris pertama menunjuk item asal B dan item SO D
     * (id lebih besar), baris kedua item asal A dan item SO C. Persetujuan dan pembatalan sama-sama mengunci semua item
     * asal (urut id) sebelum semua item SO (urut id).
     *
     * @return array{0: SalesInvoice, 1: string, 2: string, 3: string, 4: string} retur, id item asal A dan B, id item SO C dan D
     */
    private function twoLineSalesReturnScenario(): array {
        $original         = $this->bookedSalesInvoice(1000, null, null);
        $itemA            = $original->items()->sole();
        $itemB            = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $original->id, 'quantity' => 1, 'price' => 500, 'tax_rate' => 0]);
        [$order, $orderC] = $this->billedSalesOrderItem();
        $orderD           = (string) Str::ulid();
        DB::table('sales_order_items')->insert([
            'id'       => $orderD, 'sales_order_id' => $order->id, 'item_id' => ItemVariant::factory()->create()->id,
            'quantity' => 1, 'billed_quantity' => 1, 'price' => 500, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertLessThan($itemB->id, $itemA->id);
        $this->assertLessThan($orderD, $orderC);

        $return = $this->draftSalesReturn($original->fresh(), 1000);
        $this->linkSalesReturn($return, $order, $orderC);
        // Baris pertama retur (draftSalesReturn menunjuk item A): arahkan ke B dan D; baris kedua ke A dan C.
        DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['return_against_item_id' => $itemB->id, 'sales_order_item_id' => $orderD, 'quantity' => 1, 'price' => 500]);
        SalesInvoiceItem::factory()->create([
            'sales_invoice_id'       => $return->id, 'quantity' => 1, 'price' => 1000, 'tax_rate' => 0,
            'return_against_item_id' => $itemA->id, 'sales_order_item_id' => $orderC,
        ]);

        return [$return, $itemA->id, $itemB->id, $orderC, $orderD];
    }

    private function assertTwoLineLockOrder(array $log, string $a, string $b, string $c, string $d): void {
        $itemA  = $this->firstTouch($log, 'sales_invoice_items', $a);
        $itemB  = $this->firstTouch($log, 'sales_invoice_items', $b);
        $orderC = $this->firstTouch($log, 'sales_order_items', $c);
        $orderD = $this->firstTouch($log, 'sales_order_items', $d);

        $this->assertLessThanOrEqual($itemB, $itemA, 'item asal urut id');
        $this->assertLessThanOrEqual($orderD, $orderC, 'item SO urut id');
        $this->assertLessThan($orderC, max($itemA, $itemB), 'semua item asal dikunci sebelum item SO');
    }

    public function test_approving_a_multi_line_return_locks_origin_items_then_order_items_in_id_order(): void {
        [$return, $a, $b, $c, $d] = $this->twoLineSalesReturnScenario();

        $log = $this->recordRowLocks(fn () => app(SalesInvoiceService::class)->onApproved($return->fresh()));

        $this->assertTwoLineLockOrder($log, $a, $b, $c, $d);
    }

    public function test_canceling_a_multi_line_return_locks_origin_items_then_order_items_in_id_order(): void {
        [$return, $a, $b, $c, $d] = $this->twoLineSalesReturnScenario();
        app(SalesInvoiceService::class)->onApproved($return->fresh());

        $log = $this->recordRowLocks(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $this->assertTwoLineLockOrder($log, $a, $b, $c, $d);
    }
    // ------------------------------------------------------------------ batas toleransi kelebihan tagih saat pembatalan

    /**
     * Retur disetujui lalu faktur lain menagih ulang baris SO yang sama: `billed_quantity` dinaikkan langsung ke `$rebilled`,
     * seolah faktur baru sudah disetujui. Mengembalikan retur dan id baris SO.
     *
     * @return array{0: SalesInvoice, 1: SalesInvoice, 2: string, 3: SalesOrder}
     */
    private function approvedSalesReturnRebilled(float $rebilled): array {
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $return            = $this->draftSalesReturn($original->fresh(), 1000);
        $this->linkSalesReturn($return, $order, $orderId);
        app(SalesInvoiceService::class)->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('sales_order_items', $orderId));
        DB::table('sales_order_items')->where('id', $orderId)->update(['billed_quantity' => $rebilled]);

        return [$original, $return, $orderId, $order];
    }

    private function assertCancelRefused(callable $cancel): void {
        try {
            $cancel();
            $this->fail('Pembatalan yang melewati toleransi kelebihan tagih harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
            $this->assertSame(__('finances/returnAgainst.cancel_exceeds_billing_tolerance', ['tolerance' => 0]), $e->errors()['status'][0]);
        }
    }

    public function test_canceling_a_sales_return_is_refused_when_the_order_would_exceed_the_billing_tolerance(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [$original, $return, $orderId, $order] = $this->approvedSalesReturnRebilled(1.0);

        $this->assertCancelRefused(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId));
        $this->assertSame(1.0, $this->returnedOf('sales_invoice_items', $original->items()->sole()->id));
        $status = $return->fresh()->status;
        $this->assertContains(FormStatus::RETURNED, $status);
        $this->assertNotContains(FormStatus::CANCELED, $status);
        $this->assertContains(FormStatus::PAID, $original->fresh()->status);
    }

    public function test_a_refused_cancel_with_a_credit_allocated_changes_nothing(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $this->enableSettlement();
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $this->makeSchedule($original, 1000);
        $return = $this->draftSalesReturn($original->fresh(), 1000);
        $this->linkSalesReturn($return, $order, $orderId);
        app(SalesInvoiceService::class)->onApproved($return->fresh());
        DB::table('sales_order_items')->where('id', $orderId)->update(['billed_quantity' => 1]);
        $creditedBefore = $original->fresh()->credited_amount;
        $this->assertSame(1000.0, $creditedBefore);

        $this->assertCancelRefused(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $origin = $original->fresh();
        $this->assertSame($creditedBefore, $origin->credited_amount);
        $this->assertSame(1.0, $this->returnedOf('sales_invoice_items', $original->items()->sole()->id));
        $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId));
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
        $this->assertSame(1, DB::table('payment_allocations')->where('source_id', $return->id)->where('status', 'active')->count());
    }

    public function test_canceling_a_sales_return_up_to_the_tolerance_limit_still_passes(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 10]);
        [, $return, $orderId] = $this->approvedSalesReturnRebilled(0.1);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(1.1, $this->billedOf('sales_order_items', $orderId));
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_without_a_tolerance_canceling_a_rebilled_sales_return_is_never_refused(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => null]);
        [, $return, $orderId] = $this->approvedSalesReturnRebilled(1.0);

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(2.0, $this->billedOf('sales_order_items', $orderId));
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_a_zero_tolerance_still_allows_the_normal_return_cancel_return_cycle(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $original          = $this->bookedSalesInvoice(1000, null, null);
        [$order, $orderId] = $this->billedSalesOrderItem();
        $service           = app(SalesInvoiceService::class);

        foreach ([1, 2, 3] as $cycle) {
            $return = $this->draftSalesReturn($original->fresh(), 1000);
            $this->linkSalesReturn($return, $order, $orderId);
            $service->onApproved($return->fresh());
            $stale = $return->fresh();
            $service->cancel($return->fresh());
            $service->cancel($stale);

            $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId), "putaran {$cycle}");
        }
    }

    public function test_a_stale_second_cancel_is_not_judged_against_the_tolerance(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [, $return, $orderId] = $this->approvedSalesReturnRebilled(0.0);
        $stale                = $return->fresh();
        app(SalesInvoiceService::class)->cancel($return->fresh());
        DB::table('sales_order_items')->where('id', $orderId)->update(['billed_quantity' => 1]);

        app(SalesInvoiceService::class)->cancel($stale);

        $this->assertSame(1.0, $this->billedOf('sales_order_items', $orderId));
    }

    private function purchaseReturnAgainstPoItem(object $original, float $rebilled): array {
        $poItemId = (string) Str::ulid();
        DB::table('purchase_order_items')->insert([
            'id'       => $poItemId, 'purchase_order_id' => $this->purchaseOrder->id, 'item_id' => $original->items()->sole()->item_id,
            'quantity' => 1, 'billed_quantity' => 1, 'rate' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->purchaseOrder->update(['status' => [FormStatus::BILLED]]);
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $return->id)->update(['purchase_order_item_id' => $poItemId]);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());
        DB::table('purchase_order_items')->where('id', $poItemId)->update(['billed_quantity' => $rebilled]);

        return [$return, $poItemId];
    }

    public function test_canceling_a_purchase_return_is_refused_when_the_po_item_would_exceed_the_billing_tolerance(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $original        = $this->bookedPurchaseInvoice(1000, null, null);
        [$return, $poId] = $this->purchaseReturnAgainstPoItem($original, 1.0);

        $this->assertCancelRefused(fn () => app(PurchaseInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame(1.0, $this->billedOf('purchase_order_items', $poId));
        $this->assertSame(1.0, $this->returnedOf('purchase_invoice_items', $original->items()->sole()->id));
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_canceling_a_purchase_return_up_to_the_tolerance_limit_still_passes(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 100]);
        $original        = $this->bookedPurchaseInvoice(1000, null, null);
        [$return, $poId] = $this->purchaseReturnAgainstPoItem($original, 1.0);

        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(2.0, $this->billedOf('purchase_order_items', $poId));
        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_canceling_an_off_po_purchase_return_is_refused_when_the_receipt_row_would_exceed_the_tolerance(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 1);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());
        $this->assertSame(0.0, $this->billedOf('purchase_receipt_items', $receiptId));
        DB::table('purchase_receipt_items')->where('id', $receiptId)->update(['billed_quantity' => 1]);

        $this->assertCancelRefused(fn () => app(PurchaseInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame(1.0, $this->billedOf('purchase_receipt_items', $receiptId));
        $this->assertSame(1.0, $this->returnedOf('purchase_invoice_items', $original->items()->sole()->id));
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    public function test_an_off_po_return_cancel_within_the_tolerance_keeps_a_legitimate_over_bill(): void {
        PurchaseSetting::current()->update(['over_billing_tolerance_percent' => 100]);
        $original  = $this->bookedPurchaseInvoice(1000, null, null);
        $receiptId = $this->offPoReceiptRow($original, 1, 2);
        DB::table('purchase_invoice_items')->where('purchase_invoice_id', $original->id)->update(['purchase_receipt_item_id' => $receiptId]);
        $return = $this->draftPurchaseReturn($original->fresh(), 1000);
        app(PurchaseInvoiceService::class)->onApproved($return->fresh());

        app(PurchaseInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(2.0, $this->billedOf('purchase_receipt_items', $receiptId));
    }

    public function test_a_refused_cancel_takes_no_row_lock_write_before_the_check(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        [, $return, $orderId] = $this->approvedSalesReturnRebilled(1.0);

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(update|insert|delete)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->assertCancelRefused(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()));

        $this->assertSame([], $writes, 'penolakan terjadi sebelum penulisan apa pun');
    }
}
