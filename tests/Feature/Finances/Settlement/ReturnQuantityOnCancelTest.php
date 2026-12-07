<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
}
