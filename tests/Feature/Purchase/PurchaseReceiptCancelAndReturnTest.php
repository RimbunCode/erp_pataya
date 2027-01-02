<?php

namespace Tests\Feature\Purchase;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Http\Controllers\Finances\PurchaseInvoiceController;
use App\Http\Requests\Purchase\PurchaseReceiptRequest;
use App\Jobs\Asset\RecalculateAssetPurchaseValuationJob;
use App\Listeners\Asset\CreateAssetFromPurchase;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use App\Models\Core\Branch;
use App\Models\Core\ModelConnection;
use App\Models\Finances\Account;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseSetting;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\User\User;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Asset\AssetService;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Inventory\DeliveryNoteService;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\StockEntryService;
use App\Services\Purchase\PurchaseOrderService;
use App\Services\Purchase\PurchaseReceiptService;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\RecordsRowLocks;
use Tests\TestCase;

/**
 * Pembatalan Purchase Receipt dan retur Purchase Receipt (keputusan pemilik produk 13 Desember 2026): pembatalan membalik
 * stok, layer queue, reservasi `incomings`, `received_quantity` PO, dan returned_quantity; ditolak bila ada retur atau
 * Purchase Invoice aktif atau barangnya sudah terpakai. Perbaikan retur: batas jumlah di server, satuan returned_quantity,
 * tanggal SLE retur.
 */
class PurchaseReceiptCancelAndReturnTest extends TestCase {
    use BuildsFinanceFixtures, RecordsRowLocks, RefreshDatabase;

