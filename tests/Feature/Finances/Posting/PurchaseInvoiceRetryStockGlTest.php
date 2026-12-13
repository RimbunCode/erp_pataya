<?php

namespace Tests\Feature\Finances\Posting;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Core\GlPostingStatus;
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
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Purchase\PurchaseReceiptService;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\AssertsPostingParity;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Retry posting Purchase Invoice (Finance Fase 4, keputusan pemilik produk 13 Desember 2026): total jurnal stok memakai
 * nilai per baris yang dicatat saat approve (`stock_gl_value`), bukan jumlah baris faktur, sehingga retry sebelum atau
 * sesudah Purchase Receipt tidak menjurnal persediaan dua kali.
 */
class PurchaseInvoiceRetryStockGlTest extends TestCase {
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
        $profiles->activate($profiles->createDraft('Profil stok retry', '2020-01-01', null, [
            'payable'                       => $this->payable->id,
            'expense'                       => $this->srnb->id,
            'stock'                         => $this->stockAccount->id,
            'stock_received_but_not_billed' => $this->srnb->id,
        ]));

        $this->warehouse = WarehouseFactory::new()->create();
        $item            = ItemFactory::new()->create(['is_fixed_asset' => false]);
        $this->variant   = ItemVariantFactory::new()->create(['item_id' => $item->id, 'is_stock_item' => true]);
        $unit            = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $this->itemUnit  = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $this->variant->update(['default_unit_id' => $unit->id]);

