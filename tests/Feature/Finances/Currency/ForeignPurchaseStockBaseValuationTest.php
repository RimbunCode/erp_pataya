<?php

namespace Tests\Feature\Finances\Currency;

use App\Enums\FormStatus;
use App\Http\Controllers\Core\GlPostingStatusController;
use App\Models\Core\CoreSetting;
use App\Models\Core\ModelConnection;
use App\Models\Finances\Account;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseSetting;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Purchase\PurchaseReceiptService;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssertsPostingParity;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 4 (keputusan pemilik produk 13 Desember 2026): nilai persediaan dari Purchase Invoice valas
 * dikonversi ke mata uang DASAR pada kurs faktur. SLE, `stock_queue`, jurnal `stock`, dan SRNB berada dalam nilai dasar
 * sehingga cocok dengan jurnal faktur (yang sudah nilai dasar). Fixture: 2 unit @ USD 100, kurs 15.000 (IDR) -> nilai
 * persediaan 3.000.000 (rate 1.500.000 per unit), jumlah asing USD 200.
 */
class ForeignPurchaseStockBaseValuationTest extends TestCase {
    use AssertsPostingParity, BuildsFinanceFixtures, CreatesExchangeRates, RefreshDatabase;

    private Account $payable;
    private Account $srnb;
    private Account $stockAccount;
    private Warehouse $warehouse;
    private ItemVariant $variant;
    private ItemUnit $itemUnit;
    private PurchaseOrder $po;
    private PurchaseOrderItem $poItem;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, PurchaseInvoice::class, PurchaseOrder::class, PurchaseReceipt::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();

        $this->payable      = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->srnb         = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->stockAccount = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');

        $profiles = app(PostingProfileService::class);
        $profiles->activate($profiles->createDraft('Profil stok valas', '2020-01-01', null, [
            'payable'                       => $this->payable->id,
            'expense'                       => $this->srnb->id,
            'stock'                         => $this->stockAccount->id,
            'stock_received_but_not_billed' => $this->srnb->id,
        ], [['role' => 'expense', 'account_id' => $this->makeAccount('1110', 'Aset Tetap', 'asset')->id, 'is_stock_item' => false]]));

        $this->warehouse                  = WarehouseFactory::new()->create();
        [$this->variant, $this->itemUnit] = $this->makeVariant();

