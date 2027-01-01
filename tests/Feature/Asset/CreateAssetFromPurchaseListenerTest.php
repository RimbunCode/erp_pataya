<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Jobs\Asset\RecalculateAssetPurchaseValuationJob;
use App\Listeners\Asset\CreateAssetFromPurchase;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\Currency;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Asset\AssetService;
use App\Services\Finances\PurchaseInvoiceService;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Purchase\SupplierFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Listener CreateAssetFromPurchase diuji langsung via handle() (bukan lewat
 * onApproved() penuh) — logic bisnis Requirement 3/4 adalah tanggung jawab
 * listener, onApproved() cuma titik dispatch (dicover test dispatch terpisah
 * di PurchaseReceiptServiceFixedAssetDispatchTest / PurchaseInvoiceService setara).
 * Pola pengujian service via panggilan langsung sudah dipakai AssetApprovalFlowTest.
 */
class CreateAssetFromPurchaseListenerTest extends TestCase {
    use RefreshDatabase;

    private CreateAssetFromPurchase $listener;
    private User $testUser;

    protected function setUp(): void {
        parent::setUp();
        $this->listener = new CreateAssetFromPurchase(new AssetService);

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // initPermissions() menambah kolom runtime (status, code, dst) yang di
        // produksi dibuat oleh PermissionSeeder, bukan migration — dibutuhkan
        // semua model Submitable/DataTable yang dipakai di rantai setup test ini.
        foreach ([
            FormatingSeries::class,
            Supplier::class,
            PurchaseOrder::class,
            PurchaseReceipt::class,
            PurchaseInvoice::class,
            Asset::class,
        ] as $model) {
            $model::initPermissions();
        }

        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        CountryFactory::new()->create(['code' => 'IDN']);
        $this->testUser = User::factory()->create();

        // TIDAK actingAs() secara default — DataTable::created hook (boot
        // trait, dijalankan UNCONDITIONAL saat Auth::id() truthy, bukan lewat
        // event listener) memanggil $model->loadRelations() + $model->toArray()
        // pada model apapun yang punya relasi ke Supplier. loadRelations() tidak
        // nested-load 'supplier.country', jadi accessor
        // Supplier::getAddressAttribute() crash saat toArray() memicu $appends
        // pada instance Supplier yang relasi country-nya belum ter-load. Ini
        // bug pre-existing pada model Supplier + sistem audit generik, di luar
        // scope Spec 2 — dihindari dengan TIDAK login Auth saat membuat data
        // pendukung (Supplier/PurchaseOrder/dst), baru login saat memanggil
        // listener yang benar-benar diuji (butuh created_by_id terisi).
    }

    private function makeFixedAssetItem(): Item {
        return ItemFactory::new()->create(['is_fixed_asset' => true]);
    }

    /**
     * DataTable::created hook (boot trait) memanggil $model->loadRelations() +
     * toArray() UNCONDITIONAL saat Auth aktif — utk PurchaseOrder ini me-load
     * relasi 'supplier' TANPA nested 'supplier.country', dan entah lewat jalur
     * apa proses itu membuat accessor Supplier::getAddressAttribute() crash
     * (country null) meski country_id valid di DB. Bug pre-existing di luar
     * scope Spec 2 (Supplier + sistem audit generik) — dihindari dengan
     * withoutEvents() saat membuat data pendukung transaksi Purchase.
     */
    private function withoutModelEvents(callable $callback) {
        return BaseModel::withoutEvents($callback);
    }