        $this->po = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'               => 'PO-RTY-1',
            'date'               => now(),
            'status'             => [FormStatus::SUBMITTED],
            'created_by_id'      => $this->user->id,
            'currency_code'      => 'IDR',
            'base_currency_code' => 'IDR',
            'exchange_rate'      => 1,
        ]));
        $this->poItem = PurchaseOrderItem::create([
            'purchase_order_id'   => $this->po->id,
            'item_id'             => $this->variant->id,
            'quantity'            => 2,
            'rate'                => 1000,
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
    }

    /**
     * @param  array<string, mixed>  $rowAttributes
     */
    private function approveReceipt(int|float $quantity = 2, array $rowAttributes = []): PurchaseReceipt {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'              => 'PR-' . fake()->unique()->randomNumber(8),
            'date'              => now(),
            'purchase_order_id' => $this->po->id,
            'created_by_id'     => $this->user->id,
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
            'currency_code'           => 'IDR',
            'base_currency_code'      => 'IDR',
            'exchange_rate'           => 1,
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
            'rate'                   => 1000,
            'tax_rate'               => 0,
            ...$itemAttributes,
        ]);
        app(PurchaseInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    /** Meniru kegagalan posting faktur: jurnal dihapus, status dikembalikan ke failed. */
    private function simulateFailedPosting(PurchaseInvoice $invoice): GlPostingStatus {
        DB::table('general_ledgers')->where('referenceable_id', $invoice->id)->delete();
        DB::table('journals')->where('source_id', $invoice->id)->delete();
        $status = GlPostingStatus::where('referenceable_type', PurchaseInvoice::class)->where('referenceable_id', $invoice->id)->sole();
        $status->update(['status' => FormStatus::FAILED, 'posted_at' => null, 'retry_count' => 1, 'last_error' => 'gagal']);

        return $status;
    }

    private function retry(GlPostingStatus $status): TestResponse {
        return $this
            ->withSession([
                'permissions' => [
                    GlPostingStatus::class => [0 => [[
                        'model'        => GlPostingStatus::class,
                        'level'        => 0,
                        'only_creator' => false,
                        'permissions'  => ['select' => true, 'read' => true, 'write' => true],
                    ]]],
                ],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->post(route('gl-posting-statuses.retry', $status));
    }

    /**
     * @return array<string, array{0: float, 1: float}>
     */
    private function linesOf(Model $document, string $purpose): array {
        $result = [];
        foreach ($this->journalSignature($document)[$purpose]['lines'] ?? [] as [$account, $debit, $credit]) {
            $result[$account] = [$debit, $credit];
        }
        ksort($result);

        return $result;
    }

    public function test_alur2_retry_before_the_receipt_posts_no_stock_journal_and_the_receipt_values_stock_once(): void {
        $invoice = $this->approveInvoice();
        $this->assertSame([], $this->linesOf($invoice, 'stock'));
        $this->assertEqualsWithDelta(0.0, (float) $invoice->items()->sole()->stock_gl_value, 1e-9, 'ALUR-2 dicatat 0, bukan null');

        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame([], $this->linesOf($invoice, 'stock'), 'retry tidak menjurnal stok dari jumlah baris faktur');
        $this->assertSame(['2000' => [0.0, 2000.0], '2100' => [2000.0, 0.0]], $this->linesOf($invoice, 'expense'));
        $this->assertPostingStatus($invoice, 'posted');

        $receipt = $this->approveReceipt();
        $this->assertSame(['1300' => [2000.0, 0.0], '2100' => [0.0, 2000.0]], $this->linesOf($receipt, 'default'));

        // Retry sesudah receipt menilai stok: faktur tetap tidak menjurnal stok (receipt sudah melakukannya).
        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame([], $this->linesOf($invoice, 'stock'));
        $this->assertEqualsWithDelta(0.0, $this->srnbCreditBalance([$invoice, $receipt]), 0.01, 'persediaan tercatat sekali');
    }

    public function test_alur1_retry_posts_the_same_stock_journal_as_the_approval_and_is_idempotent(): void {
        $this->approveReceipt();
        $invoice  = $this->approveInvoice(['rate' => 1200]);
        $expected = ['1300' => [2400.0, 0.0], '2100' => [0.0, 2400.0]];
        $this->assertSame($expected, $this->linesOf($invoice, 'stock'));

        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();
        $this->assertSame($expected, $this->linesOf($invoice, 'stock'));

        // Retry kedua (mis. tombol ditekan lagi) tidak menggandakan jurnal.
        $status->refresh()->update(['status' => FormStatus::FAILED, 'posted_at' => null]);
        $this->retry($status)->assertSessionHasNoErrors();
        $this->assertSame($expected, $this->linesOf($invoice, 'stock'));
        $this->assertSame(1, \count(array_filter(array_keys($this->journalSignature($invoice)), fn ($purpose) => $purpose === 'stock')));
    }

    public function test_foreign_invoice_retry_uses_the_invoice_exchange_rate(): void {
        $this->po->update(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000]);
        $this->poItem->update(['rate' => 100]);
        $this->approveReceipt();
        $invoice = $this->approveInvoice(['rate' => 100], ['currency_code' => 'USD', 'exchange_rate' => 16000]);

        $this->assertSame(['1300' => [3200000.0, 0.0], '2100' => [0.0, 3200000.0]], $this->linesOf($invoice, 'stock'));

        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame(['1300' => [3200000.0, 0.0], '2100' => [0.0, 3200000.0]], $this->linesOf($invoice, 'stock'));
    }

    public function test_off_po_receipt_row_retry_uses_the_value_valued_by_the_invoice(): void {
        $row = $this->makeOffPoReceiptRow(3);

        $invoice = $this->approveOffPoInvoice(['purchase_receipt_item_id' => $row->id, 'quantity' => 2, 'rate' => 500]);
        $this->assertSame(['1300' => [1000.0, 0.0], '2100' => [0.0, 1000.0]], $this->linesOf($invoice, 'stock'));
        $this->assertEqualsWithDelta(1000.0, (float) $invoice->items()->sole()->stock_gl_value, 1e-9);

        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame(['1300' => [1000.0, 0.0], '2100' => [0.0, 1000.0]], $this->linesOf($invoice, 'stock'));
    }

    public function test_free_item_retry_uses_the_value_valued_by_the_invoice(): void {
        $this->makeOffPoReceiptRow(2);

        $invoice = $this->approveOffPoInvoice(['quantity' => 2, 'rate' => 700]);
        $this->assertSame(['1300' => [1400.0, 0.0], '2100' => [0.0, 1400.0]], $this->linesOf($invoice, 'stock'));

        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame(['1300' => [1400.0, 0.0], '2100' => [0.0, 1400.0]], $this->linesOf($invoice, 'stock'));
    }

    public function test_free_item_without_a_receipt_yet_retries_with_no_stock_journal(): void {
        $invoice = $this->approveOffPoInvoice(['quantity' => 2, 'rate' => 700]);
        $this->assertSame([], $this->linesOf($invoice, 'stock'));

        $status = $this->simulateFailedPosting($invoice);
        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame([], $this->linesOf($invoice, 'stock'));
    }

    public function test_invoice_approved_before_this_fix_retries_without_a_stock_journal_instead_of_doubling(): void {
        $invoice = $this->approveInvoice();
        $status  = $this->simulateFailedPosting($invoice);
        PurchaseInvoiceItem::query()->where('purchase_invoice_id', $invoice->id)->update(['stock_gl_value' => null]);

        $this->retry($status)->assertSessionHasNoErrors();

        $this->assertSame([], $this->linesOf($invoice, 'stock'));
        $this->assertPostingStatus($invoice, 'posted');
    }

    public function test_stock_gl_value_from_a_client_is_discarded_by_fill_item_relations(): void {
        $method = new \ReflectionMethod(PurchaseInvoiceService::class, 'fillItemRelations');
        $source = file_get_contents((string) $method->getFileName());

        $this->assertStringContainsString("\$data['stock_gl_value'] = null;", $source);
    }

    /**
     * Receipt di luar PO (tanpa PO Item) yang disetujui: SLE pending baris itu menunggu faktur.
     */
    private function makeOffPoReceiptRow(float $quantity): PurchaseReceiptItem {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'              => 'PR-' . fake()->unique()->randomNumber(8),
            'date'              => now(),
            'purchase_order_id' => $this->po->id,
            'created_by_id'     => $this->user->id,
        ]));
        $row = PurchaseReceiptItem::create([
            'purchase_receipt_id' => $receipt->id,
            'item_id'             => $this->variant->id,
            'item_unit_id'        => $this->itemUnit->id,
            'quantity'            => $quantity,
            'target_warehouse_id' => $this->warehouse->id,
        ]);
        app(PurchaseReceiptService::class)->onApproved($receipt);

        return $row->fresh();
    }

    /**
     * Faktur satu baris tanpa PO Item (baris receipt atau item bebas) pada PO yang sama.
     *
     * @param  array<string, mixed>  $itemAttributes
     */
    private function approveOffPoInvoice(array $itemAttributes): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now(),
            'expanse_head_account_id' => $this->srnb->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->po->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
            'currency_code'           => 'IDR',
            'base_currency_code'      => 'IDR',
            'exchange_rate'           => 1,
        ]);
        $invoice->forceFill(['submitted_at' => now()])->save();
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id'             => $this->variant->id,
            'tax_rate'            => 0,
            ...$itemAttributes,
        ]);
        app(PurchaseInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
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
}