        $this->po = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'               => 'PO-FXV-1',
            'date'               => now(),
            'status'             => [FormStatus::SUBMITTED],
            'created_by_id'      => $this->user->id,
            'currency_code'      => 'USD',
            'base_currency_code' => 'IDR',
            'exchange_rate'      => 15000,
        ]));
        $this->poItem = PurchaseOrderItem::create([
            'purchase_order_id'   => $this->po->id,
            'item_id'             => $this->variant->id,
            'quantity'            => 2,
            'rate'                => 100,
            'target_warehouse_id' => $this->warehouse->id,
            'item_unit_id'        => $this->itemUnit->id,
        ]);

        $stock = Stock::create([
            'item_variant_id'   => $this->variant->id,
            'warehouse_id'      => $this->warehouse->id,
            'conversion_factor' => 1,
            'item_unit_id'      => $this->itemUnit->id,
            'stock_queue'       => [],
        ]);
        $stock->updateDetails('increment', 'incomings', $this->po->code, 2);

        // Skenario di berkas ini menerima lebih dari pesanan; toleransi kosong berarti 0.
        PurchaseSetting::current()->update(['over_receipt_tolerance_percent' => 999]);
    }

    /**
     * @return array{0: ItemVariant, 1: ItemUnit}
     */
    private function makeVariant(): array {
        $item     = ItemFactory::new()->create(['is_fixed_asset' => false]);
        $variant  = ItemVariantFactory::new()->create(['item_id' => $item->id, 'is_stock_item' => true]);
        $unit     = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $variant->update(['default_unit_id' => $unit->id]);

        return [$variant, $itemUnit];
    }

    /**
     * @param  array<string, mixed>  $rowAttributes
     */
    private function approveReceipt(int|float $quantity = 2, array $rowAttributes = [], ?PurchaseReceipt $returnAgainst = null): PurchaseReceipt {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'              => 'PR-' . fake()->unique()->randomNumber(8),
            'date'              => now(),
            'purchase_order_id' => $this->po->id,
            'created_by_id'     => $this->user->id,
            'return_against_id' => $returnAgainst?->id,
        ]));
        ModelConnection::create([
            'model_type'     => PurchaseOrder::class,
            'model_id'       => $this->po->id,
            'reference_type' => PurchaseReceipt::class,
            'reference_id'   => $receipt->id,
        ]);
        PurchaseReceiptItem::create([
            'purchase_receipt_id'    => $receipt->id,
            'purchase_order_item_id' => $this->poItem->id,
            'item_id'                => $this->variant->id,
            'item_unit_id'           => $this->itemUnit->id,
            'quantity'               => $quantity,
            'target_warehouse_id'    => $this->warehouse->id,
            ...$rowAttributes,
        ]);

        app(PurchaseReceiptService::class)->onApproved($receipt);

        return $receipt->fresh();
    }

    /**
     * @param  array<string, mixed>  $itemAttributes
     * @param  array<string, mixed>  $invoiceAttributes
     */
    private function approveInvoice(array $itemAttributes = [], array $invoiceAttributes = []): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now(),
            'expanse_head_account_id' => $this->srnb->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->po->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
            'currency_code'           => 'USD',
            'base_currency_code'      => 'IDR',
            'exchange_rate'           => 15000,
            ...$invoiceAttributes,
        ]);
        $invoice->forceFill(['submitted_at' => now()])->save();
        ModelConnection::create([
            'model_type'     => PurchaseOrder::class,
            'model_id'       => $this->po->id,
            'reference_type' => PurchaseInvoice::class,
            'reference_id'   => $invoice->id,
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id'    => $invoice->id,
            'purchase_order_item_id' => $this->poItem->id,
            'item_id'                => $this->variant->id,
            'quantity'               => 2,
            'rate'                   => 100,
            'tax_rate'               => 0,
            ...$itemAttributes,
        ]);
        app(PurchaseInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, array{date: string, lines: list<array{0: string, 1: float, 2: float}>}>  $signature
     * @return array<string, array{0: float, 1: float}>
     */
    private function linesOf(array $signature, string $purpose): array {
        $result = [];
        foreach ($signature[$purpose]['lines'] ?? [] as [$account, $debit, $credit]) {
            $result[$account] = [$debit, $credit];
        }
        ksort($result);

        return $result;
    }

    /**
     * @param  list<Model>  $documents
     */
    private function srnbCreditBalance(array $documents): float {
        $balance = 0.0;
        foreach ($documents as $document) {
            foreach ($this->journalSignature($document) as $journal) {
                foreach ($journal['lines'] as [$account, $debit, $credit]) {
                    if ($account === '2100') {
                        $balance += $credit - $debit;
                    }
                }
            }
        }

        return round($balance, 2);
    }

    private function valuedEntry(): StockLedgerEntry {
        return StockLedgerEntry::query()
            ->where('referenceable_type', PurchaseReceipt::class)
            ->where('quantity_change', '>', 0)
            ->firstOrFail();
    }

    private function stock(): Stock {
        return Stock::query()->where('item_variant_id', $this->variant->id)->where('warehouse_id', $this->warehouse->id)->firstOrFail();
    }

    public function test_alur1_receipt_first_values_stock_in_base_currency_and_matches_the_invoice_journal(): void {
        $receipt = $this->approveReceipt();
        $invoice = $this->approveInvoice();

        $entry = $this->valuedEntry();
        $this->assertTrue((bool) $entry->is_valuated);
        $this->assertEqualsWithDelta(1500000.0, (float) $entry->valuation_rate, 1e-4, 'USD 100 x kurs 15.000 per unit');
        $this->assertEqualsWithDelta(3000000.0, (float) $entry->change_in_stock_value, 1e-4);

        $queue = $this->stock()->stock_queue;
        $this->assertCount(1, $queue);
        $this->assertEqualsWithDelta(1500000.0, (float) $queue[0]['rate'], 1e-4);
        $this->assertTrue($queue[0]['is_valuated']);

        $signature = $this->journalSignature($invoice);
        $this->assertSame(['1300' => [3000000.0, 0.0], '2100' => [0.0, 3000000.0]], $this->linesOf($signature, 'stock'), 'persediaan dalam nilai dasar');
        $this->assertSame(['2000' => [0.0, 3000000.0], '2100' => [3000000.0, 0.0]], $this->linesOf($signature, 'expense'));
        $this->assertEqualsWithDelta(0.0, $this->srnbCreditBalance([$invoice, $receipt]), 0.01, 'SRNB nol: nilai stok cocok dengan nilai faktur');

        $payable = $this->ledgerOf($invoice)->firstWhere('account_id', $this->payable->id);
        $this->assertSame('USD', $payable->foreign_currency_code);
        $this->assertEqualsWithDelta(200.0, (float) $payable->foreign_credit, 1e-4);
    }

    public function test_alur2_invoice_first_values_stock_in_base_currency_on_the_receipt(): void {
        $invoice = $this->approveInvoice();
        $this->assertSame([], $this->linesOf($this->journalSignature($invoice), 'stock'), 'belum ada receipt: tidak ada jurnal stock di faktur');

        $receipt = $this->approveReceipt();

        $entry = $this->valuedEntry();
        $this->assertEqualsWithDelta(1500000.0, (float) $entry->valuation_rate, 1e-4);
        $this->assertEqualsWithDelta(3000000.0, (float) $entry->change_in_stock_value, 1e-4);
        $this->assertEqualsWithDelta(1500000.0, (float) $this->stock()->stock_queue[0]['rate'], 1e-4);

        $this->assertSame(['1300' => [3000000.0, 0.0], '2100' => [0.0, 3000000.0]], $this->linesOf($this->journalSignature($receipt), 'default'));
        $this->assertEqualsWithDelta(0.0, $this->srnbCreditBalance([$invoice, $receipt]), 0.01);
    }

    public function test_pending_layer_before_billing_is_estimated_in_base_currency_from_the_po(): void {
        $receipt = $this->approveReceipt();

        $queue = $this->stock()->stock_queue;
        $this->assertFalse($queue[0]['is_valuated']);
        $this->assertEqualsWithDelta(1500000.0, (float) $queue[0]['rate'], 1e-4, 'taksiran PO valas dikonversi dengan kurs PO');

        $original = $receipt->items()->firstOrFail();
        $return   = $this->approveReceipt(1, ['return_against_item_id' => $original->id], $receipt);

        $this->assertSame([], $this->journalSignature($return), 'penerimaan belum ditagih tidak berjurnal, jadi returnya juga tidak');
    }

    public function test_receipt_return_after_foreign_billing_credits_stock_at_the_base_rate(): void {
        $original = $this->approveReceipt();
        $this->approveInvoice();

        $return = $this->approveReceipt(1, ['return_against_item_id' => $original->items()->firstOrFail()->id], $original);

        $queue = $this->stock()->stock_queue;
        $this->assertEqualsWithDelta(1.0, (float) $queue[0]['quantity'], 1e-9);
        $this->assertEqualsWithDelta(1500000.0, (float) $queue[0]['rate'], 1e-4);
        $this->assertSame(['1300' => [0.0, 1500000.0], '2100' => [1500000.0, 0.0]], $this->linesOf($this->journalSignature($return), 'default'));
    }

    public function test_foreign_purchase_return_invoice_does_not_touch_valuation_and_posts_no_stock_journal(): void {
        $this->approveReceipt();
        $original = $this->approveInvoice();
        $before   = $this->stock()->stock_queue;

        $return = $this->approveInvoice(['quantity' => 1, 'return_against_item_id' => $original->items()->firstOrFail()->id], ['return_against_id' => $original->id]);

        $this->assertSame($before, $this->stock()->stock_queue);
        $signature = $this->journalSignature($return);
        $this->assertSame([], $this->linesOf($signature, 'stock'));
        $this->assertSame(['2000' => [1500000.0, 0.0], '2100' => [0.0, 1500000.0]], $this->linesOf($signature, 'expense'));
    }

    public function test_retry_total_of_a_foreign_invoice_stock_journal_is_in_base_currency(): void {
        $this->approveReceipt();
        $invoice = $this->approveInvoice();

        $controller = (new \ReflectionClass(GlPostingStatusController::class))->newInstanceWithoutConstructor();
        $method     = new \ReflectionMethod($controller, 'recalcPurchaseInvoiceStockGL');

        $this->assertEqualsWithDelta(3000000.0, (float) $method->invoke($controller, $invoice->load('items')), 1e-4);
    }

    public function test_a_non_divisible_foreign_rate_keeps_stock_and_invoice_journals_within_rounding(): void {
        $this->poItem->update(['quantity' => 3, 'rate' => 10.55]);
        $this->stock()->updateDetails('increment', 'incomings', $this->po->code, 1);
        $receipt = $this->approveReceipt(3);
        $invoice = $this->approveInvoice(['quantity' => 3, 'rate' => 10.55], ['exchange_rate' => 15123.45]);

        // 3 x 10,55 x 15.123,45 (nilai dasar faktur dibulatkan ke minor unit dasar).
        $expected = 3 * 10.55 * 15123.45;
        $this->assertEqualsWithDelta($expected / 3, (float) $this->valuedEntry()->valuation_rate, 1e-4);

        $signature = $this->journalSignature($invoice);
        foreach (['stock', 'expense'] as $purpose) {
            $lines = $this->linesOf($signature, $purpose);
            $this->assertNotSame([], $lines, "jurnal {$purpose} harus ada");
            $this->assertEqualsWithDelta(array_sum(array_column($lines, 0)), array_sum(array_column($lines, 1)), 0.005, "jurnal {$purpose} seimbang");
        }
        $this->assertEqualsWithDelta($expected, $this->linesOf($signature, 'stock')['1300'][0], 0.01);
        $this->assertEqualsWithDelta(0.0, $this->srnbCreditBalance([$invoice, $receipt]), 0.02, 'residu SRNB hanya selisih pembulatan');
    }

    public function test_a_base_currency_invoice_keeps_the_document_rate_as_the_valuation_rate(): void {
        $po = BaseModel::withoutEvents(fn () => PurchaseOrder::create(['code' => 'PO-IDR-1', 'date' => now(), 'status' => [FormStatus::SUBMITTED], 'created_by_id' => $this->user->id]));
        $this->poItem->update(['purchase_order_id' => $po->id, 'rate' => 1000]);
        $this->po = $po;
        $this->stock()->updateDetails('increment', 'incomings', $po->code, 2);

        $this->approveReceipt();
        $invoice = $this->approveInvoice(['rate' => 1000], ['currency_code' => 'IDR', 'exchange_rate' => 1]);

        $this->assertEqualsWithDelta(1000.0, (float) $this->valuedEntry()->valuation_rate, 1e-6);
        $this->assertSame(['1300' => [2000.0, 0.0], '2100' => [0.0, 2000.0]], $this->linesOf($this->journalSignature($invoice), 'stock'));
    }
}