    private function makePurchaseOrderItem(Item $item, float $rate, float $quantity): PurchaseOrderItem {
        $variant  = ItemVariantFactory::new()->create(['item_id' => $item->id]);
        $supplier = SupplierFactory::new()->create();

        $this->actingAs($this->testUser);
        $po = $this->withoutModelEvents(fn () => PurchaseOrderFactory::new()->create(['supplier_id' => $supplier->id]));

        return PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id'           => $variant->id,
            'quantity'          => $quantity,
            'rate'              => $rate,
        ]);
    }

    private function makeReceiptItem(PurchaseOrderItem $poItem, float $quantity): PurchaseReceiptItem {
        $receipt = $this->withoutModelEvents(fn () => PurchaseReceipt::create([
            'code'              => 'PR-' . fake()->unique()->randomNumber(8),
            'date'              => now(),
            'purchase_order_id' => $poItem->purchase_order_id,
            'created_by_id'     => $this->testUser->id,
        ]));

        return PurchaseReceiptItem::create([
            'purchase_receipt_id'    => $receipt->id,
            'purchase_order_item_id' => $poItem->id,
            'item_id'                => $poItem->item_id,
            'quantity'               => $quantity,
        ]);
    }

    private function makeInvoiceItem(PurchaseOrderItem $poItem, float $quantity, float $rate): PurchaseInvoiceItem {
        $invoice = $this->withoutModelEvents(fn () => PurchaseInvoice::create([
            'code'              => 'PI-' . fake()->unique()->randomNumber(8),
            'date'              => now(),
            'purchase_order_id' => $poItem->purchase_order_id,
            'created_by_id'     => $this->testUser->id,
        ]));

        return PurchaseInvoiceItem::create([
            'purchase_invoice_id'    => $invoice->id,
            'purchase_order_item_id' => $poItem->id,
            'item_id'                => $poItem->item_id,
            'quantity'               => $quantity,
            'rate'                   => $rate,
        ])->refresh();
    }

    #[Test]
    public function creates_asset_from_receipt_with_correct_amount_mapping(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 5_000_000, quantity: 2);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 2);

        $event = new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item);
        $this->listener->handle($event);

        $asset = Asset::where('purchase_receipt_item_id', $receiptItem->id)->first();

        $this->assertNotNull($asset, 'Asset harus terbuat dari PurchaseReceiptItem fixed-asset.');
        $this->assertEquals($item->name, $asset->asset_name);
        $this->assertNull($asset->asset_category_id);
        $this->assertNull($asset->asset_location_id);
        $this->assertEquals(2, $asset->asset_quantity);
        $this->assertEquals($receiptItem->purchase_receipt_id, $asset->purchase_receipt_id);

        // Bug fix: amount HARUS rate x quantity, bukan 0 (bug produksi
        // ditemukan+diperbaiki: kode lama kalikan quantity dengan literal 0).
        $this->assertEquals(10_000_000, $asset->gross_purchase_amount);
        $this->assertEquals(10_000_000, $asset->net_purchase_amount);
    }

    #[Test]
    public function creates_asset_with_category_from_item_when_present(): void {
        $category = AssetCategory::factory()->create();
        $item     = ItemFactory::new()->create([
            'is_fixed_asset'    => true,
            'asset_category_id' => $category->id,
        ]);
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 1);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 1);

        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));

        $asset = Asset::where('purchase_receipt_item_id', $receiptItem->id)->first();

        $this->assertEquals($category->id, $asset->asset_category_id);
    }

    #[Test]
    public function does_not_create_duplicate_asset_when_handled_twice(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 1);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 1);
        $event       = new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item);

        $this->listener->handle($event);
        $this->listener->handle($event);

        $this->assertEquals(
            1,
            Asset::where('purchase_receipt_item_id', $receiptItem->id)->count(),
            'Memicu handle() dua kali untuk baris yang sama tidak boleh menghasilkan Asset ganda.',
        );
    }

    #[Test]
    public function invoice_syncs_existing_asset_from_matching_receipt_instead_of_creating_new(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);

        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $existingAsset = Asset::where('purchase_receipt_item_id', $receiptItem->id)->first();

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 1200);
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertEquals(1, Asset::count(), 'Invoice untuk PO yang sama tidak boleh membuat Asset baru.');

        $existingAsset->refresh();
        $this->assertEquals($invoiceItem->purchase_invoice_id, $existingAsset->purchase_invoice_id);
        $this->assertEquals($invoiceItem->id, $existingAsset->purchase_invoice_item_id);
        $this->assertEquals($invoiceItem->amount, $existingAsset->gross_purchase_amount);
    }

    #[Test]
    public function invoice_creates_new_asset_when_no_matching_receipt_exists(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 1);
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 1, rate: 1000);

        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $asset = Asset::where('purchase_invoice_item_id', $invoiceItem->id)->first();

        $this->assertNotNull($asset, 'Invoice tanpa Receipt terkait harus membuat Asset baru.');
        $this->assertEquals($invoiceItem->purchase_invoice_id, $asset->purchase_invoice_id);
        $this->assertNull($asset->purchase_receipt_id);
    }

    #[Test]
    public function a_receipt_after_the_invoice_takes_over_the_invoice_asset(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 100, quantity: 1);
        $invoiceItem = $this->approveInvoice($poItem, 1, $item, 120);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 1);
        $event       = new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item);

        $this->listener->handle($event);
        $this->listener->handle($event);

        $asset = Asset::sole();
        $this->assertSame($receiptItem->id, $asset->purchase_receipt_item_id);
        $this->assertSame($invoiceItem->id, $asset->purchase_invoice_item_id);
        $this->assertSame(120.0, (float) $asset->net_purchase_amount);
    }

    #[Test]
    public function partial_receipts_after_the_invoice_never_hold_more_units_than_received(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 3);
        $this->approveInvoice($poItem, 3, $item, 120);

        $first = $this->makeReceiptItem($poItem, quantity: 1);
        $this->listener->handle(new FixedAssetItemApproved($first->purchaseReceipt, $first, $item));
        $this->assertSame(1, (int) Asset::alive()->sum('asset_quantity'));

        $second = $this->makeReceiptItem($poItem, quantity: 2);
        $this->listener->handle(new FixedAssetItemApproved($second->purchaseReceipt, $second, $item));

        $this->assertSame(3, (int) Asset::alive()->sum('asset_quantity'));
        $this->assertSame([120.0, 240.0], $this->netPerReceipt([$first, $second]));
    }

    #[Test]
    public function an_invoice_billing_beyond_a_fully_billed_receipt_waits_without_a_new_asset(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 2);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 2);

        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));

        $firstInvoiceItem = $this->makeInvoiceItem($poItem, quantity: 2, rate: 1000);
        $this->listener->handle(new FixedAssetItemApproved($firstInvoiceItem->purchaseInvoice, $firstInvoiceItem, $item));

        // Asset dari Receipt sekarang sudah punya purchase_invoice_id (closed).
        $this->assertEquals(1, Asset::count());

        // Faktur kedua atas penerimaan yang sudah tertagih penuh: kelebihannya menunggu penerimaan berikutnya
        // (keputusan pemilik produk 31 Desember 2026), aset dan nilainya tidak berubah.
        $secondInvoiceItem = $this->makeInvoiceItem($poItem, quantity: 2, rate: 1000);
        $this->listener->handle(new FixedAssetItemApproved($secondInvoiceItem->purchaseInvoice, $secondInvoiceItem, $item));

        $this->assertSame(1, Asset::count());
        $this->assertSame($firstInvoiceItem->id, Asset::firstOrFail()->purchase_invoice_item_id);
        $this->assertSame([2000.0], $this->netPerReceipt([$receiptItem]));
    }

    /**
     * @param  list<float>  $quantities
     */
    private function splitReceiptAsset(PurchaseReceiptItem $receiptItem, array $quantities): void {
        $asset    = Asset::where('purchase_receipt_item_id', $receiptItem->id)->firstOrFail();
        $category = AssetCategory::factory()->create();

        (new AssetService)->split($asset, array_map(fn (float $quantity): array => [
            'quantity'          => $quantity,
            'asset_category_id' => $category->id,
            'asset_location_id' => null,
        ], $quantities));
    }

    #[Test]
    public function invoice_value_is_apportioned_across_split_pieces(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->splitReceiptAsset($receiptItem, [1, 1, 1]);

        // 1000 tidak habis dibagi 3: sisa pembulatan masuk ke pecahan terakhir.
        // basic_amount adalah kolom generated: USD 1,50 x 666,667 = 1.000,00.
        $this->useForeignBaseCurrency();
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 0.5);
        $invoiceItem->purchaseInvoice->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 666.667])->save();
        $invoiceItem->refresh();
        $event = new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item);
        $this->listener->handle($event);
        $this->listener->handle($event);

        $pieces = Asset::where('purchase_receipt_item_id', $receiptItem->id)->get();
        $this->assertCount(3, $pieces);
        $this->assertSame(3, $pieces->where('purchase_invoice_item_id', $invoiceItem->id)->count());
        $this->assertEqualsWithDelta(1000.0, $pieces->sum('net_purchase_amount'), 0.001);
        $this->assertEqualsWithDelta(1000.0, $pieces->sum('gross_purchase_amount'), 0.001);
    }

    #[Test]
    public function uneven_split_takes_value_by_quantity_and_ignores_other_receipts(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 5);
        $first  = $this->makeReceiptItem($poItem, quantity: 3);
        $second = $this->makeReceiptItem($poItem, quantity: 2);
        foreach ([$first, $second] as $receiptItem) {
            $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        }
        $this->splitReceiptAsset($first, [2, 1]);

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 1000);
        $invoiceItem->forceFill(['purchase_receipt_item_id' => $first->id])->save();
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $pieces = Asset::where('purchase_receipt_item_id', $first->id)->orderBy('asset_quantity')->get();
        $this->assertEquals([1000, 2000], $pieces->pluck('net_purchase_amount')->map(fn ($value) => (int) $value)->all());
        $this->assertNull(Asset::where('purchase_receipt_item_id', $second->id)->firstOrFail()->purchase_invoice_id);
    }

    #[Test]
    public function dead_split_pieces_get_no_invoice_value(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->splitReceiptAsset($receiptItem, [1, 1, 1]);

        [$canceled, $rejected, $alive] = Asset::where('purchase_receipt_item_id', $receiptItem->id)->orderBy('id')->get()->all();
        $canceled->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $rejected->forceFill(['status' => [FormStatus::REJECTED]])->saveQuietly();

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 1000);
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        // Bagian pecahan batal/ditolak tidak dialihkan: dasar pembagi tetap qty diterima.
        $this->assertEquals(1000.0, (float) $alive->refresh()->net_purchase_amount);
        $this->assertNull($canceled->refresh()->purchase_invoice_item_id);
        $this->assertNull($rejected->refresh()->purchase_invoice_item_id);
    }

    #[Test]
    public function a_second_partial_invoice_adds_value_to_draft_pieces_without_a_new_asset(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->splitReceiptAsset($receiptItem, [2, 1]);
        $dead = Asset::where('purchase_receipt_item_id', $receiptItem->id)->where('asset_quantity', 2)->firstOrFail();
        $dead->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();

        $first = $this->approveInvoice($poItem, 1, $item, 1200);
        $alive = Asset::where('purchase_receipt_item_id', $receiptItem->id)->where('asset_quantity', 1)->firstOrFail();
        $this->assertEquals(1066.67, (float) $alive->net_purchase_amount);

        $this->approveInvoice($poItem, 2, $item, 1200);

        $this->assertEquals(1200.0, (float) $alive->refresh()->net_purchase_amount);
        $this->assertSame($first->id, $alive->purchase_invoice_item_id);
        $this->assertNull($dead->refresh()->purchase_invoice_item_id);
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function canceling_one_partial_invoice_recalculates_from_the_rest(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $first  = $this->approveInvoice($poItem, 1, $item, 1200);
        $second = $this->approveInvoice($poItem, 2, $item, 1200);
        $this->assertEquals(3600.0, (float) Asset::firstOrFail()->net_purchase_amount);

        $first->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        $asset = Asset::firstOrFail();
        $this->assertEquals(3400.0, (float) $asset->net_purchase_amount);
        $this->assertSame(1, Asset::count());
        $this->assertSame($second->id, $asset->purchase_invoice_item_id);
    }

    #[Test]
    public function an_active_asset_is_not_changed_by_a_second_partial_invoice(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->approveInvoice($poItem, 1, $item, 1200);
        Asset::firstOrFail()->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();

        $this->approveInvoice($poItem, 2, $item, 1200);

        $this->assertSame(1, Asset::count());
        $this->assertEquals(3200.0, (float) Asset::firstOrFail()->net_purchase_amount);
    }

    #[Test]
    public function partial_invoices_on_a_replacement_row_add_up_without_a_new_asset(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 2);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 2);
        $receiptItem->forceFill(['purchase_order_item_id' => null, 'replaces_purchase_order_item_id' => $poItem->id])->saveQuietly();
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem->fresh(), $item));

        $this->approveInvoice($poItem, 1, $item);
        $this->approveInvoice($poItem, 1, $item);

        $this->assertSame(1, Asset::count());
        $this->assertEquals(2000.0, (float) Asset::firstOrFail()->net_purchase_amount);
    }

    #[Test]
    public function a_hand_linked_receipt_keeps_the_invoice_away_from_the_other_receipt(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 2);
        $linked = $this->makeReceiptItem($poItem, quantity: 1);
        $other  = $this->makeReceiptItem($poItem, quantity: 1);
        foreach ([$linked, $other] as $receiptItem) {
            $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        }
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 1, rate: 1000);
        (new AssetService)->update(Asset::where('purchase_receipt_item_id', $linked->id)->firstOrFail(), [
            'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
            'purchase_invoice_item_id' => $invoiceItem->id,
        ]);

        $event = new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item);
        $this->listener->handle($event);
        $this->listener->handle($event);

        $this->assertNull(Asset::where('purchase_receipt_item_id', $other->id)->firstOrFail()->purchase_invoice_item_id);
    }

    #[Test]
    public function an_invoice_after_a_canceled_one_takes_over_the_link(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 1);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 1);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));

        $first = $this->approveInvoice($poItem, 1, $item);
        $first->purchaseInvoice->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $second = $this->approveInvoice($poItem, 1, $item);

        $this->assertSame(1, Asset::count());
        $asset = Asset::firstOrFail();
        $this->assertSame($second->id, $asset->purchase_invoice_item_id);
        $this->assertEquals(1000.0, (float) $asset->net_purchase_amount);
    }

    /**
     * @param  list<PurchaseReceiptItem>  $receiptItems
     * @return list<float> nilai net aset per baris penerimaan
     */
    private function netPerReceipt(array $receiptItems): array {
        return array_map(fn (PurchaseReceiptItem $row): float => (float) Asset::where('purchase_receipt_item_id', $row->id)->sum('net_purchase_amount'), $receiptItems);
    }

    /**
     * @return array{0: Item, 1: PurchaseOrderItem, 2: list<PurchaseReceiptItem>}
     */
    private function receive(float $ordered, float ...$quantities): array {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: $ordered);
        $rows   = [];
        foreach ($quantities as $quantity) {
            $rows[] = $receiptItem = $this->makeReceiptItem($poItem, quantity: $quantity);
            $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        }

        return [$item, $poItem, $rows];
    }

    #[Test]
    public function one_invoice_is_allocated_to_the_earliest_receipts_first(): void {
        [$item, $poItem, [$later, $earlier]] = $this->receive(4, 2, 2);
        $earlier->purchaseReceipt->forceFill(['date' => now()->subWeek()])->saveQuietly();

        $this->approveInvoice($poItem, 3, $item, 120);

        // Penerimaan lebih awal penuh (2 x 120), sisanya 1 x 120 + 1 x taksiran 100.
        $this->assertSame([220.0, 240.0], $this->netPerReceipt([$later, $earlier]));
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function unbilled_units_keep_the_order_price_estimate(): void {
        [$item, $poItem, $rows] = $this->receive(5, 5);

        $this->approveInvoice($poItem, 3, $item, 100);
        $this->assertSame([500.0], $this->netPerReceipt($rows));

        $this->approveInvoice($poItem, 2, $item, 150);
        $this->assertSame([600.0], $this->netPerReceipt($rows));
    }

    #[Test]
    public function units_of_a_submitted_asset_count_as_billed_and_its_value_stays(): void {
        [$item, $poItem, $rows] = $this->receive(2, 1, 1);
        $this->approveInvoice($poItem, 1, $item, 120);
        Asset::where('purchase_receipt_item_id', $rows[0]->id)->firstOrFail()->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();

        $this->approveInvoice($poItem, 1, $item, 150);

        $this->assertSame([120.0, 150.0], $this->netPerReceipt($rows));
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function canceling_the_first_of_two_invoices_releases_it_and_a_replacement_fills_it(): void {
        [$item, $poItem, $rows] = $this->receive(2, 1, 1);
        $first                  = $this->approveInvoice($poItem, 1, $item, 120);
        $second                 = $this->approveInvoice($poItem, 1, $item, 150);

        $first->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        $released = Asset::where('purchase_receipt_item_id', $rows[0]->id)->firstOrFail();
        $this->assertNull($released->purchase_invoice_item_id);
        $this->assertNull($released->purchase_invoice_id);
        $this->assertSame([100.0, 150.0], $this->netPerReceipt($rows));
        $this->assertSame($second->id, Asset::where('purchase_receipt_item_id', $rows[1]->id)->firstOrFail()->purchase_invoice_item_id);

        $replacement = $this->approveInvoice($poItem, 1, $item, 130);

        $this->assertSame([130.0, 150.0], $this->netPerReceipt($rows));
        $this->assertSame($replacement->id, $released->refresh()->purchase_invoice_item_id);
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function a_stored_allocation_survives_reruns_and_a_submitted_asset(): void {
        [$item, $poItem, $rows] = $this->receive(4, 2, 2);
        $first                  = $this->approveInvoice($poItem, 1, $item, 120);
        $second                 = $this->approveInvoice($poItem, 2, $item, 150);
        $event                  = new FixedAssetItemApproved($second->purchaseInvoice, $second, $item);
        $this->assertSame([270.0, 250.0], $this->netPerReceipt($rows));

        $this->listener->handle($event);
        $this->assertSame([270.0, 250.0], $this->netPerReceipt($rows));

        Asset::where('purchase_receipt_item_id', $rows[0]->id)->firstOrFail()->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();
        $this->listener->handle($event);
        $this->assertSame([270.0, 250.0], $this->netPerReceipt($rows));

        $first->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);
        // Aset aktif tetap; unit faktur kedua tetap di tempatnya.
        $this->assertSame([270.0, 250.0], $this->netPerReceipt($rows));
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function an_unapproved_receipt_takes_no_invoice_units(): void {
        [$item, $poItem, [$draft, $approved]] = $this->receive(2, 1, 1);
        $draft->purchaseReceipt->forceFill(['status' => [FormStatus::DRAFT], 'date' => now()->subWeek()])->saveQuietly();

        $invoiceItem = $this->approveInvoice($poItem, 1, $item, 120);

        $this->assertSame($invoiceItem->id, Asset::where('purchase_receipt_item_id', $approved->id)->firstOrFail()->purchase_invoice_item_id);
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function a_receipt_arriving_after_the_invoice_gets_the_remaining_units(): void {
        [$item, $poItem, [$first]] = $this->receive(3, 2);
        $invoiceItem               = $this->approveInvoice($poItem, 3, $item, 120);

        $late = $this->makeReceiptItem($poItem, quantity: 1);
        $this->listener->handle(new FixedAssetItemApproved($late->purchaseReceipt, $late, $item));

        $this->assertSame([240.0, 120.0], $this->netPerReceipt([$first, $late]));
        $this->assertSame($invoiceItem->id, Asset::where('purchase_receipt_item_id', $late->id)->firstOrFail()->purchase_invoice_item_id);
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function canceling_the_only_invoice_releases_the_link_and_restores_the_estimate(): void {
        [$item, $poItem, $rows] = $this->receive(2, 2);
        $invoiceItem            = $this->approveInvoice($poItem, 2, $item, 120);

        $invoiceItem->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        $this->assertSame([200.0], $this->netPerReceipt($rows));
        $this->assertNull(Asset::firstOrFail()->purchase_invoice_item_id);
    }

    #[Test]
    public function unbilled_units_of_a_foreign_order_are_estimated_in_base_currency(): void {
        $this->useForeignBaseCurrency();
        [$item, $poItem] = [$this->makeFixedAssetItem(), null];
        $poItem          = $this->makePurchaseOrderItem($item, rate: 100, quantity: 5);
        $poItem->purchaseOrder->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000])->save();
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 5);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem->fresh(), $item));

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 2, rate: 110);
        $invoiceItem->purchaseInvoice->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000])->save();
        $invoiceItem->refresh();
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertSame([7_800_000.0], $this->netPerReceipt([$receiptItem]));
    }

    #[Test]
    public function units_billed_to_a_receipt_whose_asset_was_canceled_are_not_billed_again(): void {
        [$item, $poItem, [$first, $second]] = $this->receive(2, 1, 1);
        $this->approveInvoice($poItem, 1, $item, 120);
        Asset::where('purchase_receipt_item_id', $first->id)->firstOrFail()->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();

        $later = $this->approveInvoice($poItem, 1, $item, 150);

        $this->assertSame($later->id, Asset::where('purchase_receipt_item_id', $second->id)->firstOrFail()->purchase_invoice_item_id);
        $this->assertSame(150.0, $this->netPerReceipt([$second])[0]);
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function units_billed_beyond_the_receipts_wait_for_the_next_receipt(): void {
        [$item, $poItem, [$first]] = $this->receive(2, 1);
        $this->approveInvoice($poItem, 1, $item, 120);

        $excess = $this->approveInvoice($poItem, 1, $item, 150);
        $this->assertSame(1, Asset::count());

        $second = $this->makeReceiptItem($poItem, quantity: 1);
        $this->listener->handle(new FixedAssetItemApproved($second->purchaseReceipt, $second, $item));

        $this->assertSame([120.0, 150.0], $this->netPerReceipt([$first, $second]));
        $this->assertSame($excess->id, Asset::where('purchase_receipt_item_id', $second->id)->firstOrFail()->purchase_invoice_item_id);
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function a_receipt_bound_invoice_line_billing_more_than_its_row_overflows_to_the_next_receipt(): void {
        [$item, $poItem, [$first, $second]] = $this->receive(2, 1, 1);
        $invoiceItem                        = $this->makeInvoiceItem($poItem, quantity: 2, rate: 120);
        $invoiceItem->forceFill(['purchase_receipt_item_id' => $first->id])->save();

        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertSame([120.0, 120.0], $this->netPerReceipt([$first, $second]));
        $this->assertSame(2, Asset::count());
    }

    #[Test]
    public function a_revision_takes_the_units_waiting_for_its_receipt(): void {
        [$item, $poItem, [$first, $second]] = $this->receive(2, 1, 1);
        $rejected                           = Asset::where('purchase_receipt_item_id', $first->id)->firstOrFail();
        $rejected->forceFill(['status' => [FormStatus::REJECTED]])->saveQuietly();
        $invoiceItem = $this->approveInvoice($poItem, 2, $item, 120);
        $this->assertSame([120.0], $this->netPerReceipt([$second]));

        $revision = $rejected->fresh()->amend();

        $this->assertSame(120.0, (float) $revision->fresh()->net_purchase_amount);
        $this->assertSame($invoiceItem->id, $revision->fresh()->purchase_invoice_item_id);
    }

    #[Test]
    public function a_revision_of_the_only_rejected_asset_keeps_its_billed_value(): void {
        [$item, $poItem] = $this->receive(1, 1);
        $rejected        = Asset::firstOrFail();
        $rejected->forceFill(['status' => [FormStatus::REJECTED]])->saveQuietly();
        $invoiceItem = $this->approveInvoice($poItem, 1, $item, 120);

        $revision = $rejected->fresh()->amend()->fresh();

        $this->assertSame(120.0, (float) $revision->net_purchase_amount);
        $this->assertSame($invoiceItem->id, $revision->purchase_invoice_item_id);
    }

    #[Test]
    public function an_invoice_job_rerun_after_the_cancel_changes_nothing(): void {
        [$item, $poItem, $rows] = $this->receive(1, 1);
        $invoiceItem            = $this->approveInvoice($poItem, 1, $item, 120);
        $invoiceItem->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertSame([100.0], $this->netPerReceipt($rows));
        $this->assertNull(Asset::firstOrFail()->purchase_invoice_item_id);
        $this->assertSame(1, Asset::count());
        $this->assertDatabaseCount('asset_purchase_allocations', 0);
    }

    #[Test]
    public function canceling_an_invoice_without_fixed_assets_writes_no_allocation(): void {
        $item   = ItemFactory::new()->create(['is_fixed_asset' => false]);
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 1);
        $this->makeReceiptItem($poItem, quantity: 1);
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 1, rate: 100);
        // Faktur lain yang masih berlaku di baris PO yang sama: tanpa penyaringan, hitung ulang mengalokasikannya.
        $this->makeInvoiceItem($poItem, quantity: 1, rate: 100);

        $invoiceItem->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        $this->assertDatabaseCount('asset_purchase_allocations', 0);
    }

    #[Test]
    public function canceling_releases_the_link_even_after_the_item_stops_being_a_fixed_asset(): void {
        [$item, $poItem, $rows] = $this->receive(1, 1);
        $invoiceItem            = $this->approveInvoice($poItem, 1, $item, 120);
        $item->forceFill(['is_fixed_asset' => false])->saveQuietly();

        $invoiceItem->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        $this->assertNull(Asset::firstOrFail()->purchase_invoice_item_id);
        $this->assertSame([100.0], $this->netPerReceipt($rows));
    }

    #[Test]
    public function submitting_a_revision_revalues_it_before_the_queued_job_runs(): void {
        [$item, $poItem, [$first]] = $this->receive(2, 1, 1);
        $rejected                  = Asset::where('purchase_receipt_item_id', $first->id)->firstOrFail();
        $rejected->forceFill(['status' => [FormStatus::REJECTED]])->saveQuietly();
        $invoiceItem = $this->approveInvoice($poItem, 2, $item, 120);
        Queue::fake();
        $revision = $rejected->fresh()->amend();
        $this->completeForSubmit($revision);
        $this->assertSame(100.0, (float) $revision->fresh()->net_purchase_amount);

        (new AssetService)->submit($revision->fresh());

        Queue::assertPushed(RecalculateAssetPurchaseValuationJob::class);
        $this->assertSame(120.0, (float) $revision->fresh()->net_purchase_amount);
        $this->assertSame($invoiceItem->id, $revision->fresh()->purchase_invoice_item_id);
        $this->assertNotContains(FormStatus::DRAFT, $revision->fresh()->status);
    }

    #[Test]
    public function a_draft_of_a_canceled_invoice_cannot_be_submitted_with_its_old_value(): void {
        [$item, $poItem] = $this->receive(1, 1);
        $invoiceItem     = $this->approveInvoice($poItem, 1, $item, 120);
        $asset           = Asset::firstOrFail();
        $this->completeForSubmit($asset);
        Queue::fake();
        $invoiceItem->purchaseInvoice->update(['status' => [FormStatus::CANCELED]]);

        try {
            (new AssetService)->submit($asset->fresh());
            $this->fail('Aset tanpa faktur berlaku tidak boleh diajukan.');
        } catch (ValidationException $e) {
            // Ditolak karena tautan faktur batal dilepas, bukan karena isian lain kurang.
            $this->assertStringContainsString(__('asset/asset.purchase_receipt_or_invoice'), $e->getMessage());
            $this->assertContains(FormStatus::DRAFT, $asset->fresh()->status);
        }
    }

    private function completeForSubmit(Asset $asset): void {
        $asset->forceFill([
            'asset_category_id' => AssetCategory::factory()->create()->id,
            'asset_location_id' => AssetLocation::factory()->create()->id,
        ])->saveQuietly();
    }

    #[Test]
    public function a_header_without_its_row_is_cleared_only_when_sent(): void {
        [, , [$row]] = $this->receive(1, 1);
        $legacy      = Asset::factory()->create(['purchase_receipt_id' => $row->purchase_receipt_id]);

        (new AssetService)->update($legacy->fresh(), ['asset_name' => 'Lama']);
        $this->assertSame($row->purchase_receipt_id, $legacy->fresh()->purchase_receipt_id);

        (new AssetService)->update($legacy->fresh(), ['purchase_receipt_id' => $row->purchase_receipt_id]);
        $this->assertNull($legacy->fresh()->purchase_receipt_id);
    }

    #[Test]
    public function the_document_header_follows_the_linked_row(): void {
        [, , [$first, $second]] = $this->receive(2, 1, 1);
        $asset                  = Asset::where('purchase_receipt_item_id', $first->id)->firstOrFail();

        foreach ([[], ['purchase_receipt_item_id' => $first->id]] as $row) {
            (new AssetService)->update($asset->fresh(), ['purchase_receipt_id' => $second->purchase_receipt_id, ...$row]);
            $this->assertSame($first->purchase_receipt_id, $asset->fresh()->purchase_receipt_id);
        }
    }

    #[Test]
    public function a_fractional_receipt_is_estimated_by_its_real_quantity(): void {
        [, , $rows] = $this->receive(1, 0.5);

        $this->assertSame([50.0], $this->netPerReceipt($rows));
    }

    #[Test]
    public function the_estimate_converts_the_order_unit_to_the_receipt_unit(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 1200, quantity: 1);
        $poItem->forceFill(['conversion_factor' => 12])->save();
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 12);
        $receiptItem->forceFill(['conversion_factor' => 1])->save();

        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem->fresh(), $item));

        $this->assertSame([1200.0], $this->netPerReceipt([$receiptItem]));
    }

    #[Test]
    public function a_replacement_row_uses_the_replaced_order_price_until_it_is_billed(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 2);
        // Satu barang pengganti memenuhi dua unit pesanan.
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 1);
        $receiptItem->forceFill(['purchase_order_item_id' => null, 'replaces_purchase_order_item_id' => $poItem->id, 'replaced_quantity' => 2])->save();

        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem->fresh(), $item));
        $this->assertSame([200.0], $this->netPerReceipt([$receiptItem]));

        $this->approveInvoice($poItem, 2, $item, 120);
        $this->assertSame([240.0], $this->netPerReceipt([$receiptItem]));
    }

    #[Test]
    public function a_linked_piece_that_left_draft_is_not_changed(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->splitReceiptAsset($receiptItem, [2, 1]);

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 1000);
        $posted      = Asset::where('purchase_receipt_item_id', $receiptItem->id)->where('asset_quantity', 1)->firstOrFail();
        $posted->forceFill([
            'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
            'purchase_invoice_item_id' => $invoiceItem->id,
            'net_purchase_amount'      => 999,
            'status'                   => [FormStatus::ACTIVE],
        ])->saveQuietly();

        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertEquals(999.0, (float) $posted->refresh()->net_purchase_amount);
        $this->assertEquals(2000.0, (float) Asset::where('purchase_receipt_item_id', $receiptItem->id)->where('asset_quantity', 2)->firstOrFail()->net_purchase_amount);
    }

    #[Test]
    public function pieces_that_were_all_linked_by_hand_are_apportioned_to_the_full_row_on_approval(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->splitReceiptAsset($receiptItem, [1, 1, 1]);
        $this->useForeignBaseCurrency();
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 0.5);
        $invoiceItem->purchaseInvoice->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 666.667])->save();
        $invoiceItem->refresh();

        foreach (Asset::where('purchase_receipt_item_id', $receiptItem->id)->get() as $piece) {
            (new AssetService)->update($piece, ['purchase_invoice_id' => $invoiceItem->purchase_invoice_id, 'purchase_invoice_item_id' => $invoiceItem->id]);
        }
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertSame(3, Asset::count());
        $this->assertEqualsWithDelta(1000.0, Asset::all()->sum('net_purchase_amount'), 0.001);
    }

    #[Test]
    public function a_receipt_linked_asset_ignores_the_submitted_quantity(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $asset = Asset::firstOrFail();

        (new AssetService)->update($asset, ['asset_quantity' => 99]);

        $this->assertEquals(3, $asset->refresh()->asset_quantity);
    }

    #[Test]
    public function split_gives_the_rounding_remainder_to_the_last_piece(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        Asset::firstOrFail()->forceFill(['net_purchase_amount' => 1000, 'gross_purchase_amount' => 1000])->saveQuietly();

        $this->splitReceiptAsset($receiptItem, [1, 1, 1]);

        $this->assertEqualsWithDelta(1000.0, Asset::all()->sum('net_purchase_amount'), 0.001);
        $this->assertEqualsWithDelta(1000.0, Asset::all()->sum('gross_purchase_amount'), 0.001);
    }

    #[Test]
    public function invoice_goes_to_the_live_receipt_when_another_receipt_is_dead(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 2);
        $live   = $this->makeReceiptItem($poItem, quantity: 1);
        $dead   = $this->makeReceiptItem($poItem, quantity: 1);
        foreach ([$live, $dead] as $receiptItem) {
            $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        }
        Asset::where('purchase_receipt_item_id', $dead->id)->firstOrFail()->forceFill(['status' => [FormStatus::REJECTED]])->saveQuietly();

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 1, rate: 1000);
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertSame($invoiceItem->id, Asset::where('purchase_receipt_item_id', $live->id)->firstOrFail()->purchase_invoice_item_id);
        $this->assertNull(Asset::where('purchase_receipt_item_id', $dead->id)->firstOrFail()->purchase_invoice_item_id);
    }

    #[Test]
    public function editing_a_split_piece_keeps_its_quantity_and_share_of_the_invoice(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 3);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $this->splitReceiptAsset($receiptItem, [2, 1]);

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 3, rate: 1000);
        [$two, $one] = Asset::where('purchase_receipt_item_id', $receiptItem->id)->orderByDesc('asset_quantity')->get()->all();
        $links       = [
            'purchase_receipt_item_id' => $receiptItem->id,
            'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
            'purchase_invoice_item_id' => $invoiceItem->id,
        ];

        // Tautan manual satu pecahan sebelum faktur disetujui: hanya bagiannya, bukan nilai penuh baris.
        (new AssetService)->update($one, $links);
        $this->assertEquals(1, $one->refresh()->asset_quantity);
        $this->assertEquals(1000.0, (float) $one->net_purchase_amount);

        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));
        $this->assertEquals(2000.0, (float) $two->refresh()->net_purchase_amount);
        $this->assertEquals(1000.0, (float) $one->refresh()->net_purchase_amount);

        // Simpan ulang dengan tautan yang sama tidak mengubah apa pun.
        (new AssetService)->update($two, $links);
        $this->assertEquals(2, $two->refresh()->asset_quantity);
        $this->assertEquals(2000.0, (float) $two->net_purchase_amount);
    }

    #[Test]
    public function editing_a_piece_split_from_an_invoice_only_asset_keeps_its_share(): void {
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 1000, quantity: 2);
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 2, rate: 1000);
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $asset    = Asset::where('purchase_invoice_item_id', $invoiceItem->id)->firstOrFail();
        $category = AssetCategory::factory()->create();
        $piece    = (new AssetService)->split($asset, array_fill(0, 2, [
            'quantity' => 1, 'asset_category_id' => $category->id, 'asset_location_id' => null,
        ]))->first()->refresh();

        (new AssetService)->update($piece, ['purchase_invoice_item_id' => $invoiceItem->id]);

        $this->assertEquals(1000.0, (float) $piece->refresh()->net_purchase_amount);
    }

    private function markSubmitted(Asset $asset): void {
        $asset->forceFill(['status' => [FormStatus::ACTIVE], 'submitted_at' => now(), 'code' => 'AST-' . fake()->unique()->randomNumber(8)])->saveQuietly();
    }

    private function cancelAssetsFor(PurchaseInvoiceItem $line): void {
        DB::transaction(fn () => app(AssetPurchaseReturn::class)->cancelForInvoice($line->purchaseInvoice->fresh()));
    }

    private function assertCancelBlocked(PurchaseInvoiceItem $line): void {
        try {
            $this->cancelAssetsFor($line);
            $this->fail('Batal faktur harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(Asset::firstOrFail()->code, $e->errors()['status'][0]);
        }
    }

    #[Test]
    public function canceling_an_invoice_is_refused_by_the_service_while_its_asset_is_submitted(): void {
        // Faktur uji tanpa cabang: hanya pengguna cabang utama yang boleh membatalkannya.
        $this->testUser->branches()->attach(Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true])->id);
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 1);
        $line   = $this->approveInvoice($poItem, 1, $item, 120);
        $this->markSubmitted(Asset::sole());

        try {
            app(PurchaseInvoiceService::class)->cancel($line->purchaseInvoice->fresh());
            $this->fail('Batal faktur harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(Asset::sole()->code, $e->errors()['status'][0]);
        }
        $this->assertNotContains(FormStatus::CANCELED, (array) $line->purchaseInvoice->fresh()->status);
    }

    #[Test]
    public function canceling_an_invoice_cancels_its_direct_drafts_in_the_same_transaction(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 1);
        $line   = $this->approveInvoice($poItem, 1, $item, 120);

        $this->cancelAssetsFor($line);

        $this->assertTrue(Asset::sole()->isCanceled());

        // Job persetujuan yang baru berjalan sesudah batal tidak membuat aset baru.
        $line->purchaseInvoice->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $this->listener->handle(new FixedAssetItemApproved($line->purchaseInvoice, $line, $item));
        $this->assertSame(1, Asset::count());
    }

    #[Test]
    public function every_invoice_that_valued_a_submitted_receipt_asset_is_refused(): void {
        [$item, $poItem] = $this->receive(2, 2);
        $first           = $this->approveInvoice($poItem, 1, $item, 120);
        $second          = $this->approveInvoice($poItem, 1, $item, 130);
        $this->travel(1)->minutes();
        $this->markSubmitted(Asset::sole());

        $this->assertCancelBlocked($first);
        $this->assertCancelBlocked($second);
    }

    #[Test]
    public function an_invoice_allocated_after_the_asset_was_submitted_can_be_canceled(): void {
        [$item, $poItem] = $this->receive(1, 1);
        $this->markSubmitted(Asset::sole());
        $this->travel(1)->minutes();
        $line = $this->approveInvoice($poItem, 1, $item, 120);

        $this->cancelAssetsFor($line);

        $this->assertFalse(Asset::sole()->isCanceled());
    }

    #[Test]
    public function an_invoice_asset_canceled_by_adoption_cannot_be_amended(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 5);
        $this->approveInvoice($poItem, 3, $item, 120);
        $this->travel(1)->minutes();
        $second = $this->approveInvoice($poItem, 2, $item, 130);

        $receipt = $this->makeReceiptItem($poItem, quantity: 3);
        $this->listener->handle(new FixedAssetItemApproved($receipt->purchaseReceipt, $receipt, $item));
        $released = Asset::where('purchase_invoice_item_id', $second->id)->sole();
        $this->assertTrue($released->isCanceled());

        try {
            $released->amend();
            $this->fail('Amend harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(__('asset/asset.amend_no_units'), $e->errors()['status'][0]);
        }

        $next = $this->makeReceiptItem($poItem, quantity: 2);
        $this->listener->handle(new FixedAssetItemApproved($next->purchaseReceipt, $next, $item));

        $this->assertSame(5, (int) Asset::query()->alive()->sum('asset_quantity'));
    }

    #[Test]
    public function adoption_follows_the_invoice_date_not_the_asset_order(): void {
        $item   = $this->makeFixedAssetItem();
        $poItem = $this->makePurchaseOrderItem($item, rate: 100, quantity: 2);
        $later  = $this->approveInvoice($poItem, 1, $item, 130);
        $this->travel(1)->minutes();
        $earlier = $this->approveInvoice($poItem, 1, $item, 120);
        $earlier->purchaseInvoice->forceFill(['date' => $later->purchaseInvoice->date->copy()->subWeek()])->saveQuietly();

        $receipt = $this->makeReceiptItem($poItem, quantity: 1);
        $this->listener->handle(new FixedAssetItemApproved($receipt->purchaseReceipt, $receipt, $item));

        $asset = Asset::where('purchase_receipt_item_id', $receipt->id)->sole();
        $this->assertSame($earlier->id, $asset->purchase_invoice_item_id);
        $this->assertEquals(120, (float) $asset->net_purchase_amount);
    }

    private function approveInvoice(PurchaseOrderItem $poItem, float $quantity, Item $item, float $rate = 1000): PurchaseInvoiceItem {
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: $quantity, rate: $rate);
        $invoiceItem->purchaseInvoice->forceFill(['status' => [FormStatus::SUBMITTED]])->saveQuietly();
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        return $invoiceItem;
    }

    private function useForeignBaseCurrency(): void {
        foreach (['IDR' => 2, 'USD' => 2] as $code => $minorUnit) {
            Currency::query()->withoutGlobalScopes()->updateOrCreate(['code' => $code], ['name' => $code, 'symbol' => $code, 'minor_unit' => $minorUnit]);
        }
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
    }

    #[Test]
    public function foreign_invoice_creates_asset_valued_in_base_currency(): void {
        $this->useForeignBaseCurrency();
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 100, quantity: 2);
        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 2, rate: 100);
        $invoiceItem->purchaseInvoice->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000])->save();
        $invoiceItem->refresh();

        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $asset = Asset::where('purchase_invoice_item_id', $invoiceItem->id)->firstOrFail();
        $this->assertEquals(round((float) $invoiceItem->basic_amount * 15000, 2), (float) $asset->net_purchase_amount);
        $this->assertEquals(round((float) $invoiceItem->amount * 15000, 2), (float) $asset->gross_purchase_amount);
        $this->assertEquals(3_000_000.0, (float) $asset->net_purchase_amount, 'USD 200 x 15.000');
    }

    #[Test]
    public function foreign_invoice_syncs_receipt_asset_in_base_currency_and_base_invoice_is_unchanged(): void {
        $this->useForeignBaseCurrency();
        $item        = $this->makeFixedAssetItem();
        $poItem      = $this->makePurchaseOrderItem($item, rate: 100, quantity: 2);
        $receiptItem = $this->makeReceiptItem($poItem, quantity: 2);
        $poItem->purchaseOrder->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000])->save();
        $receiptItem = $receiptItem->fresh();

        $this->listener->handle(new FixedAssetItemApproved($receiptItem->purchaseReceipt, $receiptItem, $item));
        $asset = Asset::where('purchase_receipt_item_id', $receiptItem->id)->firstOrFail();
        $this->assertEquals(3_000_000.0, (float) $asset->gross_purchase_amount, 'taksiran dari PO valas dalam nilai dasar');

        $invoiceItem = $this->makeInvoiceItem($poItem, quantity: 2, rate: 110);
        $invoiceItem->purchaseInvoice->forceFill(['currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000])->save();
        $invoiceItem->refresh();
        $this->listener->handle(new FixedAssetItemApproved($invoiceItem->purchaseInvoice, $invoiceItem, $item));

        $this->assertEquals(1, Asset::count());
        $this->assertEquals(3_300_000.0, (float) $asset->refresh()->gross_purchase_amount, 'USD 220 x 15.000');

        // Faktur mata uang dasar: jumlah baris apa adanya.
        $baseInvoiceItem = $this->makeInvoiceItem($this->makePurchaseOrderItem($item, rate: 1000, quantity: 1), quantity: 1, rate: 1000);
        $this->assertEquals((float) $baseInvoiceItem->amount, $baseInvoiceItem->toBaseAmount($baseInvoiceItem->amount, $baseInvoiceItem->purchaseInvoice));
    }
}
