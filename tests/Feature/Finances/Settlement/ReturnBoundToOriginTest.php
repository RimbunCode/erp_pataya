<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/** Temuan QA W5B-11, SAL-3, PUR-11, dan M: retur terikat faktur asal dan submit tidak tersimpan sebagian. */
class ReturnBoundToOriginTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_the_original_cannot_be_canceled_while_its_return_waits_for_approval(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->draftSalesReturn($original, 300);
        DB::table('sales_invoices')->where('id', $return->id)->update(['status' => json_encode(['need_approval'])]);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->cancel($original->fresh()), 'status');
    }

    public function test_a_return_of_a_canceled_original_cannot_be_approved(): void {
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $return   = $this->draftPurchaseReturn($original, 300);
        DB::table('purchase_invoices')->where('id', $original->id)->update(['status' => json_encode(['canceled']), 'canceled_at' => now()]);

        $this->assertRejected(fn () => app(PurchaseInvoiceService::class)->onApproved($return->fresh()), 'status');
    }

    public function test_a_return_priced_above_the_original_is_rejected(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->draftSalesReturn($original, 300);
        DB::table('sales_invoice_items')->where('sales_invoice_id', $return->id)->update(['price' => 5000]);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($return->fresh()), 'items');
    }

    public function test_a_return_for_another_customer_is_rejected(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->draftSalesReturn($original, 300);
        DB::table('sales_invoices')->where('id', $return->id)->update(['customer_id' => null]);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($return->fresh()), 'status');
    }

    public function test_a_failed_auto_approval_leaves_the_invoice_an_unnumbered_draft(): void {
        $invoice = $this->makeSalesInvoice($this->receivable, $this->sales, [
            'customer_id' => $this->customerId,
            'code'        => 'DRAFT-1',
            'status'      => [FormStatus::DRAFT],
        ], ['quantity' => 1, 'price' => 100, 'tax_rate' => 0]);
        Event::listen(SalesInvoiceGeneralLedgerPostingRequested::class, static fn () => throw new \RuntimeException('posting gagal'));

        try {
            app(SalesInvoiceService::class)->submit($invoice);
            $this->fail('Seharusnya gagal.');
        } catch (\RuntimeException) {
        }

        $row = DB::table('sales_invoices')->where('id', $invoice->id)->first(['code', 'status']);
        $this->assertSame('DRAFT-1', $row->code);
        $this->assertSame(['draft'], json_decode($row->status, true));
    }

    private function assertRejected(Closure $action, string $field): void {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());

            return;
        }

        $this->fail('Seharusnya ditolak.');
    }
}