    private Account $payable;
    private Account $srnb;
    private Account $stockAccount;
    private Account $cogs;
    private Warehouse $warehouse;
    private ItemVariant $variant;
    private ItemUnit $itemUnit;
    private PurchaseOrder $po;
    private PurchaseOrderItem $poItem;
    private PurchaseReceiptService $service;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, PurchaseInvoice::class, PurchaseOrder::class, PurchaseReceipt::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class, DeliveryNote::class, InternalOrder::class, StockEntry::class]);

        $this->payable      = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->srnb         = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->stockAccount = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $this->cogs         = $this->makeAccount('5000', 'HPP', 'expense', 'debit', 'cost_of_goods_sold');

        $profiles = app(PostingProfileService::class);
        $profiles->activate($profiles->createDraft('Profil stok', '2020-01-01', null, [
            'payable'                       => $this->payable->id,
            'expense'                       => $this->srnb->id,
            'stock'                         => $this->stockAccount->id,
            'stock_received_but_not_billed' => $this->srnb->id,
            'cost_of_goods_sold'            => $this->cogs->id,
            'stock_adjustment'              => $this->cogs->id,
        ], [['role' => 'expense', 'account_id' => $this->makeAccount('1110', 'Aset Tetap', 'asset')->id, 'is_stock_item' => false]]));

        $this->warehouse = WarehouseFactory::new()->create();
        $item            = ItemFactory::new()->create(['is_fixed_asset' => false]);
        $this->variant   = ItemVariantFactory::new()->create(['item_id' => $item->id, 'is_stock_item' => true]);
        $unit            = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $this->itemUnit  = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $this->variant->update(['default_unit_id' => $unit->id]);

        $this->po = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-CAN-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));
        $this->poItem = PurchaseOrderItem::create([
            'purchase_order_id'   => $this->po->id,
            'item_id'             => $this->variant->id,
            'quantity'            => 10,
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
        $stock->updateDetails('increment', 'incomings', $this->po->code, 10);

        $this->service = app(PurchaseReceiptService::class);
    }

    /** @param  array<string, mixed>  $rowAttributes */
    private function approveReceipt(float $quantity = 4, array $rowAttributes = [], ?PurchaseReceipt $returnAgainst = null, ?string $date = null): PurchaseReceipt {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'              => 'PR-' . fake()->unique()->randomNumber(8),
            'date'              => $date ?? now()->subDay(),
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

        $this->service->onApproved($receipt);

        return $receipt->fresh();
    }

    private function approveInvoice(float $quantity = 4, bool $approve = true, float $rate = 1000, array $itemAttributes = []): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now(),
            'expanse_head_account_id' => $this->srnb->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->po->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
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
            'quantity'               => $quantity,
            'rate'                   => $rate,
            'tax_rate'               => 0,
            'discount_amount'        => 0,
            ...$itemAttributes,
        ]);
        if ($approve) {
            app(PurchaseInvoiceService::class)->onApproved($invoice);
        }

        return $invoice->fresh();
    }

    private function stock(): Stock {
        return Stock::query()->where('item_variant_id', $this->variant->id)->where('warehouse_id', $this->warehouse->id)->firstOrFail();
    }

    /** Harga penilaian penerimaan terakhir = layer FIFO terakhir. */
    private function lastLayerRate(): float {
        $queue = $this->stock()->stock_queue;

        return (float) end($queue)['rate'];
    }

    private function incomings(): float {
        return (float) ($this->stock()->details['incomings'][$this->po->code] ?? 0);
    }

    private function receivedQuantity(): float {
        return (float) $this->poItem->fresh()->received_quantity;
    }

    private function rowOf(PurchaseReceipt $receipt): PurchaseReceiptItem {
        return $receipt->items()->firstOrFail();
    }

    private function assertRejected(callable $action, string $key = 'status', ?string $message = null): void {
        try {
            $action();
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
            if ($message !== null) {
                $this->assertSame($message, $exception->errors()[$key][0]);
            }
        }
    }

    #[Test]
    public function a_draft_receipt_of_a_canceled_order_cannot_be_submitted(): void {
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'          => 'PR-DRAFT', 'date' => now(), 'purchase_order_id' => $this->po->id,
            'created_by_id' => $this->user->id, 'status' => [FormStatus::DRAFT],
        ]));
        DB::table('purchase_orders')->where('id', $this->po->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->assertRejected(fn () => $this->service->submit($receipt));
        $this->assertSame('PR-DRAFT', $receipt->fresh()->code);
    }

    #[Test]
    public function cancel_reverses_stock_queue_incomings_and_received_quantity(): void {
        $receipt = $this->approveReceipt(4);
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertEqualsWithDelta(6.0, $this->incomings(), 0.0001);
        $this->assertEqualsWithDelta(4.0, $this->receivedQuantity(), 0.0001);
        $this->assertSame(1, StockLedgerEntry::count());

        $this->service->cancel($receipt);

        $this->assertSame([FormStatus::CANCELED], $receipt->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertSame([], array_values(array_filter($this->stock()->stock_queue, fn (array $layer): bool => (float) $layer['quantity'] > 0)));
        $this->assertEqualsWithDelta(10.0, $this->incomings(), 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->receivedQuantity(), 0.0001);
        $this->assertSame(0, StockLedgerEntry::count());
    }

    #[Test]
    public function cancel_of_a_draft_receipt_only_changes_the_status(): void {
        $draft = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code' => 'PR-DRAFT', 'date' => now(), 'purchase_order_id' => $this->po->id, 'created_by_id' => $this->user->id,
        ]));

        $this->service->cancel($draft);

        $this->assertSame([FormStatus::CANCELED], $draft->fresh()->status);
        $this->assertEqualsWithDelta(10.0, $this->incomings(), 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_when_the_goods_were_already_partly_used(): void {
        $receipt = $this->approveReceipt(4);
        $stock   = $this->stock();
        // Barang dipakai pengiriman: queue tinggal 1 dari 4, stok 1.
        $queue                = $stock->stock_queue;
        $queue[0]['quantity'] = 1;
        $stock->update(['quantity' => 1, 'stock_queue' => $queue]);

        $this->assertRejected(fn () => $this->service->cancel($receipt));

        $this->assertNotContains(FormStatus::CANCELED, $receipt->fresh()->status);
        $this->assertEqualsWithDelta(1.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertEqualsWithDelta(4.0, $this->receivedQuantity(), 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_while_an_active_return_exists_and_allowed_after_the_return_is_cancelled(): void {
        $receipt = $this->approveReceipt(4);
        $return  = $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($receipt)->id], $receipt);

        $this->assertRejected(fn () => $this->service->cancel($receipt->fresh()), message: __('purchase/purchaseReceipt.validation.cancel_blocked_by_return', ['returns' => $return->fresh()->code]));
        $this->assertEqualsWithDelta(3.0, (float) $this->stock()->quantity, 0.0001);

        $this->service->cancel($return);
        $this->service->cancel($receipt->fresh());

        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->receivedQuantity(), 0.0001);
        $this->assertEqualsWithDelta(10.0, $this->incomings(), 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_while_an_active_invoice_has_taken_the_value_and_allowed_after_it_is_cancelled(): void {
        $receipt = $this->approveReceipt(4);
        $invoice = $this->approveInvoice(4);

        $this->assertRejected(fn () => $this->service->cancel($receipt->fresh()), message: __('purchase/purchaseReceipt.validation.cancel_blocked_by_invoice', ['invoices' => $invoice->fresh()->code]));
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);

        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['status' => json_encode([FormStatus::CANCELED->value]), 'canceled_at' => now()]);

        $this->service->cancel($receipt->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function cancel_restores_only_the_incomings_that_were_released_and_never_more_than_the_open_order(): void {
        PurchaseSetting::current()->update(['over_receipt_tolerance_percent' => 50]);
        $first  = $this->approveReceipt(6);
        $second = $this->approveReceipt(6);
        $this->assertEqualsWithDelta(0.0, $this->incomings(), 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) $this->rowOf($second)->incoming_released, 0.0001);

        $this->service->cancel($first);

        // Sisa pesanan 4 (10 dikurangi 6 yang masih diterima), bukan 6.
        $this->assertEqualsWithDelta(4.0, $this->incomings(), 0.0001);
        $this->assertEqualsWithDelta(6.0, $this->receivedQuantity(), 0.0001);
        $this->assertEqualsWithDelta(6.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function a_receipt_into_another_warehouse_releases_the_incomings_of_the_order_warehouse(): void {
        $other   = WarehouseFactory::new()->create();
        $receipt = $this->approveReceipt(4, ['target_warehouse_id' => $other->id]);
        $this->assertEqualsWithDelta(6.0, $this->incomings(), 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) $this->rowOf($receipt)->incoming_released, 0.0001);

        $return = $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($receipt)->id, 'target_warehouse_id' => $other->id], $receipt);
        $this->assertEqualsWithDelta(7.0, $this->incomings(), 0.0001);

        $this->service->cancel($return);
        $this->assertEqualsWithDelta(6.0, $this->incomings(), 0.0001);

        $this->service->cancel($receipt->fresh());
        $this->assertEqualsWithDelta(10.0, $this->incomings(), 0.0001);
        $this->assertSame([], (array) (Stock::query()->where('warehouse_id', $other->id)->firstOrFail()->details['incomings'] ?? []));
    }

    #[Test]
    public function the_data_repair_migration_moves_stuck_incomings_back_to_the_order_line(): void {
        $other   = WarehouseFactory::new()->create();
        $receipt = $this->approveReceipt(4, ['target_warehouse_id' => $other->id]);
        // Keadaan lama: pelepasan jatuh ke gudang penerimaan, jadi gudang baris PO masih memegang 10.
        $this->stock()->updateDetails('increment', 'incomings', $this->po->code, 4);
        DB::table('purchase_receipt_items')->where('purchase_receipt_id', $receipt->id)->update(['incoming_released' => 0]);

        $migration = require database_path('migrations/2026_12_31_200001_repair_incomings_of_cross_warehouse_receipts.php');
        $migration->up();
        $migration->up();

        $this->assertEqualsWithDelta(6.0, $this->incomings(), 0.0001);
        $this->assertNull($this->rowOf($receipt)->incoming_released);
    }

    #[Test]
    public function cancel_is_rejected_while_a_pending_invoice_touches_the_order_item_even_before_valuation(): void {
        $receipt = $this->approveReceipt(4);
        $this->approveInvoice(4, approve: false);

        $this->assertRejected(fn () => $this->service->cancel($receipt->fresh()));
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_when_a_free_invoice_item_on_the_same_order_already_allocated_the_goods(): void {
        $receipt = $this->approveReceipt(4, ['purchase_order_item_id' => null]);
        $invoice = PurchaseInvoice::create([
            'date'                    => now(),
            'expanse_head_account_id' => $this->srnb->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->po->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::UNPAID],
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id'             => $this->variant->id,
            'quantity'            => 4,
            'allocated_qty'       => 4,
            'rate'                => 1000,
            'tax_rate'            => 0,
            'discount_amount'     => 0,
        ]);

        $this->assertRejected(fn () => $this->service->cancel($receipt->fresh()));
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);

        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['status' => json_encode([FormStatus::CANCELED->value]), 'canceled_at' => now()]);
        $this->service->cancel($receipt->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_while_a_fixed_asset_created_from_the_receipt_is_active(): void {
        $receipt = $this->approveReceipt(4);
        $asset   = Asset::factory()->create(['purchase_receipt_item_id' => $this->rowOf($receipt)->id, 'status' => [FormStatus::ACTIVE]]);

        $this->assertRejected(fn () => $this->service->cancel($receipt->fresh()));
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);

        DB::table('assets')->where('id', $asset->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $this->service->cancel($receipt->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_when_it_would_leave_less_stock_than_is_reserved_for_sales_orders(): void {
        $receipt = $this->approveReceipt(4);
        $this->stock()->updateDetails('increment', 'reservations', 'SO-X', 3);

        $this->assertRejected(fn () => $this->service->cancel($receipt->fresh()));
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function the_queued_listener_skips_a_receipt_canceled_before_its_asset_was_created(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $this->variant->item->update(['is_fixed_asset' => true]);
        $receipt = $this->approveReceipt(2);

        // Aset yang belum dibuat tidak menahan pembatalan; listener tidak membuat aset hantu.
        $this->service->cancel($receipt->fresh());
        app(CreateAssetFromPurchase::class)->handle(new FixedAssetItemApproved($receipt->fresh(), $this->rowOf($receipt), $this->variant->item));
        $this->assertSame(0, Asset::query()->count());
    }

    #[Test]
    public function received_quantity_is_kept_in_the_order_unit_when_the_stock_unit_differs(): void {
        // 2 lusin dipesan (stok dalam pcs): diterima 2 lusin = 24 pcs, bukan "Over Received".
        $this->poItem->update(['quantity' => 2, 'conversion_factor' => 12]);
        // PO yang sudah disetujui berstatus "to receive"; status terima hanya mengganti status itu.
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE]])->saveQuietly();

        $receipt = $this->approveReceipt(2, ['conversion_factor' => 12]);

        $this->assertEqualsWithDelta(24.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertEqualsWithDelta(2.0, $this->receivedQuantity(), 0.0001);
        app(PurchaseOrderService::class)->updatePurchaseOrderReceiveStatus($this->po->fresh());
        $this->assertContains(FormStatus::RECEIVED, $this->po->fresh()->status);

        $this->service->cancel($receipt);
        $this->assertEqualsWithDelta(0.0, $this->receivedQuantity(), 0.0001);
    }

    #[Test]
    public function a_receipt_after_a_cancelled_invoice_is_not_valued_at_the_cancelled_price(): void {
        $invoice = $this->approveInvoice(4);
        app(PurchaseInvoiceService::class)->cancel($invoice);

        $this->approveReceipt(4);

        $this->assertFalse($this->stock()->stock_queue[0]['is_valuated']);
    }

    #[Test]
    public function incomings_restore_limit_uses_stock_units_for_a_converted_order_unit(): void {
        $this->poItem->update(['conversion_factor' => 12]);
        $this->stock()->updateDetails('increment', 'incomings', $this->po->code, 110);
        $first = $this->approveReceipt(5, ['conversion_factor' => 12]);
        $this->approveReceipt(5, ['conversion_factor' => 12]);
        $this->assertEqualsWithDelta(0.0, $this->incomings(), 0.0001);

        $this->service->cancel($first);

        $this->assertEqualsWithDelta(60.0, $this->incomings(), 0.0001);
    }

    #[Test]
    public function cancel_is_allowed_when_stock_was_already_below_the_commitments_before_it(): void {
        $receipt = $this->approveReceipt(4);
        $this->stock()->updateDetails('increment', 'reservations', 'SO-X', 10);

        $this->service->cancel($receipt->fresh());

        $this->assertSame([FormStatus::CANCELED], $receipt->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function request_rejects_a_return_against_a_receipt_that_is_not_received(): void {
        $original = $this->approveReceipt(4);
        $row      = $this->rowOf($original);

        $errors = function () use ($original, $row): array {
            $data = ['items' => [[
                'id'                     => (string) Str::ulid(),
                'item'                   => ['id' => $this->variant->id],
                'quantity'               => 1,
                'unit'                   => ['id' => $this->itemUnit->id],
                'return_against_item_id' => $row->id,
            ]], 'return_against' => ['id' => $original->id]];
            $validator = Validator::make($data, ['items.*.quantity' => ['nullable', 'numeric']]);
            $request   = PurchaseReceiptRequest::create('/', 'POST', $data);
            $request->setContainer(app());
            $request->withValidator($validator);
            $validator->passes();

            return $validator->errors()->toArray();
        };

        $this->assertArrayNotHasKey('return_against.id', $errors());
        DB::table('purchase_receipts')->where('id', $original->id)->update(['status' => json_encode([FormStatus::DRAFT->value])]);
        $this->assertArrayHasKey('return_against.id', $errors());
    }

    #[Test]
    public function forward_receipt_stock_ledger_entry_uses_the_document_date(): void {
        $receipt = $this->approveReceipt(4, [], null, '2026-11-20');

        $entry = StockLedgerEntry::query()->where('referenceable_id', $receipt->id)->firstOrFail();
        $this->assertSame('2026-11-20', $entry->transaction_date->toDateString());
    }

    #[Test]
    public function a_return_against_a_receipt_that_is_not_received_is_rejected(): void {
        $original = $this->approveReceipt(4);
        DB::table('purchase_receipts')->where('id', $original->id)->update(['status' => json_encode([FormStatus::DRAFT->value])]);

        $this->assertRejected(fn () => $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($original)->id], $original->fresh()), 'items');
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function return_limit_is_enforced_on_the_server_and_returned_quantity_stays_in_the_origin_unit(): void {
        $original = $this->approveReceipt(4);
        $row      = $this->rowOf($original);

        $this->approveReceipt(3, ['return_against_item_id' => $row->id], $original);
        $this->assertEqualsWithDelta(3.0, (float) $row->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $row->fresh()->unreturned_quantity, 0.0001);

        $this->assertRejected(fn () => $this->approveReceipt(2, ['return_against_item_id' => $row->id], $original), 'items');
        $this->assertEqualsWithDelta(3.0, (float) $row->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function returned_quantity_uses_the_origin_line_unit_when_the_stock_unit_differs(): void {
        $original = $this->approveReceipt(1, ['conversion_factor' => 2]);
        $row      = $this->rowOf($original);
        $this->assertEqualsWithDelta(2.0, (float) $this->stock()->quantity, 0.0001);

        $this->approveReceipt(1, ['return_against_item_id' => $row->id, 'conversion_factor' => 2], $original);

        $this->assertEqualsWithDelta(1.0, (float) $row->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $row->fresh()->unreturned_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function return_stock_ledger_entry_uses_the_document_date(): void {
        $original = $this->approveReceipt(4);
        $return   = $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($original)->id], $original, '2026-11-20');

        $entry = StockLedgerEntry::query()->where('referenceable_id', $return->id)->firstOrFail();
        $this->assertSame('2026-11-20', $entry->transaction_date->toDateString());
    }

    #[Test]
    public function cancelling_a_return_restores_stock_queue_incomings_received_quantity_and_returned_quantity(): void {
        $original = $this->approveReceipt(4);
        $row      = $this->rowOf($original);
        $return   = $this->approveReceipt(3, ['return_against_item_id' => $row->id], $original);
        $this->assertEqualsWithDelta(1.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertEqualsWithDelta(1.0, $this->receivedQuantity(), 0.0001);
        $this->assertEqualsWithDelta(9.0, $this->incomings(), 0.0001);

        $this->service->cancel($return);

        $this->assertSame([FormStatus::CANCELED], $return->fresh()->status);
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) array_sum(array_column($this->stock()->stock_queue, 'quantity')), 0.0001);
        $this->assertEqualsWithDelta(4.0, $this->receivedQuantity(), 0.0001);
        $this->assertEqualsWithDelta(6.0, $this->incomings(), 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $row->fresh()->returned_quantity, 0.0001);
        $this->assertSame(0, DB::table('stock_return_applications')->whereNull('reversed_at')->count());

        // Jumlah itu dapat diretur lagi.
        $this->approveReceipt(4, ['return_against_item_id' => $row->id], $original);
        $this->assertEqualsWithDelta(0.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function cancelling_a_return_puts_the_taken_layer_back_even_when_it_was_dropped_from_the_queue(): void {
        $original = $this->approveReceipt(4);
        $row      = $this->rowOf($original);
        $return   = $this->approveReceipt(4, ['return_against_item_id' => $row->id], $original);
        // Layer asal habis diambil retur lalu dibuang dari queue oleh proses lain.
        $this->stock()->update(['stock_queue' => []]);

        $this->service->cancel($return);

        $queue = $this->stock()->stock_queue;
        $this->assertCount(1, $queue);
        $this->assertEqualsWithDelta(4.0, (float) $queue[0]['quantity'], 0.0001);
        $this->assertSame($row->id, $queue[0]['receipt_item_id']);
        $this->assertEqualsWithDelta(4.0, (float) $this->stock()->quantity, 0.0001);
    }

    #[Test]
    public function an_invoice_values_only_the_receipt_line_of_the_billed_order_item(): void {
        // Barang yang sama di dua baris PO (gudang dan harga berbeda); hanya baris kedua yang ditagih.
        $other  = WarehouseFactory::new()->create();
        $second = PurchaseOrderItem::create([
            'purchase_order_id'   => $this->po->id,
            'item_id'             => $this->variant->id,
            'quantity'            => 5,
            'rate'                => 2000,
            'target_warehouse_id' => $other->id,
            'item_unit_id'        => $this->itemUnit->id,
        ]);
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create(['code' => 'PR-TWO', 'date' => now(), 'purchase_order_id' => $this->po->id, 'created_by_id' => $this->user->id]));
        ModelConnection::create(['model_type' => PurchaseOrder::class, 'model_id' => $this->po->id, 'reference_type' => PurchaseReceipt::class, 'reference_id' => $receipt->id]);
        foreach ([$this->poItem, $second] as $poItem) {
            PurchaseReceiptItem::create(['purchase_receipt_id' => $receipt->id, 'purchase_order_item_id' => $poItem->id, 'item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnit->id, 'quantity' => 5, 'target_warehouse_id' => $poItem->target_warehouse_id]);
        }
        $this->service->onApproved($receipt);

        $first        = $this->poItem;
        $this->poItem = $second;
        $this->approveInvoice(5);
        $this->poItem = $first;

        $this->assertFalse($this->stock()->stock_queue[0]['is_valuated']);
        $this->assertTrue(Stock::query()->where('warehouse_id', $other->id)->firstOrFail()->stock_queue[0]['is_valuated']);
    }

    #[Test]
    public function billed_quantity_is_kept_in_the_order_unit(): void {
        // PO 2 lusin; faktur dalam lusin dan dalam pcs sama-sama tercatat dalam lusin.
        $this->poItem->update(['quantity' => 2, 'conversion_factor' => 12]);
        $this->approveReceipt(2, ['conversion_factor' => 12]);

        $this->approveInvoice(1, true, 1000, ['conversion_factor' => 12]);
        $this->assertEqualsWithDelta(1.0, (float) $this->poItem->fresh()->billed_quantity, 0.0001);

        $this->approveInvoice(12, true, 1000 / 12, ['conversion_factor' => 1]);
        $this->assertEqualsWithDelta(2.0, (float) $this->poItem->fresh()->billed_quantity, 0.0001);
    }

    #[Test]
    public function cancelling_an_invoice_returns_the_remaining_stock_to_the_receipt_price(): void {
        $this->approveReceipt(4);
        $invoice = $this->approveInvoice(4, true, 1500);
        // 1 unit sudah keluar sesudah dinilai.
        $queue                = $this->stock()->stock_queue;
        $queue[0]['quantity'] = 3;
        $this->stock()->update(['quantity' => 3, 'stock_queue' => $queue]);

        app(PurchaseInvoiceService::class)->cancel($invoice);

        $layer = $this->stock()->stock_queue[0];
        $this->assertEqualsWithDelta(1000.0, (float) $layer['rate'], 1e-6);
        $this->assertFalse($layer['is_valuated']);
        $this->assertEqualsWithDelta(3.0, (float) $layer['quantity'], 1e-6);
        // Kartu stok dipecah: 3 unit tersisa kembali belum dinilai, 1 unit yang keluar tetap bernilai harga faktur.
        $entries = StockLedgerEntry::query()->where('item_id', $this->variant->id)->get();
        $pending = $entries->where('is_valuated', false)->sole();
        $this->assertEqualsWithDelta(3.0, (float) $pending->quantity_change, 1e-6);
        $this->assertEqualsWithDelta(0.0, (float) $pending->change_in_stock_value, 1e-6);
        $this->assertEqualsWithDelta(1500.0, (float) $entries->where('is_valuated', true)->sole()->change_in_stock_value, 1e-6);
        // 1 unit sudah keluar pada harga faktur: debit stoknya dipulihkan, utang pada harga pesanan, selisih ke HPP.
        $this->assertPriceCorrection([$this->stockAccount->id => 1500, $this->srnb->id => -1000, $this->cogs->id => -500]);

        // Faktur pengganti hanya menilai 3 unit yang tersisa.
        $this->approveInvoice(4, true, 1500);

        $lines = GeneralLedger::query()->where('account_id', $this->stockAccount->id)->get();
        // 1500 = pengeluaran 1 unit yang di sini disimulasikan tanpa jurnal.
        $this->assertEqualsWithDelta(3 * 1500 + 1500, (float) ($lines->sum('debit') - $lines->sum('credit')), 0.01);
    }

    #[Test]
    public function cancelling_an_invoice_approved_before_receipt_journals_the_price_difference(): void {
        $invoice = $this->approveInvoice(4, true, 1500);
        $this->approveReceipt(4);
        $queue                = $this->stock()->stock_queue;
        $queue[0]['quantity'] = 3;
        $this->stock()->update(['quantity' => 3, 'stock_queue' => $queue]);

        app(PurchaseInvoiceService::class)->cancel($invoice);

        $this->assertEqualsWithDelta(1000.0, (float) $this->stock()->stock_queue[0]['rate'], 1e-6);
        $this->assertPriceCorrection([$this->srnb->id => 2000, $this->stockAccount->id => -1500, $this->cogs->id => -500]);
    }

    #[Test]
    public function a_replacement_invoice_values_every_unit_left_after_a_return_and_a_cancellation(): void {
        $receipt = $this->approveReceipt(4);
        $invoice = $this->approveInvoice(4, true, 1500);
        $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($receipt)->id], $receipt);

        app(PurchaseInvoiceService::class)->cancel($invoice);
        $this->approveInvoice(4, true, 1500);

        $queue = collect($this->stock()->stock_queue);
        $this->assertTrue($queue->every(fn (array $layer): bool => (bool) $layer['is_valuated']));
        $this->assertEqualsWithDelta(4500.0, (float) $queue->sum(fn (array $layer): float => $layer['rate'] * $layer['quantity']), 1e-6);
        $lines = GeneralLedger::query()->where('account_id', $this->stockAccount->id)->get();
        $this->assertEqualsWithDelta(4500.0, (float) ($lines->sum('debit') - $lines->sum('credit')), 0.01);
    }

    #[Test]
    public function cancelling_an_invoice_gives_back_the_billed_quantity_once(): void {
        $receipt = $this->approveReceipt(4);
        $invoice = $this->approveInvoice(3);
        $this->assertEqualsWithDelta(3.0, (float) $this->poItem->fresh()->billed_quantity, 1e-9);

        app(PurchaseInvoiceService::class)->cancel($invoice);
        $this->assertSame(0.0, (float) $this->poItem->fresh()->billed_quantity);
        // Pembatalan kedua tidak mengurangi tagihan faktur lain.
        $this->approveInvoice(2);
        app(PurchaseInvoiceService::class)->cancel($invoice->fresh());
        $this->assertEqualsWithDelta(2.0, (float) $this->poItem->fresh()->billed_quantity, 1e-9);
        $this->assertSame(0.0, (float) $this->rowOf($receipt)->fresh()->billed_quantity);
    }

    #[Test]
    public function a_second_cancellation_ignores_a_return_made_before_that_invoice(): void {
        $receipt = $this->approveReceipt(4);
        $first   = $this->approveInvoice(4, true, 1500);
        $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($receipt)->id], $receipt);
        app(PurchaseInvoiceService::class)->cancel($first);
        $second = $this->approveInvoice(3, true, 1500);

        $this->issueOne($this->variant);

        app(PurchaseInvoiceService::class)->cancel($second);

        // Retur sebelum faktur kedua tidak dihitung lagi: 1 unit yang keluar masuk HPP.
        $this->assertPriceCorrection([$this->stockAccount->id => 1500, $this->srnb->id => -1000, $this->cogs->id => -500], $second->id);
    }

    #[Test]
    public function a_substitute_item_keeps_its_cost_of_goods_sold_on_cancellation(): void {
        $substitute = ItemVariantFactory::new()->create(['item_id' => $this->variant->item_id, 'is_stock_item' => true]);
        $this->approveReceipt(4, ['purchase_order_item_id' => null, 'replaces_purchase_order_item_id' => $this->poItem->id, 'replaced_quantity' => 4, 'item_id' => $substitute->id]);
        $invoice = $this->approveInvoice(4, true, 1500);
        $this->issueOne($substitute);

        app(PurchaseInvoiceService::class)->cancel($invoice);

        $this->assertPriceCorrection([$this->stockAccount->id => 1500, $this->srnb->id => -1500, $this->cogs->id => 0]);
    }

    #[Test]
    public function cancelling_an_invoice_and_then_its_return_does_not_bill_the_order_again(): void {
        $this->approveReceipt(4);
        $invoice = $this->approveInvoice(4);
        $return  = PurchaseInvoice::create([
            'date'                    => now(),
            'expanse_head_account_id' => $this->srnb->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->po->id,
            'branch_id'               => $this->branch->id,
            'return_against_id'       => $invoice->id,
            'status'                  => [FormStatus::SUBMITTED],
        ]);
        $return->forceFill(['submitted_at' => now()])->save();
        PurchaseInvoiceItem::create([
            'purchase_invoice_id'    => $return->id,
            'purchase_order_item_id' => $this->poItem->id,
            'return_against_item_id' => $invoice->items()->sole()->id,
            'item_id'                => $this->variant->id,
            'quantity'               => 1,
            'rate'                   => 1000,
            'tax_rate'               => 0,
            'discount_amount'        => 0,
        ]);
        app(PurchaseInvoiceService::class)->onApproved($return);

        // Retur aktif menahan pembatalan faktur (31 Desember 2026): retur dibatalkan dulu.
        try {
            app(PurchaseInvoiceService::class)->cancel($invoice->fresh());
            $this->fail('Faktur dengan retur aktif tidak boleh dibatalkan.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertSame(3.0, (float) $this->poItem->fresh()->billed_quantity);

        app(PurchaseInvoiceService::class)->cancel($return->fresh());
        $this->assertSame(4.0, (float) $this->poItem->fresh()->billed_quantity);
        app(PurchaseInvoiceService::class)->cancel($invoice->fresh());
        $this->assertSame(0.0, (float) $this->poItem->fresh()->billed_quantity);
    }

    // ---- Aset (spec asset-cancel-and-purchase-return, Requirement 2) ----------------------------------------------

    /** Penerimaan barang aset tetap; asetnya dibuat listener (antrean sinkron). */
    private function assetReceipt(float $quantity): PurchaseReceipt {
        Asset::initPermissions();
        $this->variant->item->update(['is_fixed_asset' => true]);
        $this->variant->update(['is_stock_item' => false]);

        return $this->approveReceipt($quantity);
    }

    private function returnOf(PurchaseReceipt $receipt, float $quantity): PurchaseReceipt {
        return $this->approveReceipt($quantity, ['return_against_item_id' => $this->rowOf($receipt)->id], $receipt);
    }

    /**
     * @return list<array{0: int, 1: string, 2: float}> unit, status, nilai per aset, urut pembuatan
     */
    private function assetsOf(PurchaseReceipt $receipt): array {
        return Asset::query()->where('purchase_receipt_item_id', $this->rowOf($receipt)->id)->orderBy('id')->get()
            ->map(fn (Asset $asset): array => [(int) $asset->asset_quantity, $asset->status[0]->value, (float) $asset->net_purchase_amount])
            ->all();
    }

    private function onlyAsset(PurchaseReceipt $receipt): Asset {
        return Asset::query()->where('purchase_receipt_item_id', $this->rowOf($receipt)->id)->sole();
    }

    #[Test]
    public function a_return_is_refused_while_a_submitted_asset_holds_the_units(): void {
        $receipt = $this->assetReceipt(2);
        $asset   = $this->onlyAsset($receipt);
        $asset->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();

        $this->assertRejected(fn () => $this->returnOf($receipt, 1), 'items');
        $draft = PurchaseReceipt::query()->whereNotNull('return_against_id')->latest('id')->firstOrFail();
        $this->assertRejected(fn () => $this->service->submit($draft), 'items');

        $this->assertSame(0.0, (float) $this->rowOf($receipt)->returned_quantity);
        $this->assertSame([[2, 'active', 2000.0]], $this->assetsOf($receipt));
    }

    #[Test]
    public function a_return_reduces_draft_assets_newest_first_and_canceling_it_restores_them(): void {
        $receipt = $this->assetReceipt(4);
        $this->onlyAsset($receipt)->update(['asset_quantity' => 3, 'net_purchase_amount' => 3000]);
        Asset::factory()->create([
            'purchase_receipt_item_id' => $this->rowOf($receipt)->id, 'purchase_receipt_id' => $receipt->id,
            'status'                   => [FormStatus::DRAFT], 'asset_quantity' => 1,
        ]);

        $return = $this->returnOf($receipt, 2);

        // Terbaru habis (dibatalkan), sisanya dikurangi dari yang lama.
        $this->assertSame([[2, 'draft', 2000.0], [1, 'canceled']], [
            $this->assetsOf($receipt)[0], \array_slice($this->assetsOf($receipt)[1], 0, 2),
        ]);

        $this->service->cancel($return);

        $this->assertSame([[3, 'draft', 3000.0], [1, 'draft', 1000.0]], $this->assetsOf($receipt));
    }

    #[Test]
    public function a_draft_asset_reduced_by_a_partial_return_can_still_be_saved(): void {
        $receipt = $this->assetReceipt(4);
        $this->returnOf($receipt, 2);

        $this->assertSavesWithItsReceiptLink($this->onlyAsset($receipt));
    }

    #[Test]
    public function a_draft_can_be_saved_beside_a_canceled_sibling_on_the_same_receipt_line(): void {
        $receipt = $this->assetReceipt(4);
        $asset   = $this->onlyAsset($receipt);
        $asset->update(['asset_quantity' => 2]);
        Asset::factory()->create([
            'purchase_receipt_item_id' => $this->rowOf($receipt)->id, 'purchase_receipt_id' => $receipt->id,
            'status'                   => [FormStatus::CANCELED], 'asset_quantity' => 2, 'allow_bulk_quantity' => true,
        ]);
        $this->returnOf($receipt, 2);

        $this->assertSavesWithItsReceiptLink($asset);
    }

    private function assertSavesWithItsReceiptLink(Asset $asset): void {
        $location = AssetLocation::factory()->create(['branch_id' => $this->user->branches()->value('branches.id') ?? Branch::query()->value('id')]);
        $category = AssetCategory::factory()->create();

        $this->actingAs($this->user)
            ->withSession(['permissions' => [Asset::class => [0 => [[
                'model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true],
            ]]]]])
            ->putJson(route('assets.update', $asset), [
                'asset_name'               => 'Sesudah retur',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $asset->item_id,
                'purchase_receipt_item_id' => $asset->purchase_receipt_item_id,
                'allow_bulk_quantity'      => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, (int) $asset->refresh()->asset_quantity);
    }

    #[Test]
    public function canceling_a_return_of_units_whose_asset_the_user_canceled_creates_a_new_draft(): void {
        $receipt = $this->assetReceipt(2);
        $this->onlyAsset($receipt)->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $return = $this->returnOf($receipt, 2);

        $this->service->cancel($return);

        $assets = $this->assetsOf($receipt);
        $this->assertCount(2, $assets);
        $this->assertSame([2, 'draft', 2000.0], $assets[1]);
    }

    #[Test]
    public function an_amended_asset_never_holds_more_than_the_units_left(): void {
        $receipt = $this->assetReceipt(4);
        $asset   = $this->onlyAsset($receipt);
        $asset->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $this->returnOf($receipt, 3);

        $revision = $asset->fresh()->amend();

        $this->assertSame(1, (int) $revision->fresh()->asset_quantity);
        $this->assertSame(1000.0, (float) $revision->fresh()->net_purchase_amount);

        // Seluruh sisa sudah dipegang revisi yang hidup: aset batal lain tidak bisa direvisi.
        $other = Asset::factory()->create(['purchase_receipt_item_id' => $this->rowOf($receipt)->id, 'status' => [FormStatus::CANCELED]]);
        $this->assertRejected(fn () => $other->amend());
    }

    #[Test]
    public function canceling_a_receipt_cancels_its_draft_assets_and_refuses_their_amend(): void {
        $receipt = $this->assetReceipt(2);
        $asset   = $this->onlyAsset($receipt);

        $this->service->cancel($receipt->fresh());

        $this->assertTrue($asset->fresh()->isCanceled());
        $this->assertRejected(fn () => $asset->fresh()->amend());
    }

    #[Test]
    public function an_asset_job_running_after_a_return_creates_only_the_units_left(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $receipt = $this->assetReceipt(4);
        $this->returnOf($receipt, 3);

        app(CreateAssetFromPurchase::class)->handle(new FixedAssetItemApproved($receipt->fresh(), $this->rowOf($receipt), $this->variant->item));

        $this->assertSame([[1, 'draft', 1000.0]], $this->assetsOf($receipt));
    }

    private function returnInvoice(PurchaseInvoice $invoice, float $quantity): PurchaseInvoice {
        $return = PurchaseInvoice::create([
            'date'                    => now(),
            'expanse_head_account_id' => $this->srnb->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->po->id,
            'branch_id'               => $this->branch->id,
            'return_against_id'       => $invoice->id,
            'status'                  => [FormStatus::SUBMITTED],
        ]);
        $return->forceFill(['submitted_at' => now()])->save();
        PurchaseInvoiceItem::create([
            'purchase_invoice_id'    => $return->id,
            'purchase_order_item_id' => $this->poItem->id,
            'return_against_item_id' => $invoice->items()->sole()->id,
            'item_id'                => $this->variant->id,
            'quantity'               => $quantity,
            'rate'                   => 1500,
            'tax_rate'               => 0,
            'discount_amount'        => 0,
        ]);
        app(PurchaseInvoiceService::class)->onApproved($return);

        return $return->fresh();
    }

    /** QA RT35A-3: retur aktif disebut nomornya, juga saat status faktur asal sudah membuat `canCancel` false. */
    #[Test]
    public function canceling_a_purchase_invoice_with_an_active_return_names_the_return(): void {
        $this->approveReceipt(4);
        // Sama dengan rate baris retur di `returnInvoice`.
        $invoice = $this->approveInvoice(4, rate: 1500);
        $this->returnInvoice($invoice, 1)->forceFill(['code' => 'DN-AKTIF'])->saveQuietly();
        $reflection = new ReflectionClass(PurchaseInvoiceController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('model')->setValue($controller, PurchaseInvoice::class);

        try {
            $controller->cancel($invoice->id);
            $this->fail('Harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(__('finances/returnAgainst.cancel_blocked_by_return', ['returns' => 'DN-AKTIF']), $e->errors()['status'][0]);
        }
    }

    // ---- Retur faktur atas aset tanpa penerimaan (spec asset-cancel-and-purchase-return 2.5) --------------------

    /** Faktur 4 unit aset tanpa penerimaan; asetnya dibuat listener. Rate sama dengan baris retur `returnInvoice`. */
    private function directAssetInvoice(): PurchaseInvoice {
        Asset::initPermissions();
        $this->variant->item->update(['is_fixed_asset' => true]);
        $this->variant->update(['is_stock_item' => false]);

        return $this->approveInvoice(4, rate: 1500);
    }

    /** @return list<array{0: int, 1: string, 2: float}> */
    private function directAssetsOf(PurchaseInvoice $invoice): array {
        return Asset::withoutGlobalScope('branch')->where('purchase_invoice_item_id', $invoice->items()->sole()->id)->orderBy('id')->get()
            ->map(fn (Asset $asset): array => [(int) $asset->asset_quantity, $asset->status[0]->value, (float) $asset->net_purchase_amount])
            ->all();
    }

    #[Test]
    public function an_invoice_return_reduces_draft_assets_without_a_receipt_and_canceling_it_restores_them(): void {
        $invoice = $this->directAssetInvoice();
        $this->assertSame([[4, 'draft', 6000.0]], $this->directAssetsOf($invoice));

        $partial = $this->returnInvoice($invoice, 3);
        $this->assertSame([[1, 'draft', 1500.0]], $this->directAssetsOf($invoice));
        app(PurchaseInvoiceService::class)->cancel($partial);
        $this->assertSame([[4, 'draft', 6000.0]], $this->directAssetsOf($invoice));

        $full = $this->returnInvoice($invoice, 4);
        $this->assertSame('canceled', $this->directAssetsOf($invoice)[0][1]);
        app(PurchaseInvoiceService::class)->cancel($full);
        $this->assertSame([[4, 'draft', 6000.0]], $this->directAssetsOf($invoice));
    }

    #[Test]
    public function an_invoice_return_is_refused_while_a_submitted_asset_without_a_receipt_holds_the_units(): void {
        $invoice = $this->directAssetInvoice();
        $asset   = Asset::query()->where('purchase_invoice_id', $invoice->id)->sole();
        $asset->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();
        $message = __('purchase/purchaseReceipt.validation.return_assets_in_use', ['assets' => $asset->code]);
        $refusal = function (callable $action): ?string {
            try {
                $action();
            } catch (ValidationException $e) {
                return $e->errors()['items'][0] ?? null;
            }

            return null;
        };

        $this->assertSame($message, $refusal(fn () => $this->returnInvoice($invoice, 1)));
        // Pengajuan menuntut supplier, sama di faktur asal dan returnya.
        $supplierId = $this->makeSupplierId();
        $invoice->forceFill(['supplier_id' => $supplierId])->saveQuietly();
        $return = PurchaseInvoice::query()->whereNotNull('return_against_id')->sole();
        $return->forceFill(['status' => [FormStatus::DRAFT], 'supplier_id' => $supplierId])->saveQuietly();
        $this->assertSame($message, $refusal(fn () => app(PurchaseInvoiceService::class)->submit($return->fresh())));

        $this->assertSame(0.0, (float) $invoice->items()->sole()->returned_quantity);
        $this->assertSame([[4, 'active', 6000.0]], $this->directAssetsOf($invoice));
    }

    #[Test]
    public function an_amended_asset_without_a_receipt_holds_only_the_units_left_on_its_invoice_line(): void {
        $invoice = $this->directAssetInvoice();
        $asset   = Asset::query()->where('purchase_invoice_id', $invoice->id)->sole();
        $asset->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $this->returnInvoice($invoice, 3);

        $revision = $asset->fresh()->amend()->fresh();

        $this->assertSame(1, (int) $revision->asset_quantity);
        $this->assertSame(1500.0, (float) $revision->net_purchase_amount);
    }

    #[Test]
    public function an_asset_job_running_after_an_invoice_return_holds_only_the_units_left(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $invoice = $this->directAssetInvoice();
        $this->returnInvoice($invoice, 3);

        app(CreateAssetFromPurchase::class)->handle(new FixedAssetItemApproved($invoice->fresh(), $invoice->items()->sole(), $this->variant->item));

        $this->assertSame([[1, 'draft', 1500.0]], $this->directAssetsOf($invoice));
    }

    #[Test]
    public function an_invoice_return_and_its_cancel_leave_the_units_of_a_received_asset(): void {
        $receipt = $this->assetReceipt(4);
        $invoice = $this->approveInvoice(4, rate: 1500);
        $units   = fn (): array => Asset::withoutGlobalScope('branch')->orderBy('id')->pluck('asset_quantity')->map(fn ($quantity) => (int) $quantity)->all();

        $return = $this->returnInvoice($invoice, 1);
        $this->assertSame([4], $units());
        // Baris yang punya penerimaan tetap membatasi pecahan dengan qty faktur utuh (2.6).
        $this->assertSame(4.0, app(AssetPurchaseReturn::class)->invoiceLineQuantity($invoice->items()->sole()));

        app(PurchaseInvoiceService::class)->cancel($return);
        $this->assertSame([4], $units());
        $this->assertSame(4, (int) $this->onlyAsset($receipt)->asset_quantity);
    }

    #[Test]
    public function a_receipt_return_reduces_an_asset_moved_to_another_branch(): void {
        $receipt = $this->assetReceipt(4);
        $this->onlyAsset($receipt)->forceFill(['branch_id' => Branch::factory()->create()->id])->saveQuietly();
        $units = fn (): int => (int) Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $this->rowOf($receipt)->id)->sole()->asset_quantity;

        $return = $this->returnOf($receipt, 2);
        $this->assertSame(2, $units());

        $this->service->cancel($return);
        $this->assertSame(4, $units());
    }

    /** Spec asset-cancel-and-purchase-return 4.1: header sumber, baris pesanan, baris penerimaan, lalu aset. */
    #[Test]
    public function canceling_an_asset_and_approving_a_return_lock_in_the_same_order(): void {
        $receipt = $this->assetReceipt(4);
        $row     = $this->rowOf($receipt);
        $tables  = array_map(fn ($query) => $query->from, app(AssetService::class)->cancelLockQuery($this->onlyAsset($receipt)));
        $this->assertSame(['purchase_orders', 'purchase_receipts', 'purchase_order_items', 'purchase_receipt_items'], $tables);

        $log = $this->recordRowLocks(fn () => $this->returnOf($receipt, 1));

        $this->assertLessThan($this->firstTouch($log, 'purchase_order_items', $this->poItem->id), $this->firstTouch($log, 'purchase_orders', $this->po->id));
        $this->assertLessThan($this->firstTouch($log, 'purchase_order_items', $this->poItem->id), $this->firstTouch($log, 'purchase_receipts', $receipt->id));
        $this->assertLessThan($this->firstTouch($log, 'purchase_receipt_items', $row->id), $this->firstTouch($log, 'purchase_order_items', $this->poItem->id));
    }

    /** Status pembayaran retur yang berubah tidak menghitung ulang nilai aset; batal menghitung ulang. */
    #[Test]
    public function an_invoice_return_revalues_only_when_it_starts_or_stops_being_effective(): void {
        $invoice = $this->directAssetInvoice();
        Queue::fake();
        $return = $this->returnInvoice($invoice, 1);
        Queue::assertPushed(RecalculateAssetPurchaseValuationJob::class, 1);
        Queue::fake();

        $return->update(['status' => [FormStatus::RETURNED, FormStatus::PAID]]);
        Queue::assertNotPushed(RecalculateAssetPurchaseValuationJob::class);

        $return->update(['status' => [FormStatus::CANCELED]]);
        Queue::assertPushed(RecalculateAssetPurchaseValuationJob::class);
    }

    #[Test]
    public function a_fully_returned_receipt_line_cannot_be_linked_to_an_asset(): void {
        $receipt = $this->assetReceipt(2);
        $this->returnOf($receipt, 2);
        $asset = Asset::factory()->create(['status' => [FormStatus::DRAFT], 'item_id' => $this->variant->item_id]);

        $this->actingAs($this->user)
            ->withSession(['permissions' => [Asset::class => [0 => [[
                'model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true],
            ]]]]])
            ->putJson(route('assets.update', $asset), [
                'asset_name'               => 'Tautan baris habis',
                'asset_category'           => ['id' => $asset->asset_category_id],
                'asset_location'           => ['id' => $asset->asset_location_id],
                'item_id'                  => $asset->item_id,
                'purchase_receipt_item_id' => $this->rowOf($receipt)->id,
            ])
            ->assertJsonValidationErrors(['purchase_receipt_item_id' => __('asset/asset.purchase_item_fully_returned')]);
    }

    #[Test]
    public function canceling_a_receipt_cancels_a_draft_asset_moved_to_another_branch(): void {
        $receipt = $this->assetReceipt(2);
        $asset   = $this->onlyAsset($receipt);
        $asset->forceFill(['branch_id' => Branch::factory()->create()->id])->saveQuietly();

        $this->service->cancel($receipt->fresh());

        $this->assertTrue(Asset::withoutGlobalScope('branch')->findOrFail($asset->id)->isCanceled());
    }

    /** Unit yang dipulihkan menjadi aset baru sebanyak kekurangannya saja, bukan seluruh unit bersih. */
    #[Test]
    public function canceling_a_return_adds_only_the_missing_units_beside_a_submitted_asset(): void {
        $receipt = $this->assetReceipt(4);
        $return  = $this->returnOf($receipt, 2);
        $this->onlyAsset($receipt)->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();

        $this->service->cancel($return);

        $this->assertSame([[2, 'active'], [2, 'draft']], array_map(fn (array $row): array => \array_slice($row, 0, 2), $this->assetsOf($receipt)));
    }

    #[Test]
    public function a_draft_without_a_receipt_cannot_hold_more_than_the_units_left(): void {
        $invoice = $this->directAssetInvoice();
        $this->returnInvoice($invoice, 3);
        $asset   = Asset::query()->where('purchase_invoice_id', $invoice->id)->sole();
        $message = __('asset/asset.quantity_exceeds_invoice_units', ['max' => 1]);

        $this->assertSame($message, $this->quantityError(fn () => app(AssetService::class)->update($asset->fresh(), ['asset_quantity' => 4])));

        $asset->forceFill(['asset_quantity' => 4])->saveQuietly();
        $this->assertSame($message, $this->quantityError(fn () => app(AssetService::class)->submit($asset->fresh())));
    }

    private function quantityError(callable $action): ?string {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e->errors()['asset_quantity'][0] ?? null;
        }

        return null;
    }

    #[Test]
    public function a_fully_returned_invoice_line_cannot_be_linked_to_an_asset(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $invoice = $this->directAssetInvoice();
        $this->returnInvoice($invoice, 4);
        $asset = Asset::factory()->create(['status' => [FormStatus::DRAFT], 'item_id' => $this->variant->item_id]);

        $this->actingAs($this->user)
            ->withSession(['permissions' => [Asset::class => [0 => [[
                'model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true],
            ]]]]])
            ->putJson(route('assets.update', $asset), [
                'asset_name'               => 'Tautan faktur habis',
                'asset_category'           => ['id' => $asset->asset_category_id],
                'asset_location'           => ['id' => $asset->asset_location_id],
                'item_id'                  => $asset->item_id,
                'purchase_invoice_item_id' => $invoice->items()->sole()->id,
            ])
            ->assertJsonValidationErrors(['purchase_invoice_item_id' => __('asset/asset.purchase_item_fully_returned')]);
    }

    /** Retur pecahan tidak selalu mengurangi unit; membatalkan yang lebih dulu tidak boleh memulihkan berlebih. */
    #[Test]
    public function fractional_receipt_returns_canceled_oldest_first_never_exceed_the_net_units(): void {
        $receipt = $this->assetReceipt(3);
        $first   = $this->returnOf($receipt, 0.5);
        $second  = $this->returnOf($receipt, 0.5);
        $units   = fn (): int => (int) Asset::query()->where('purchase_receipt_item_id', $this->rowOf($receipt)->id)->alive()->sum('asset_quantity');
        $this->assertSame(2, $units());

        $this->service->cancel($first);
        $this->assertSame(2, $units());

        $this->service->cancel($second);
        $this->assertSame(3, $units());
    }

    #[Test]
    public function fractional_invoice_returns_canceled_oldest_first_never_exceed_the_line(): void {
        $invoice = $this->directAssetInvoice();
        $first   = $this->returnInvoice($invoice, 0.5);
        $second  = $this->returnInvoice($invoice, 0.5);
        $this->assertSame([[3, 'draft', 4500.0]], $this->directAssetsOf($invoice));

        app(PurchaseInvoiceService::class)->cancel($first);
        $this->assertSame([[3, 'draft', 5250.0]], $this->directAssetsOf($invoice));

        // Retur kedua tidak mengurangi aset mana pun: unit yang kembali menjadi aset draft baru (spec 2.4).
        app(PurchaseInvoiceService::class)->cancel($second);
        $this->assertSame([[3, 'draft', 4500.0], [1, 'draft', 1500.0]], $this->directAssetsOf($invoice));
    }

    #[Test]
    public function the_invoice_asset_job_locks_the_order_before_the_invoice_line(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $invoice = $this->directAssetInvoice();
        $line    = $invoice->items()->sole();

        $log = $this->recordRowLocks(fn () => app(CreateAssetFromPurchase::class)->handle(new FixedAssetItemApproved($invoice->fresh(), $line, $this->variant->item)));

        $this->assertLessThan($this->firstTouch($log, 'purchase_order_items', $this->poItem->id), $this->firstTouch($log, 'purchase_orders', $this->po->id));
        $this->assertLessThan($this->firstTouch($log, 'purchase_invoice_items', $line->id), $this->firstTouch($log, 'purchase_order_items', $this->poItem->id));
    }

    #[Test]
    public function a_job_after_a_full_return_creates_nothing_until_the_return_is_canceled(): void {
        Event::fake([FixedAssetItemApproved::class]);
        $invoice = $this->directAssetInvoice();
        $return  = $this->returnInvoice($invoice, 4);

        app(CreateAssetFromPurchase::class)->handle(new FixedAssetItemApproved($invoice->fresh(), $invoice->items()->sole(), $this->variant->item));
        $this->assertSame([], $this->directAssetsOf($invoice));

        app(PurchaseInvoiceService::class)->cancel($return);
        $this->assertSame([[4, 'draft', 6000.0]], $this->directAssetsOf($invoice));
    }

    #[Test]
    public function the_rounding_remainder_of_invoice_drafts_goes_to_one_asset(): void {
        Asset::initPermissions();
        $this->variant->item->update(['is_fixed_asset' => true]);
        $this->variant->update(['is_stock_item' => false]);
        // 7,5 unit x 1500 = 11250 dibagi 7 unit tidak habis: ada sisa pembulatan.
        $invoice = $this->approveInvoice(8, rate: 1500);
        $this->returnInvoice($invoice, 0.5);
        $category = AssetCategory::factory()->create();
        app(AssetService::class)->split(
            Asset::query()->where('purchase_invoice_id', $invoice->id)->sole(),
            array_fill(0, 7, ['quantity' => 1, 'asset_category_id' => $category->id, 'asset_location_id' => null]),
        );
        $line = $invoice->items()->sole();

        app(AssetPurchaseReturn::class)->revalueInvoiceDrafts($line);

        $values = Asset::query()->where('purchase_invoice_item_id', $line->id)->alive()->pluck('net_purchase_amount')->map(fn ($value) => (float) $value);
        $this->assertEqualsWithDelta(11250.0, $values->sum(), 0.001);
        $this->assertSame($values->all(), $values->map(fn (float $value) => round($value, 2))->all());
    }

    /** Spec 2.1: unit bersih dihitung sebagai unit aset (minimal 1 selama sisa lebih dari 0). */
    #[Test]
    public function a_partial_return_of_a_single_unit_keeps_its_submitted_asset(): void {
        $receipt = $this->assetReceipt(1);
        $this->onlyAsset($receipt)->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();

        $this->returnOf($receipt, 0.5);

        $this->assertSame(0.5, (float) $this->rowOf($receipt)->returned_quantity);
    }

    #[Test]
    public function returns_canceled_oldest_first_give_back_every_unit(): void {
        $receipt = $this->assetReceipt(4);
        $first   = $this->returnOf($receipt, 1);
        $second  = $this->returnOf($receipt, 3);
        $assets  = fn (): array => array_map(fn (array $row): array => \array_slice($row, 0, 2), $this->assetsOf($receipt));

        $this->service->cancel($first);
        $this->assertSame([[3, 'canceled'], [1, 'draft']], $assets());

        $this->service->cancel($second);
        $this->assertSame([[3, 'draft'], [1, 'draft']], $assets());
    }

    #[Test]
    public function an_invoice_return_unbills_the_last_receipt_first_and_keeps_the_units(): void {
        $first  = $this->assetReceipt(2);
        $second = $this->approveReceipt(2);
        DB::table('purchase_receipts')->where('id', $first->id)->update(['date' => now()->subWeek()]);
        $invoice = $this->approveInvoice(4, true, 1500);
        $this->assertSame([[2, 'draft', 3000.0]], $this->assetsOf($second));

        $return = $this->returnInvoice($invoice, 1);

        $this->assertSame([[2, 'draft', 3000.0]], $this->assetsOf($first));
        // 1 unit tertagih (1500) dan 1 unit taksiran pesanan (1000).
        $this->assertSame([[2, 'draft', 2500.0]], $this->assetsOf($second));
        $this->assertSame(3.0, (float) DB::table('asset_purchase_allocations')->sum('units'));

        app(PurchaseInvoiceService::class)->cancel($return);

        $this->assertSame([[2, 'draft', 3000.0]], $this->assetsOf($second));
        $this->assertSame(4.0, (float) DB::table('asset_purchase_allocations')->sum('units'));
    }

    #[Test]
    public function an_invoice_return_leaves_a_submitted_asset_unchanged(): void {
        $receipt = $this->assetReceipt(2);
        $invoice = $this->approveInvoice(2, true, 1500);
        $this->onlyAsset($receipt)->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();

        $this->returnInvoice($invoice, 1);

        $this->assertSame([[2, 'active', 3000.0]], $this->assetsOf($receipt));
    }

    #[Test]
    public function request_rejects_a_unit_of_another_item(): void {
        $item = ItemFactory::new()->create();
        $unit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $this->itemUnit->unit_id, 'conversion_factor' => 12, 'is_default' => true]);
        $data = ['purchase_order' => ['id' => $this->po->id], 'items' => [[
            'purchase_order_item_id' => $this->poItem->id,
            'quantity'               => 1,
            'unit'                   => ['id' => $unit->id],
        ]]];
        $validator = Validator::make($data, ['items.*.quantity' => ['nullable', 'numeric']]);
        $request   = PurchaseReceiptRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $request->withValidator($validator);
        $validator->passes();

        $this->assertArrayHasKey('items.0.unit.id', $validator->errors()->toArray());
    }

    private function issueOne(ItemVariant $variant): void {
        $stock = Stock::query()->where('item_variant_id', $variant->id)->where('warehouse_id', $this->warehouse->id)->firstOrFail();
        $queue = $stock->stock_queue;
        $queue[0]['quantity'] -= 1;
        $stock->update(['quantity' => $stock->quantity - 1, 'stock_queue' => $queue]);
    }

    #[Test]
    public function cancelling_a_partial_invoice_puts_every_stock_card_balance_back(): void {
        $this->approveReceipt(4);
        $this->approveReceipt(2);
        $balances = StockLedgerEntry::query()->where('item_id', $this->variant->id)->pluck('balance_stock_value', 'id');
        $invoice  = $this->approveInvoice(2, true, 1500);
        $this->approveReceipt(1);

        app(PurchaseInvoiceService::class)->cancel($invoice);

        foreach ($balances as $id => $balance) {
            $this->assertEqualsWithDelta((float) $balance, (float) StockLedgerEntry::query()->findOrFail($id)->balance_stock_value, 1e-6);
        }
        $last = StockLedgerEntry::query()->where('item_id', $this->variant->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(7 * 1000.0, (float) $last->balance_stock_value, 1e-6);
    }

    #[Test]
    public function an_invoice_approved_after_the_receipt_is_not_reused_by_the_next_receipt(): void {
        $this->approveReceipt(4);
        $invoice = $this->approveInvoice(4, true, 1500);

        $this->approveReceipt(2);

        $this->assertSame(4.0, (float) $invoice->items()->firstOrFail()->allocated_qty);
        $this->assertEqualsWithDelta(1000.0, $this->lastLayerRate(), 1e-6);
        $this->assertEqualsWithDelta(4 * 1500.0 + 2 * 1000.0, StockQueue::value($this->stock()->stock_queue), 1e-6);
    }

    #[Test]
    public function an_invoice_for_goods_already_valued_at_the_order_price_is_used_up(): void {
        $first = $this->approveInvoice(2, true, 1500);
        $this->approveReceipt(4);
        $second = $this->approveInvoice(2, true, 1100);

        $this->approveReceipt(1);

        $this->assertSame(2.0, (float) $first->items()->firstOrFail()->allocated_qty);
        $this->assertSame(2.0, (float) $second->items()->firstOrFail()->allocated_qty);
        $this->assertEqualsWithDelta(1000.0, $this->lastLayerRate(), 1e-6);
    }

    #[Test]
    public function the_unreceived_part_of_a_later_invoice_still_prices_the_next_receipt(): void {
        $this->approveReceipt(4);
        $invoice = $this->approveInvoice(6, true, 1500);
        $this->assertSame(4.0, (float) $invoice->items()->firstOrFail()->allocated_qty);

        $this->approveReceipt(2);
        $this->assertEqualsWithDelta(1500.0, $this->lastLayerRate(), 1e-6);

        app(PurchaseInvoiceService::class)->cancel($invoice);

        $last = StockLedgerEntry::query()->where('item_id', $this->variant->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(6 * 1000.0, (float) $last->balance_stock_value, 1e-6);
    }

    #[Test]
    public function sync_keeps_one_order_row_with_its_quantity_and_price(): void {
        $this->approveReceipt(10);
        $this->approveInvoice(6, true, 1500);
        $this->approveInvoice(4, true, 1000);

        app(PurchaseOrderService::class)->syncItems($this->po->fresh());

        $rows = PurchaseOrderItem::query()->where('purchase_order_id', $this->po->id)->get()
            ->map(fn (PurchaseOrderItem $row) => [$row->id, (float) $row->rate, (float) $row->quantity, (float) $row->received_quantity, (float) $row->billed_quantity])
            ->all();
        $this->assertSame([[$this->poItem->id, 1000.0, 10.0, 10.0, 10.0]], $rows);
        $this->allowInvoiceRead();
        $this->assertSame([$this->poItem->id => [1500.0]], app(PurchaseOrderService::class)->invoicePriceDifferences($this->po->fresh()));
    }

    #[Test]
    public function sync_leaves_the_warehouse_when_receipts_differ(): void {
        $other = WarehouseFactory::new()->create(['branch_id' => $this->branch->id]);
        $this->approveReceipt(4);
        $this->approveReceipt(2, ['target_warehouse_id' => $other->id]);

        app(PurchaseOrderService::class)->syncItems($this->po->fresh());

        $this->assertSame($this->warehouse->id, $this->poItem->fresh()->target_warehouse_id);
    }

    #[Test]
    public function sync_moves_the_outstanding_incomings_to_the_new_warehouse(): void {
        $other   = WarehouseFactory::new()->create(['branch_id' => $this->branch->id]);
        $receipt = $this->approveReceipt(4, ['target_warehouse_id' => $other->id]);
        $held    = fn (string $warehouseId): float => (float) (Stock::query()->where('item_variant_id', $this->variant->id)->where('warehouse_id', $warehouseId)->firstOrFail()->details['incomings'][$this->po->code] ?? 0);

        app(PurchaseOrderService::class)->syncItems($this->po->fresh());

        $this->assertSame($other->id, $this->poItem->fresh()->target_warehouse_id);
        $this->assertSame([0.0, 6.0], [$held($this->warehouse->id), $held($other->id)]);

        $this->service->cancel($receipt->fresh());

        $this->assertSame([0.0, 10.0], [$held($this->warehouse->id), $held($other->id)]);
    }

    #[Test]
    public function invoice_prices_follow_the_invoice_read_permission_and_branch(): void {
        $this->approveInvoice(4, true, 1500);
        $prices = function (): array {
            app()->forgetScopedInstances();

            return app(PurchaseOrderService::class)->invoicePriceDifferences($this->po->fresh());
        };
        $this->assertSame([], $prices(), 'Tanpa izin baca faktur.');

        $this->allowInvoiceRead(onlyCreator: true);
        DB::table('purchase_invoices')->update(['created_by_id' => User::factory()->create()->id]);
        $this->assertSame([], $prices(), 'Hanya faktur buatan sendiri.');

        $this->allowInvoiceRead();
        $this->assertSame([$this->poItem->id => [1500.0]], $prices(), 'Izin tanpa batas pembuat.');

        $this->useUnaffiliatedUser();
        $this->user->branches()->attach(Branch::create(['name' => 'Cabang Lain', 'code' => 'CL'])->id);
        $this->assertSame([], $prices(), 'Faktur di cabang yang bukan milik pengguna.');
    }

    #[Test]
    public function invoice_prices_are_mapped_per_order_row_with_one_fetch(): void {
        $second = PurchaseOrderItem::create([...$this->poItem->only(['purchase_order_id', 'item_id', 'item_unit_id', 'target_warehouse_id']), 'quantity' => 5, 'rate' => 1000]);
        foreach ([[$this->poItem->id, 1500], [$second->id, 1200]] as [$rowId, $rate]) {
            $this->approveInvoice(1, false, $rate, ['purchase_order_item_id' => $rowId])->forceFill(['status' => [FormStatus::UNPAID]])->save();
        }
        $this->allowInvoiceRead();
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries += (int) str_contains($query->sql, 'from "purchase_invoice_items"');
        });

        $prices = app(PurchaseOrderService::class)->invoicePriceDifferences($this->po->fresh());

        $this->assertEquals([$this->poItem->id => [1500.0], $second->id => [1200.0]], $prices);
        $this->assertSame(2, $queries, 'Baris dan retur, berapa pun jumlah baris pesanan.');
    }

    private function allowInvoiceRead(bool $onlyCreator = false): void {
        session(['permissions' => [PurchaseInvoice::class => [0 => [['only_creator' => $onlyCreator, 'permissions' => ['read' => true]]]]]]);
    }

    #[Test]
    public function amending_a_canceled_invoice_starts_with_nothing_allocated(): void {
        $this->approveReceipt(4);
        $invoice = $this->approveInvoice(4);
        $this->assertSame(4.0, (float) $invoice->items()->firstOrFail()->allocated_qty);
        app(PurchaseInvoiceService::class)->cancel($invoice);

        $invoice->fresh()->amend();

        $amended = PurchaseInvoice::query()->where('amended_from_id', $invoice->id)->firstOrFail();
        $this->assertSame(0.0, (float) $amended->items()->firstOrFail()->allocated_qty);
    }

    #[Test]
    public function mark_done_compares_only_documents_in_effect(): void {
        $this->approveReceipt(10);
        $this->approveInvoice(4);
        $pending = $this->approveInvoice(6, false);
        $pending->forceFill(['status' => [FormStatus::NEED_APPROVAL]])->save();
        // Dokumen menunggu persetujuan menolak Tandai Selesai lebih dulu (30 Desember 2026).
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()));
        $pending->forceFill(['status' => [FormStatus::CANCELED]])->save();
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()), 'mismatches');

        $this->approveInvoice(6);
        app(PurchaseInvoiceService::class)->cancel($this->approveInvoice(1));

        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();

        app(PurchaseOrderService::class)->markDone($this->po->fresh());

        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);

        // Status hasil sinkron tidak tertimpa status lama: tanda kelebihan basi ikut hilang.
        $this->po->forceFill(['status' => [FormStatus::SUBMITTED, FormStatus::OVER_RECEIVED, FormStatus::OVER_BILLED]])->saveQuietly();
        app(PurchaseOrderService::class)->markDone($this->po->fresh());

        $this->assertNotContains(FormStatus::OVER_RECEIVED, $this->po->fresh()->status);
        $this->assertNotContains(FormStatus::OVER_BILLED, $this->po->fresh()->status);
    }

    /** Keputusan pemilik produk 30 Desember 2026: pesanan "Selesai" menolak dokumen baru, retur tetap boleh. */
    #[Test]
    public function completed_order_rejects_new_receipts_and_invoices_but_allows_returns(): void {
        $receipt = $this->approveReceipt(4);
        $this->approveInvoice(4);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();
        app(PurchaseOrderService::class)->markDone($this->po->fresh());
        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);

        $this->assertRejected(fn () => $this->approveReceipt(6));
        $this->assertRejected(fn () => $this->approveInvoice(6));
        $this->assertSame(4.0, $this->receivedQuantity());

        $this->approveReceipt(1, ['return_against_item_id' => $this->rowOf($receipt)->id], returnAgainst: $receipt);
        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);

        app(PurchaseOrderService::class)->reopen($this->po->fresh());
        $status = $this->po->fresh()->status;
        $this->assertNotContains(FormStatus::COMPLETED, $status);
        $this->assertContains(FormStatus::PARTIALLY_RECEIVED, $status);
        $this->assertContains(FormStatus::PARTIALLY_BILLED, $status);
        $this->assertDatabaseHas('model_connections', ['model_id' => $this->po->id, 'reference_type' => 'reopen']);
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->reopen($this->po->fresh()));
        $this->approveReceipt(1);
    }

    #[Test]
    public function mark_done_is_rejected_while_goods_outside_the_order_differ_from_their_invoice(): void {
        $receipt = $this->approveReceipt(4);
        $this->approveInvoice(4);
        $extra    = ItemVariantFactory::new()->create(['item_id' => ItemFactory::new()->create(['is_fixed_asset' => false])->id, 'is_stock_item' => true]);
        $rowData  = ['item_id' => $extra->id, 'item_unit_id' => $this->itemUnit->id, 'quantity' => 2, 'target_warehouse_id' => $this->warehouse->id];
        $markDone = fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh());
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();

        // Difaktur, belum diterima.
        $invoice = $this->approveInvoice(2, false, itemAttributes: ['purchase_order_item_id' => null, 'item_id' => $extra->id]);
        $invoice->forceFill(['status' => [FormStatus::UNPAID]])->save();
        $this->assertRejected($markDone, 'mismatches');

        // Diterima lalu diretur: tetap difaktur tetapi barangnya tidak ada.
        $row    = PurchaseReceiptItem::create(['purchase_receipt_id' => $receipt->id, ...$rowData]);
        $return = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code' => 'PR-RET', 'date' => now(), 'purchase_order_id' => $this->po->id, 'created_by_id' => $this->user->id, 'return_against_id' => $receipt->id,
        ]));
        $return->forceFill(['status' => [FormStatus::RETURNED]])->saveQuietly();
        PurchaseReceiptItem::create(['purchase_receipt_id' => $return->id, 'return_against_item_id' => $row->id, ...$rowData]);
        $this->assertRejected($markDone, 'mismatches');

        // Diterima, belum difaktur.
        $return->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $invoice->forceFill(['status' => [FormStatus::CANCELED]])->save();
        $this->assertRejected($markDone, 'mismatches');

        $invoice->forceFill(['status' => [FormStatus::UNPAID]])->save();
        $markDone();
        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);
    }

    /** Non-stok di luar PO: faktur tanpa penerimaan tidak menahan; penerimaan tanpa faktur menahan. */
    #[Test]
    public function mark_done_requires_an_invoice_but_no_receipt_for_non_stock_goods_outside_the_order(): void {
        $receipt = $this->approveReceipt(4);
        $this->approveInvoice(4);
        $service = ItemVariantFactory::new()->create(['item_id' => ItemFactory::new()->create(['is_fixed_asset' => false])->id, 'is_stock_item' => false]);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();

        // Tanpa ModelConnection: penerimaan dikenali dari header.
        $other = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code' => 'PR-HDR', 'date' => now(), 'purchase_order_id' => $this->po->id, 'created_by_id' => $this->user->id,
        ]));
        $other->forceFill(['status' => $receipt->status])->saveQuietly();
        $row = PurchaseReceiptItem::create([
            'purchase_receipt_id' => $other->id, 'item_id' => $service->id, 'item_unit_id' => $this->itemUnit->id, 'quantity' => 1, 'target_warehouse_id' => $this->warehouse->id,
        ]);
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()), 'mismatches');

        $row->delete();
        $invoice = $this->approveInvoice(2, false, itemAttributes: ['purchase_order_item_id' => null, 'item_id' => $service->id]);
        $invoice->forceFill(['status' => [FormStatus::UNPAID]])->save();
        app(PurchaseOrderService::class)->markDone($this->po->fresh());

        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);

        // Aset tetap diperlakukan seperti barang stok: difaktur tanpa diterima menahan.
        $service->item->update(['is_fixed_asset' => true]);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()), 'mismatches');

        // Diterima melebihi difaktur juga menahan; sama banyak lolos, juga bila Item induknya sudah dihapus.
        $asset = PurchaseReceiptItem::create([
            'purchase_receipt_id' => $other->id, 'item_id' => $service->id, 'item_unit_id' => $this->itemUnit->id, 'quantity' => 3, 'target_warehouse_id' => $this->warehouse->id,
        ]);
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()), 'mismatches');

        $asset->update(['quantity' => 2]);
        DB::table('items')->where('id', $service->item_id)->update(['deleted_at' => now()]);
        app(PurchaseOrderService::class)->markDone($this->po->fresh());

        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);
    }

    #[Test]
    public function mark_done_is_rejected_for_an_order_that_is_not_in_effect_and_keeps_submitted_at(): void {
        DB::table('purchase_orders')->where('id', $this->po->id)->update(['submitted_at' => '2026-01-02 03:04:05']);

        foreach ([FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED] as $status) {
            $this->po->fresh()->forceFill(['status' => [$status]])->save();
            $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()));
        }

        $this->assertSame('2026-01-02 03:04:05', $this->po->fresh()->submitted_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseMissing('model_connections', ['model_id' => $this->po->id, 'reference_type' => 'mark_done']);
    }

    #[Test]
    public function mark_done_mismatch_names_the_item_even_when_it_is_deleted(): void {
        $this->approveReceipt(4);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();
        DB::table('item_variants')->where('id', $this->variant->id)->update(['deleted_at' => now()]);

        try {
            app(PurchaseOrderService::class)->markDone($this->po->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $exception) {
            $name = json_decode($exception->errors()['mismatches'][0], true)[0]['item_name'];
            $this->assertSame("{$this->variant->code} - {$this->variant->item_name}", $name);
        }
    }

    #[Test]
    public function mark_done_names_a_draft_receipt_but_ignores_a_draft_return(): void {
        $receipt = $this->approveReceipt(4);
        $this->approveInvoice(4);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();
        $draft = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code' => 'PR-OPEN', 'date' => now(), 'purchase_order_id' => $this->po->id, 'created_by_id' => $this->user->id,
        ]));
        $draft->forceFill(['status' => [FormStatus::DRAFT]])->saveQuietly();

        try {
            app(PurchaseOrderService::class)->markDone($this->po->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('PR-OPEN', $exception->errors()['status'][0]);
        }

        $draft->forceFill(['return_against_id' => $receipt->id])->saveQuietly();
        app(PurchaseOrderService::class)->markDone($this->po->fresh());
        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);
    }

    #[Test]
    public function mark_done_counts_replacement_goods_for_the_replaced_order_line(): void {
        $receipt = $this->approveReceipt(6);
        $extra   = ItemVariantFactory::new()->create(['item_id' => ItemFactory::new()->create(['is_fixed_asset' => false])->id, 'is_stock_item' => true]);
        PurchaseReceiptItem::create([
            'purchase_receipt_id'             => $receipt->id,
            'item_id'                         => $extra->id,
            'item_unit_id'                    => $this->itemUnit->id,
            'quantity'                        => 4,
            'replaces_purchase_order_item_id' => $this->poItem->id,
            'replaced_quantity'               => 4,
            'target_warehouse_id'             => $this->warehouse->id,
        ]);
        $this->approveInvoice(6);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();
        // Faktur 6 belum menagih 4 barang pengganti.
        $this->assertRejected(fn () => app(PurchaseOrderService::class)->markDone($this->po->fresh()), 'mismatches');

        $this->approveInvoice(4);
        app(PurchaseOrderService::class)->markDone($this->po->fresh());

        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);
    }

    #[Test]
    public function mark_done_completes_an_over_received_and_over_billed_order(): void {
        // Toleransi kosong = 0: tanpa ini penerimaan 12 dari 10 ditolak.
        PurchaseSetting::current()->update(['over_receipt_tolerance_percent' => 20]);
        $this->approveReceipt(12);
        $this->approveInvoice(12);
        $this->po->forceFill(['status' => [FormStatus::OVER_RECEIVED, FormStatus::OVER_BILLED]])->saveQuietly();

        app(PurchaseOrderService::class)->markDone($this->po->fresh());

        $this->assertContains(FormStatus::COMPLETED, $this->po->fresh()->status);
    }

    #[Test]
    public function partial_receipts_in_a_smaller_unit_leave_nothing_unreceived(): void {
        // PO 1 lusin diterima tiga kali 4 pcs: 0,333333 x 3 dirapatkan ke 1.
        $this->poItem->update(['quantity' => 1, 'conversion_factor' => 12]);

        foreach (range(1, 3) as $ignored) {
            $this->approveReceipt(4);
        }

        $this->assertSame(1.0, (float) $this->poItem->fresh()->received_quantity);
        $this->assertSame(0.0, (float) $this->poItem->fresh()->unreceived_quantity);
    }

    /** Harga pesanan 100, faktur 120, terima 10, keluar 3; `$alur` 2 = faktur disetujui sebelum penerimaan. */
    private function issuedAtInvoicePrice(int $alur): array {
        $this->poItem->update(['rate' => 100]);
        $invoice = $alur === 2 ? $this->approveInvoice(10, true, 120) : null;
        $this->approveReceipt(10);
        $invoice ??= $this->approveInvoice(10, true, 120);

        return [$invoice, $this->deliver(3)];
    }

    private function deliver(float $quantity, ?Warehouse $from = null): DeliveryNote {
        $order  = InternalOrder::create(['code' => 'IO-' . Str::random(5), 'date' => now(), 'created_by_id' => $this->user->id]);
        $source = InternalOrderItem::create(['internal_order_id' => $order->id, 'item_id' => $this->variant->id, 'quantity' => $quantity]);

        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert(['id' => $permissionId, 'module' => 'inventory', 'name' => 'dn_' . Str::random(6), 'model' => DeliveryNote::class, 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::ulid();
        DB::table('delivery_notes')->insert([
            'id'              => $id, 'code' => 'DN-' . Str::random(5), 'created_by_id' => $this->user->id, 'delivery_date' => now(),
            'reference_to_id' => $permissionId, 'referenceable_type' => InternalOrder::class, 'referenceable_id' => $order->id,
            'created_at'      => now(), 'updated_at' => now(),
        ]);
        DB::table('delivery_note_items')->insert([
            'id'                  => (string) Str::ulid(), 'delivery_note_id' => $id, 'item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnit->id,
            'source_warehouse_id' => ($from ?? $this->warehouse)->id, 'referenceable_type' => InternalOrderItem::class, 'referenceable_id' => $source->id,
            'quantity'            => $quantity, 'conversion_factor' => 1, 'valuation_rates' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $note = DeliveryNote::withoutEvents(fn () => DeliveryNote::findOrFail($id));
        app(DeliveryNoteService::class)->onApproved($note);

        return $note->fresh();
    }

    /** Retur `$quantity` unit dari DN `$origin`. */
    private function giveBack(DeliveryNote $origin, float $quantity, ?Warehouse $into = null): DeliveryNote {
        $line = DeliveryNoteItem::query()->where('delivery_note_id', $origin->id)->firstOrFail();
        $id   = (string) Str::ulid();
        DB::table('delivery_notes')->insert([
            'id'              => $id, 'code' => 'DNR-' . Str::random(5), 'created_by_id' => $this->user->id, 'delivery_date' => now(), 'return_against_id' => $origin->id,
            'reference_to_id' => $origin->reference_to_id, 'referenceable_type' => $origin->referenceable_type, 'referenceable_id' => $origin->referenceable_id,
            'created_at'      => now(), 'updated_at' => now(),
        ]);
        DB::table('delivery_note_items')->insert([
            'id'                     => (string) Str::ulid(), 'delivery_note_id' => $id, 'item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnit->id,
            'source_warehouse_id'    => ($into ?? $this->warehouse)->id, 'referenceable_type' => $line->referenceable_type, 'referenceable_id' => $line->referenceable_id,
            'return_against_item_id' => $line->id, 'quantity' => $quantity, 'conversion_factor' => 1, 'valuation_rates' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $note = DeliveryNote::withoutEvents(fn () => DeliveryNote::findOrFail($id));
        app(DeliveryNoteService::class)->onApproved($note);

        return $note->fresh();
    }

    private function cancelNote(DeliveryNote $note): void {
        app(DeliveryNoteService::class)->cancel($note->fresh());
    }

    private function cancelInvoice(PurchaseInvoice $invoice): void {
        app(PurchaseInvoiceService::class)->cancel($invoice->fresh());
    }

    private function balance(Account $account): float {
        $lines = GeneralLedger::query()->where('account_id', $account->id)->get();

        return round((float) ($lines->sum('debit') - $lines->sum('credit')), 2);
    }

    /** @return array{0: float, 1: float, 2: float} [unit bernilai, nilai kartu stok bernilai, unit belum dinilai] */
    private function card(): array {
        $queue  = collect($this->stock()->stock_queue);
        $valued = $queue->filter(fn (array $layer): bool => (bool) ($layer['is_valuated'] ?? true));

        return [
            (float) $valued->sum('quantity'),
            (float) $valued->sum(fn (array $layer): float => $layer['rate'] * $layer['quantity']),
            (float) $queue->sum('quantity') - (float) $valued->sum('quantity'),
        ];
    }

    private function assertLedger(float $stock, float $cogs, array $card): void {
        $this->assertSame([$stock, $cogs], [$this->balance($this->stockAccount), $this->balance($this->cogs)], 'GL [persediaan, HPP]');
        $this->assertEquals($card, $this->card(), 'kartu stok [unit bernilai, nilai, unit belum dinilai]');
    }

    #[Test]
    public function alur2_gives_the_same_result_in_both_cancel_orders(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(2);
        $this->cancelNote($note);
        $this->cancelInvoice($invoice);
        $this->assertLedger(1000.0, 0.0, [10.0, 1000.0, 0.0]);
    }

    #[Test]
    public function alur2_invoice_cancelled_first_then_the_delivery(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(2);
        $this->cancelInvoice($invoice);
        $this->assertLedger(700.0, 300.0, [7.0, 700.0, 0.0]);
        $this->cancelNote($note);
        $this->assertLedger(1000.0, 0.0, [10.0, 1000.0, 0.0]);
    }

    #[Test]
    public function alur1_delivery_cancelled_first(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $this->cancelNote($note);
        $this->cancelInvoice($invoice);
        $this->assertLedger(0.0, 0.0, [0.0, 0.0, 10.0]);
    }

    #[Test]
    public function alur1_invoice_cancelled_first_then_the_delivery(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $this->cancelInvoice($invoice);
        $this->assertLedger(0.0, 300.0, [0.0, 0.0, 7.0]);
        $this->cancelNote($note);
        // 3 unit yang kembali tercatat pada harga pesanan (lawan SRNB), 7 unit tetap menunggu faktur.
        $this->assertLedger(300.0, 0.0, [3.0, 300.0, 7.0]);

        // Penerimaan dibatalkan paling akhir: semua akun nol.
        $this->service->cancel(PurchaseReceipt::query()->firstOrFail());
        $this->assertSame([0.0, 0.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs), $this->balance($this->srnb)]);
    }

    #[Test]
    public function alur1_delivery_cancelled_after_a_replacement_invoice(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $this->cancelInvoice($invoice);
        $this->approveInvoice(10, true, 120);
        $this->cancelNote($note);
        $this->assertSame([1140.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([10.0, 1140.0, 0.0], $this->card());
        // Batas yang diterima (spec purchase-dual-flow): selisih 3 unit x 20 tertinggal di SRNB.
        $this->assertSame([60.0, -1200.0], [$this->balance($this->srnb), $this->balance($this->payable)]);
    }

    #[Test]
    public function a_delivery_made_under_the_replacement_invoice_needs_no_correction(): void {
        $this->poItem->update(['rate' => 100]);
        $this->approveReceipt(10);
        $this->cancelInvoice($this->approveInvoice(10, true, 150));
        $this->approveInvoice(10, true, 120);
        $this->cancelNote($this->deliver(3));
        $this->assertLedger(1200.0, 0.0, [10.0, 1200.0, 0.0]);
    }

    #[Test]
    public function a_pending_layer_put_back_by_a_cancellation_is_not_counted_as_invoiced_stock(): void {
        $this->poItem->update(['rate' => 100]);
        $this->approveReceipt(10);
        $first   = $this->deliver(4);
        $invoice = $this->approveInvoice(10, true, 120);
        $this->deliver(3);
        $this->cancelNote($first);
        $this->cancelInvoice($invoice);
        $this->assertSame([0.0, 300.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([0.0, 0.0, 7.0], $this->card());
    }

    #[Test]
    public function a_delivery_made_after_the_invoice_was_cancelled_has_no_correction_to_take_back(): void {
        $this->poItem->update(['rate' => 100]);
        $invoice = $this->approveInvoice(10, true, 120);
        $this->approveReceipt(10);
        // Porsi yang dipindah gudang tetap pada harga faktur; transfer yang batal membawanya kembali.
        $entry = StockEntry::create(['code' => 'SE-' . Str::random(6), 'date' => now()->toDateString(), 'type' => 'item_transfer', 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id]);
        $entry->items()->create(['item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnit->id, 'conversion_factor' => 1, 'quantity' => 3, 'source_warehouse_id' => $this->warehouse->id, 'target_warehouse_id' => WarehouseFactory::new()->create()->id]);
        app(StockEntryService::class)->onApproved($entry->fresh());
        $this->cancelInvoice($invoice);
        app(StockEntryService::class)->cancel($entry->fresh());
        $this->assertLedger(1060.0, 0.0, [10.0, 1060.0, 0.0]);

        $this->cancelNote($this->deliver(3));

        $this->assertLedger(1060.0, 0.0, [10.0, 1060.0, 0.0]);
    }

    #[Test]
    public function a_return_after_the_invoice_was_cancelled_takes_its_share_of_the_correction_back(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(2);
        $this->cancelInvoice($invoice);

        $return = $this->giveBack($note, 1);
        $this->assertLedger(800.0, 200.0, [8.0, 800.0, 0.0]);

        $this->cancelNote($return);
        $this->assertLedger(700.0, 300.0, [7.0, 700.0, 0.0]);

        $this->giveBack($note, 3);
        $this->assertLedger(1000.0, 0.0, [10.0, 1000.0, 0.0]);
    }

    #[Test]
    public function alur1_return_after_the_invoice_was_cancelled(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $this->cancelInvoice($invoice);

        $return = $this->giveBack($note, 3);
        $this->assertLedger(300.0, 0.0, [3.0, 300.0, 7.0]);

        $this->cancelNote($return);
        $this->assertLedger(0.0, 300.0, [0.0, 0.0, 7.0]);
    }

    #[Test]
    public function invoice_approval_and_cancellation_lock_order_and_receipt_rows_before_stock(): void {
        $this->approveReceipt(4);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        // SQLite tidak menulis "for update": urutan kueri berkuncinya (`order by "id"`) yang diperiksa.
        $first = function (string $table, string $order = 'id') use (&$queries): int {
            $found = array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, "from \"{$table}\"") && str_contains($sql, "order by \"{$order}\""));
            $this->assertNotEmpty($found, $table);

            return array_key_first($found);
        };

        $invoice = $this->approveInvoice(4);
        $this->assertLessThan($first('purchase_receipt_items'), $first('purchase_order_items'));
        $this->assertLessThan($first('stocks'), $first('purchase_receipt_items'));
        $this->assertLessThan($first('stock_ledger_entries', 'transaction_date'), $first('stocks'));

        $queries = [];
        $this->cancelInvoice($invoice);
        $this->assertLessThan($first('stocks'), $first('purchase_order_items'));
        $this->assertLessThan($first('stocks'), $first('purchase_receipt_items'));
    }

    #[Test]
    public function alur2_return_approved_before_the_invoice_was_cancelled_can_still_be_cancelled(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(2);
        $return           = $this->giveBack($note, 1);
        $this->cancelInvoice($invoice);
        $this->cancelNote($return);
        // Sama dengan urutan batal retur dulu baru batal faktur: 3 unit keluar pada harga pesanan.
        $this->assertLedger(700.0, 300.0, [7.0, 700.0, 0.0]);
        $this->cancelNote($note);
        $this->assertLedger(1000.0, 0.0, [10.0, 1000.0, 0.0]);
    }

    #[Test]
    public function alur1_return_approved_before_the_invoice_was_cancelled_can_still_be_cancelled(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $return           = $this->giveBack($note, 1);
        $this->cancelInvoice($invoice);
        $this->cancelNote($return);
        $this->assertLedger(0.0, 300.0, [0.0, 0.0, 7.0]);
        // Sama dengan urutan batal retur dulu: SRNB 3 unit keluar, dan faktur pengganti hanya menilai 7 unit sisanya.
        $this->assertSame(-300.0, $this->balance($this->srnb));
        $this->assertEqualsWithDelta(7.0, (float) StockLedgerEntry::query()->where('referenceable_type', PurchaseReceipt::class)->where('is_valuated', false)->sum('quantity_change'), 1e-6);
        $this->cancelNote($note);
        $this->assertLedger(300.0, 0.0, [3.0, 300.0, 7.0]);
    }

    #[Test]
    public function alur1_return_cancel_waits_for_the_replacement_invoice_to_be_cancelled(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $return           = $this->giveBack($note, 1);
        $this->cancelInvoice($invoice);
        $replacement = $this->approveInvoice(10, true, 120);
        $before      = [$this->balance($this->stockAccount), $this->balance($this->cogs), $this->card()];

        $this->assertRejected(fn () => $this->cancelNote($return));
        $this->assertSame($before, [$this->balance($this->stockAccount), $this->balance($this->cogs), $this->card()]);

        $this->cancelInvoice($replacement);
        $this->cancelNote($return);
        $this->assertLedger(0.0, 300.0, [0.0, 0.0, 7.0]);
        $this->cancelNote($note);
        $this->assertLedger(300.0, 0.0, [3.0, 300.0, 7.0]);
    }

    /** Terima 3, keluar 3, retur 3, faktur batal, retur batal: kartu stok belum dinilai habis (kuantitas 0). */
    private function everythingIssuedAgainAfterTheInvoiceWasCancelled(): DeliveryNote {
        $this->poItem->update(['rate' => 100]);
        $this->approveReceipt(3);
        $invoice = $this->approveInvoice(3, true, 120);
        $note    = $this->deliver(3);
        $return  = $this->giveBack($note, 3);
        $this->cancelInvoice($invoice);
        $this->cancelNote($return);
        $this->assertLedger(0.0, 300.0, [0.0, 0.0, 0.0]);

        return $note;
    }

    #[Test]
    public function a_replacement_invoice_values_nothing_once_everything_was_issued_again(): void {
        $this->everythingIssuedAgainAfterTheInvoiceWasCancelled();
        $this->approveInvoice(3, true, 120);
        $this->assertLedger(0.0, 300.0, [0.0, 0.0, 0.0]);
    }

    #[Test]
    public function cancelling_the_delivery_and_receipt_after_a_full_return_cancellation_leaves_nothing(): void {
        $this->cancelNote($this->everythingIssuedAgainAfterTheInvoiceWasCancelled());
        $this->service->cancel(PurchaseReceipt::query()->firstOrFail());
        $this->assertSame([0.0, 0.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs), $this->balance($this->srnb)]);
    }

    /** @return array{0: float, 1: float} [nilai kartu stok bernilai, unit belum dinilai] di semua gudang */
    private function allCards(): array {
        $queue = Stock::query()->where('item_variant_id', $this->variant->id)->get()->flatMap(fn (Stock $stock): array => (array) $stock->stock_queue);

        return [
            (float) $queue->filter(fn (array $layer): bool => (bool) ($layer['is_valuated'] ?? true))->sum(fn (array $layer): float => $layer['rate'] * $layer['quantity']),
            (float) $queue->reject(fn (array $layer): bool => (bool) ($layer['is_valuated'] ?? true))->sum('quantity'),
        ];
    }

    /** Saldo kartu stok terakhir tiap gudang harus sama dengan nilai antreannya. */
    private function assertCardBalances(): void {
        foreach (Stock::query()->where('item_variant_id', $this->variant->id)->get() as $stock) {
            $last = StockLedgerEntry::query()->where('item_id', $this->variant->id)->where('warehouse_id', $stock->warehouse_id)->latest('id')->firstOrFail();
            $this->assertEqualsWithDelta(StockQueue::value((array) $stock->stock_queue), (float) $last->balance_stock_value, 1e-6, 'saldo kartu stok');
        }
    }

    #[Test]
    public function transferred_units_keep_the_invoice_price_and_need_no_correction(): void {
        $this->poItem->update(['rate' => 100]);
        $invoice = $this->approveInvoice(10, true, 120);
        $this->approveReceipt(10);
        $other = WarehouseFactory::new()->create();
        $entry = StockEntry::create(['code' => 'SE-' . Str::random(6), 'date' => now()->toDateString(), 'type' => 'item_transfer', 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id]);
        $entry->items()->create(['item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnit->id, 'conversion_factor' => 1, 'quantity' => 3, 'source_warehouse_id' => $this->warehouse->id, 'target_warehouse_id' => $other->id]);
        app(StockEntryService::class)->onApproved($entry->fresh());
        $note = $this->deliver(2, $other);

        $this->cancelInvoice($invoice);
        // 3 unit dipindah (2 lalu keluar) tetap 120: stok 700 + 120, HPP 240.
        $this->assertSame([820.0, 240.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);

        $this->cancelNote($note);
        $this->assertSame([1060.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([1060.0, 0.0], $this->allCards());
    }

    #[Test]
    public function invoice_cancellation_rereads_its_traces_under_the_stock_lock(): void {
        $invoice = $this->approveInvoice(4);
        $this->approveReceipt(4);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->cancelInvoice($invoice);

        $stock  = array_key_first(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "stocks"')));
        $traces = array_keys(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select * from "stock_return_applications" where "return_type" = ? and "return_id" = ?')));
        $this->assertCount(2, $traces);
        $this->assertLessThan($traces[1], $stock);
    }

    #[Test]
    public function receipt_cancellation_locks_order_rows_before_stock(): void {
        $receipt = $this->approveReceipt(4);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->service->cancel($receipt);

        $orderRows = array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "purchase_order_items"') && str_contains($sql, 'order by "id"')));
        $stocks    = array_key_first(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "stocks"')));
        $this->assertNotNull($orderRows);
        $this->assertLessThan($stocks, $orderRows);
    }

    #[Test]
    public function units_returned_to_another_warehouse_count_as_stock_when_the_invoice_is_cancelled(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(2);
        $other            = WarehouseFactory::new()->create();
        $this->giveBack($note, 3, $other);

        $this->cancelInvoice($invoice);

        $this->assertSame([1000.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([1000.0, 0.0], $this->allCards());
        $this->assertCardBalances();
        $row = StockLedgerEntry::query()->where('warehouse_id', $other->id)->where('quantity_change', 0)->sole();
        $this->assertEqualsWithDelta(-60.0, (float) $row->change_in_stock_value, 1e-6);
        $this->assertEqualsWithDelta(100.0, (float) $row->valuation_rate, 1e-6);
    }

    #[Test]
    public function alur1_units_returned_to_another_warehouse_are_pending_again_and_valued_by_the_replacement(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $other            = WarehouseFactory::new()->create();
        $this->giveBack($note, 3, $other);

        $this->cancelInvoice($invoice);
        $this->assertSame([0.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([0.0, 10.0], $this->allCards());
        $this->assertCardBalances();

        $this->approveInvoice(10, true, 120);
        $this->assertSame([1200.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([1200.0, 0.0], $this->allCards());
        $this->assertCardBalances();
    }

    #[Test]
    public function a_delivery_from_the_other_warehouse_takes_its_price_correction_back(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(2);
        $other            = WarehouseFactory::new()->create();
        $this->giveBack($note, 3, $other);
        $second = $this->deliver(2, $other);
        $this->cancelInvoice($invoice);
        $this->assertSame([800.0, 200.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);

        $this->cancelNote($second);

        $this->assertSame([1000.0, 0.0], [$this->balance($this->stockAccount), $this->balance($this->cogs)]);
        $this->assertSame([1000.0, 0.0], $this->allCards());
    }

    #[Test]
    public function receipt_approval_locks_order_rows_before_stock(): void {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->approveReceipt(4);

        $orderRows = array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "purchase_order_items"') && str_contains($sql, 'order by "id"')));
        $stocks    = array_key_first(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "stocks"')));
        $this->assertNotNull($orderRows);
        $this->assertLessThan($stocks, $orderRows);
    }

    /** @return list<float> saldo kartu stok baris penerimaan, pengiriman, dan (sesudah faktur batal) porsi yang sudah keluar */
    private function cardBalances(): array {
        return StockLedgerEntry::query()->where('item_id', $this->variant->id)->orderBy('id')->pluck('balance_stock_value')->map(fn ($value): float => round((float) $value, 2))->all();
    }

    #[Test]
    public function stock_card_balances_follow_every_replacement_invoice(): void {
        [$invoice] = $this->issuedAtInvoicePrice(1);
        $this->assertSame([1200.0, 840.0], $this->cardBalances());

        $this->cancelInvoice($invoice);
        $this->assertSame([1060.0, 700.0, 1060.0], $this->cardBalances());

        $second = $this->approveInvoice(10, true, 130);
        $this->assertSame([1270.0, 910.0, 1270.0], $this->cardBalances());

        $this->cancelInvoice($second);
        $this->assertSame([1060.0, 700.0, 1060.0], $this->cardBalances());

        $this->approveInvoice(10, true, 120);
        $this->assertSame([1200.0, 840.0, 1200.0], $this->cardBalances());
        $this->assertEqualsWithDelta(840.0, StockQueue::value($this->stock()->stock_queue), 1e-6);
    }

    #[Test]
    public function stock_card_balances_count_every_queue_entry_of_a_returned_unit(): void {
        [$invoice, $note] = $this->issuedAtInvoicePrice(1);
        $this->giveBack($note, 1);
        $this->assertSame([1200.0, 840.0, 960.0], $this->cardBalances());

        $this->cancelInvoice($invoice);
        $this->assertSame([1040.0, 700.0, 800.0, 1040.0], $this->cardBalances());

        $this->approveInvoice(10, true, 130);
        $this->assertSame([1280.0, 910.0, 1040.0, 1280.0], $this->cardBalances());
        $this->assertEqualsWithDelta(1040.0, StockQueue::value($this->stock()->stock_queue), 1e-6);
    }

    #[Test]
    public function stock_card_balances_follow_a_replacement_of_a_partial_invoice(): void {
        $this->poItem->update(['rate' => 100]);
        $this->approveReceipt(10);
        $this->deliver(2);
        $invoice = $this->approveInvoice(4, true, 120);
        $this->deliver(3);
        $this->cancelInvoice($invoice);
        $first = fn (): float => (float) StockLedgerEntry::query()->where('referenceable_type', DeliveryNote::class)->orderBy('id')->firstOrFail()->balance_stock_value;
        $this->assertEqualsWithDelta(860.0, $first(), 1e-6);

        $this->approveInvoice(10, true, 130);

        // 3 unit sudah keluar pada 120, 5 unit dinilai 130.
        $this->assertEqualsWithDelta(1010.0, $first(), 1e-6);
    }

    #[Test]
    public function a_cancelled_stock_issue_takes_its_price_correction_back(): void {
        $this->poItem->update(['rate' => 100]);
        $invoice = $this->approveInvoice(10, true, 120);
        $this->approveReceipt(10);
        $entry = StockEntry::create(['code' => 'SE-' . Str::random(6), 'date' => now()->toDateString(), 'type' => 'item_issue', 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id, 'difference_account_id' => $this->cogs->id]);
        $entry->items()->create(['item_id' => $this->variant->id, 'item_unit_id' => $this->itemUnit->id, 'conversion_factor' => 1, 'quantity' => 3, 'basic_rate' => 100, 'source_warehouse_id' => $this->warehouse->id]);
        app(StockEntryService::class)->onApproved($entry->fresh());
        $this->cancelInvoice($invoice);
        app(StockEntryService::class)->cancel($entry->fresh());
        $this->assertLedger(1000.0, 0.0, [10.0, 1000.0, 0.0]);
    }

    /** @param  array<string, int>  $expected  id akun => debit - kredit */
    private function assertPriceCorrection(array $expected, string $invoiceId = ''): void {
        $journal = Journal::query()->withoutGlobalScopes()->where('posting_key', 'like', "%:price_correction:{$invoiceId}%")->sole();
        $lines   = GeneralLedger::query()->where('journal_id', $journal->id)->get();

        foreach ($expected as $accountId => $amount) {
            $own = $lines->where('account_id', $accountId);
            $this->assertEqualsWithDelta($amount, (float) ($own->sum('debit') - $own->sum('credit')), 0.01);
        }
    }

    #[Test]
    public function the_cancel_route_locks_the_order_header_before_the_receipt(): void {
        $receipt = $this->approveReceipt();

        $log = $this->recordRowLocks(fn () => $this->cancelOverHttp(PurchaseReceipt::class, 'purchaseReceipts', $receipt->id)->assertRedirect());

        $this->assertLessThan($this->firstTouch($log, 'purchase_receipts', $receipt->id), $this->firstTouch($log, 'purchase_orders', $this->po->id));
    }

    #[Test]
    public function order_status_writers_lock_the_header_first_and_keep_statuses_written_by_others(): void {
        $orders = app(PurchaseOrderService::class);
        foreach (['updatePurchaseOrderBillStatus', 'updatePurchaseOrderReceiveStatus', 'markDone'] as $method) {
            DB::table('purchase_orders')->where('id', $this->po->id)->update(['status' => json_encode([FormStatus::SUBMITTED->value])]);
            $stale = $this->po->fresh();
            // Ditulis transaksi lain sesudah instance dimuat.
            DB::table('purchase_orders')->where('id', $this->po->id)->update(['status' => json_encode([FormStatus::SUBMITTED->value, FormStatus::CLOSED->value])]);

            $log = $this->recordRowLocks(fn () => $method === 'updatePurchaseOrderBillStatus' ? $orders->$method($stale, null) : $orders->$method($stale));

            $this->assertLessThan($this->firstTouch($log, 'purchase_order_items', $this->po->id), $this->firstTouch($log, 'purchase_orders', $this->po->id), $method);
            $this->assertContains(FormStatus::CLOSED, $this->po->fresh()->status, $method);
        }
    }

    #[Test]
    public function mark_done_releases_the_incoming_hold_and_reopen_holds_the_rest_again(): void {
        $receipt = $this->approveReceipt(4);
        $this->approveInvoice(4);
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();

        app(PurchaseOrderService::class)->markDone($this->po->fresh());
        $this->assertEqualsWithDelta(0.0, $this->incomings(), 0.0001);

        app(PurchaseOrderService::class)->reopen($this->po->fresh());
        $this->assertEqualsWithDelta(6.0, $this->incomings(), 0.0001);

        // Pembatalan penerimaan lama saat PO Selesai tidak menambah pegangan.
        app(PurchaseOrderService::class)->markDone($this->po->fresh());
        DB::table('purchase_invoices')->update(['status' => json_encode([FormStatus::CANCELED->value]), 'canceled_at' => now()]);
        $this->service->cancel($receipt->fresh());
        $this->assertEqualsWithDelta(0.0, $this->incomings(), 0.0001);
    }

    #[Test]
    public function over_receiving_one_order_line_does_not_hide_a_shortage_of_another(): void {
        $this->po->forceFill(['status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]])->saveQuietly();
        $this->poItem->update(['received_quantity' => 12]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $this->po->id, 'item_id' => $this->variant->id, 'quantity' => 10, 'rate' => 1000,
            'item_unit_id'      => $this->itemUnit->id, 'target_warehouse_id' => $this->warehouse->id, 'received_quantity' => 8,
        ]);

        app(PurchaseOrderService::class)->updatePurchaseOrderReceiveStatus($this->po->fresh());

        $this->assertContains(FormStatus::PARTIALLY_RECEIVED, $this->po->fresh()->status);
    }
}
