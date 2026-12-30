<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Amend faktur tidak boleh membawa pembayaran, kredit retur, atau alokasi dokumen asal (temuan QA akar A).
 */
class InvoiceAmendSettlementTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
    }

    /** @return array<string, array{0: class-string, 1: class-string, 2: string, 3: array<string, float>}> */
    public static function invoices(): array {
        return [
            'sales invoice'    => [SalesInvoice::class, SalesInvoiceItem::class, 'sales_invoice_id', ['returned_quantity' => 1.0, 'processed_at' => '2026-12-01 00:00:00']],
            'purchase invoice' => [PurchaseInvoice::class, PurchaseInvoiceItem::class, 'purchase_invoice_id', ['returned_quantity' => 1.0, 'allocated_qty' => 2.0]],
        ];
    }

    /**
     * @param  class-string  $invoiceClass
     * @param  class-string  $itemClass
     * @param  array<string, float|string>  $derived
     */
    #[DataProvider('invoices')]
    public function test_amend_starts_without_payments(string $invoiceClass, string $itemClass, string $foreignKey, array $derived): void {
        $invoice = $invoiceClass::create(['code' => 'INV-AMEND', 'date' => now(), 'amount' => 200, 'branch_id' => $this->branch->id]);
        $item    = $itemClass::create([$foreignKey => $invoice->id, 'item_id' => $this->makeInventoryFixture()['variant']->id, 'quantity' => 2]);
        $invoice->paymentSchedules()->create(['payment_amount' => 200, 'invoice_portion' => 100, 'due_date' => now(), 'for_internal' => false]);

        // Ditulis langsung: keadaan sesudah dibayar, diretur, dan dialokasikan.
        DB::table($invoice->getTable())->where('id', $invoice->id)->update(['paid_amount' => 150, 'credited_amount' => 50, 'status' => json_encode([FormStatus::CANCELED->value])]);
        DB::table($item->getTable())->where('id', $item->id)->update($derived);
        DB::table('payment_schedules')->where('payment_scheduleable_id', $invoice->id)->update(['paid_amount' => 150, 'credited_amount' => 50, 'logs' => json_encode([['paid' => 150]])]);

        $revision = $invoiceClass::findOrFail($invoice->id)->amend();

        $header = DB::table($invoice->getTable())->where('id', $revision->id)->first();
        $this->assertEqualsWithDelta(0.0, (float) $header->paid_amount, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $header->credited_amount, 0.0001);
        $this->assertEqualsWithDelta(200.0, (float) $header->outstanding_amount, 0.0001);

        $line = DB::table($item->getTable())->where($foreignKey, $revision->id)->first();
        $this->assertEqualsWithDelta(2.0, (float) $line->quantity, 0.0001);
        foreach (array_keys($derived) as $column) {
            // Nol untuk kolom jumlah, null untuk penanda waktu.
            $this->assertEmpty($line->{$column}, $column);
        }

        $schedule = DB::table('payment_schedules')->where('payment_scheduleable_id', $revision->id)->first();
        $this->assertEqualsWithDelta(0.0, (float) $schedule->paid_amount, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $schedule->credited_amount, 0.0001);
        $this->assertEqualsWithDelta(200.0, (float) $schedule->outstanding_amount, 0.0001);
        $this->assertNull($schedule->logs);
    }
}
