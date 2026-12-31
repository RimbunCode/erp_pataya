<?php

namespace Tests\Feature\Sales;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Inventory\Unit;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Sales\SalesOrderService;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Bug yang sama dengan InternalOrderSubmitStockValidationMessageTest dan
 * StockEntrySubmitStockValidationMessageTest: SalesOrderService::markDone()
 * (baris ~531 sebelum fix) mengisi 'item_name' payload mismatches dengan
 * $soItem->item?->name -- padahal ItemVariant tidak punya kolom `name`
 * (yang ada `code` + `item_name`), sehingga nama item SELALU null. Frontend
 * (resources/js/Pages/Sales/SalesOrders/Show.jsx baris ~378) merender
 * <strong>{m.item_name}</strong> di dialog konfirmasi Mark Done -- akibatnya
 * dialog menampilkan nama item kosong.
 *
 * sales_order_items TIDAK punya kolom snapshot `item_name` (beda dengan
 * purchase_order_items->item_name yang dipakai PurchaseOrderService::markDone()),
 * jadi fix memakai pola $itemLabel ("{code} - {item_name}") yang sama dengan
 * SalesOrderService::submit() di file yang sama, bukan kolom snapshot.
 *
 * Skenario: satu SalesOrderItem sudah delivered (5) lewat DeliveryNoteItem
 * tapi belum ada SalesInvoiceItem sama sekali (billed = 0) -- delivered !=
 * billed memicu mismatch, markDone() melempar ValidationException sebelum
 * menyentuh syncItems()/status, jadi tidak perlu setup SalesInvoice/ApprovalScheme.
 */
class SalesOrderMarkDoneMismatchItemNameTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach ([User::class, FormatingSeries::class, SalesOrder::class, DeliveryNote::class] as $model) {
            $model::initPermissions();
        }

        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeUser(): User {
        $id = (string) str()->ulid();
        DB::table('users')->insert([
            'id'         => $id,
            'name'       => 'Tester',
            'email'      => $id . '@test.com',
            'password'   => null,
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::find($id);
    }

    public function test_mark_done_mismatch_payload_includes_item_identity_instead_of_null_name(): void {
        Auth::login($this->makeUser());

        $itemVariant = ItemVariantFactory::new()->create();

        $salesOrder = SalesOrder::create([
            'code' => 'SO-MD-TEST-1',
            'date' => now(),
        ]);
        $salesOrder->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::TO_BILL]])->saveQuietly();

        $soItem = $salesOrder->items()->create([
            'item_id'  => $itemVariant->id,
            'quantity' => 5,
            'price'    => 0,
        ]);

        // Delivery note "pengangkut" -- referenceable-nya diarahkan langsung
        // ke SalesOrder yg diuji (bukan bikin SalesOrder terpisah spt
        // DeliveryNoteFactory bawaan), supaya setup tetap minimal.
        $permission = Permission::create([
            'module' => 'inventory',
            'name'   => 'delivery_note_mark_done_test',
            'model'  => DeliveryNote::class,
        ]);

        $deliveryNote = DeliveryNote::create([
            'code'               => 'DN-MD-TEST-1',
            'delivery_date'      => now(),
            'reference_to_id'    => $permission->id,
            'referenceable_type' => SalesOrder::class,
            'referenceable_id'   => $salesOrder->id,
        ]);

        DeliveryNoteItem::create([
            'delivery_note_id'   => $deliveryNote->id,
            'item_id'            => $itemVariant->id,
            'referenceable_type' => SalesOrderItem::class,
            'referenceable_id'   => $soItem->id,
            'quantity'           => 5,
            'valuation_rates'    => [],
        ]);

        $deliveryNote->forceFill(['status' => [FormStatus::DELIVERED]])->saveQuietly();

        // Hubungkan DeliveryNote ke SalesOrder lewat ModelConnection -- ini yg
        // dibaca markDone() utk menghitung deliveredQty (bukan referenceable
        // langsung), meniru SalesOrderService::syncItems()/markDone().
        ModelConnection::create([
            'model_type'     => SalesOrder::class,
            'model_id'       => $salesOrder->id,
            'reference_type' => DeliveryNote::class,
            'reference_id'   => $deliveryNote->id,
        ]);

        // Faktur batal tidak membuat jumlahnya cocok.
        $this->connectInvoice($salesOrder, $soItem, FormStatus::CANCELED);

        // Tidak ada faktur yang berlaku -> billedQty = 0,
        // deliveredQty = 5 -> mismatch.
        $service = app(SalesOrderService::class);
        // Barang yang sudah dihapus tetap bernama.
        DB::table('item_variants')->where('id', $itemVariant->id)->update(['deleted_at' => now()]);

        try {
            $service->markDone($salesOrder->fresh());
            $this->fail('Expected ValidationException was not thrown (delivered != billed sengaja dibuat mismatch).');
        } catch (ValidationException $e) {
            $this->assertSame(__('core/reconcile.mismatch'), array_values($e->errors())[0][0]);
            $mismatches = json_decode($e->errors()['mismatches'][0] ?? '[]', true);
            $this->assertCount(1, $mismatches);
            $mismatch = $mismatches[0];

            $this->assertIsString($mismatch['item_name'] ?? null);
            $this->assertNotSame(
                '',
                trim((string) ($mismatch['item_name'] ?? '')),
                'item_name tidak boleh kosong -- ItemVariant tidak punya kolom `name`.',
            );
            $this->assertStringContainsString(
                $itemVariant->code,
                $mismatch['item_name'],
                'item_name harus memuat kode item (ItemVariant::code).',
            );
            $this->assertStringContainsString(
                $itemVariant->item_name,
                $mismatch['item_name'],
                'item_name harus memuat nama item (ItemVariant::item_name).',
            );
            $this->assertEquals(5, $mismatch['delivered_qty']);
            $this->assertEquals(0, $mismatch['billed_qty']);
        }
    }

    public function test_mark_done_completes_an_order_counting_only_documents_in_effect(): void {
        Auth::login($this->makeUser());
        $salesOrder = SalesOrder::create(['code' => 'SO-MD-TEST-2', 'date' => now()]);
        $soItem     = $salesOrder->items()->create(['item_id' => ItemVariantFactory::new()->create()->id, 'quantity' => 5, 'price' => 0]);
        $this->connectInvoice($salesOrder, $soItem, FormStatus::UNPAID);
        $this->connectInvoice($salesOrder, $soItem, FormStatus::CANCELED);
        $permission   = Permission::create(['module' => 'inventory', 'name' => 'delivery_note_mark_done_ok', 'model' => DeliveryNote::class]);
        $deliveryNote = DeliveryNote::create(['code' => 'DN-MD-TEST-2', 'delivery_date' => now(), 'reference_to_id' => $permission->id, 'referenceable_type' => SalesOrder::class, 'referenceable_id' => $salesOrder->id]);
        DeliveryNoteItem::create(['delivery_note_id' => $deliveryNote->id, 'item_id' => $soItem->item_id, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $soItem->id, 'quantity' => 5, 'valuation_rates' => []]);
        $deliveryNote->forceFill(['status' => [FormStatus::DELIVERED]])->saveQuietly();
        ModelConnection::create(['model_type' => SalesOrder::class, 'model_id' => $salesOrder->id, 'reference_type' => DeliveryNote::class, 'reference_id' => $deliveryNote->id]);

        $salesOrder->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::TO_BILL]])->saveQuietly();

        app(SalesOrderService::class)->markDone($salesOrder->fresh());

        $this->assertContains(FormStatus::COMPLETED, $salesOrder->fresh()->status);

        app(SalesOrderService::class)->reopen($salesOrder->fresh());
        $status = $salesOrder->fresh()->status;
        $this->assertNotContains(FormStatus::COMPLETED, $status);

        // Dokumen menunggu persetujuan menolak Tandai Selesai dan disebut dalam pesan.
        $this->connectInvoice($salesOrder, $soItem, FormStatus::NEED_APPROVAL);
        try {
            app(SalesOrderService::class)->markDone($salesOrder->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(__('core/reconcile.document.invoice'), $e->errors()['status'][0]);
        }

        $note = DeliveryNote::factory()->create(['referenceable_type' => SalesOrder::class, 'referenceable_id' => $salesOrder->id]);
        $note->forceFill(['code' => 'DN-OPEN', 'status' => [FormStatus::DRAFT]])->saveQuietly();
        try {
            app(SalesOrderService::class)->markDone($salesOrder->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('DN-OPEN', $e->errors()['status'][0]);
        }

        // Pesanan batal ditolak.
        $salesOrder->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        try {
            app(SalesOrderService::class)->markDone($salesOrder->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame(__('core/reconcile.order_not_in_effect'), $e->errors()['status'][0]);
        }
    }

    /** Jasa tidak pernah punya Delivery Note; barang stok tetap harus dikirim sebanyak yang ditagih. */
    public function test_mark_done_accepts_a_billed_service_row_but_not_an_undelivered_stock_row(): void {
        Auth::login($this->makeUser());
        $order = function (bool $stock): SalesOrder {
            $variant = ItemVariantFactory::new()->create(['is_stock_item' => $stock]);
            $order   = SalesOrder::create(['code' => 'SO-MD-SVC-' . (int) $stock, 'date' => now()]);
            $row     = $order->items()->create(['item_id' => $variant->id, 'quantity' => 5, 'price' => 0]);
            $this->connectInvoice($order, $row, FormStatus::UNPAID);
            $order->forceFill(['status' => [FormStatus::TO_BILL]])->saveQuietly();

            return $order;
        };

        $service = $order(false);
        app(SalesOrderService::class)->markDone($service->fresh());
        $this->assertContains(FormStatus::COMPLETED, $service->fresh()->status);

        $this->expectException(ValidationException::class);
        app(SalesOrderService::class)->markDone($order(true)->fresh());
    }

    /** Barang di luar SO: aturan yang sama dengan PO (keputusan pemilik produk 31 Desember 2026). */
    public function test_mark_done_counts_goods_outside_the_order(): void {
        Auth::login($this->makeUser());
        $stock      = ItemVariantFactory::new()->create(['item_id' => Item::factory()->create(['is_fixed_asset' => false])->id, 'is_stock_item' => true]);
        $service    = ItemVariantFactory::new()->create(['item_id' => Item::factory()->create(['is_fixed_asset' => false])->id, 'is_stock_item' => false]);
        $asset      = Asset::factory()->create();
        $salesOrder = SalesOrder::create(['code' => 'SO-MD-OFF', 'date' => now()]);
        $open       = fn () => $salesOrder->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::TO_BILL]])->saveQuietly();
        $open();
        $note = DeliveryNote::factory()->create(['referenceable_type' => SalesOrder::class, 'referenceable_id' => $salesOrder->id]);
        $note->forceFill(['status' => [FormStatus::DELIVERED]])->saveQuietly();
        $invoice = SalesInvoice::factory()->create(['date' => now(), 'sales_order_id' => $salesOrder->id]);
        $invoice->forceFill(['status' => [FormStatus::UNPAID]])->saveQuietly();
        $deliver    = fn (array $row) => DeliveryNoteItem::create(['delivery_note_id' => $note->id, 'valuation_rates' => [], ...$row]);
        $bill       = fn (array $row) => SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'discount_amount' => 0, ...$row]);
        $mismatches = function () use ($salesOrder): array {
            try {
                app(SalesOrderService::class)->markDone($salesOrder->fresh());
            } catch (ValidationException $e) {
                return json_decode($e->errors()['mismatches'][0] ?? '[]', true);
            }

            return [];
        };

        // Jasa: difaktur tanpa dikirim lolos; dikirim melebihi difaktur menahan.
        $bill(['item_id' => $service->id, 'quantity' => 1]);
        $this->assertSame([], $mismatches());
        $this->assertContains(FormStatus::COMPLETED, $salesOrder->fresh()->status);
        $open();
        $extra = $deliver(['item_id' => $service->id, 'quantity' => 2]);
        $this->assertSame("{$service->code} - {$service->item_name}", $mismatches()[0]['item_name']);
        $extra->delete();

        // Barang stok: dua arah, dalam satuan dasar.
        $deliver(['item_id' => $stock->id, 'quantity' => 1, 'conversion_factor' => 12]);
        $this->assertCount(1, $mismatches());
        $billed = $bill(['item_id' => $stock->id, 'quantity' => 12]);
        $this->assertSame([], $mismatches());
        $open();
        $billed->update(['quantity' => 13]);
        $this->assertCount(1, $mismatches());
        $billed->update(['quantity' => 12]);

        // Aset: dikirim belum difaktur menahan.
        $deliver(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        $this->assertSame("{$asset->code} - {$asset->asset_name}", $mismatches()[0]['item_name']);
        $bill(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        $this->assertSame([], $mismatches());
        $this->assertContains(FormStatus::COMPLETED, $salesOrder->fresh()->status);
    }

    public function test_sync_moves_the_outstanding_reservation_to_the_new_warehouse(): void {
        Auth::login($this->makeUser());
        $variant     = ItemVariantFactory::new()->create();
        [$from, $to] = [WarehouseFactory::new()->create(), WarehouseFactory::new()->create()];
        $salesOrder  = SalesOrder::create(['code' => 'SO-SYNC-WH', 'date' => now()]);
        $soItem      = $salesOrder->items()->create(['item_id' => $variant->id, 'quantity' => 10, 'delivered_quantity' => 4, 'price' => 0, 'source_warehouse_id' => $from->id]);
        $unit        = Unit::create(['code' => 'PCS-SYNC', 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit    = ItemUnit::create(['item_id' => $variant->item_id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $stock       = fn (string $warehouseId): Stock => Stock::query()->firstOrCreate(['item_variant_id' => $variant->id, 'warehouse_id' => $warehouseId], ['item_unit_id' => $itemUnit->id, 'conversion_factor' => 1, 'stock_queue' => []]);
        $stock($from->id)->updateDetails('increment', 'reservations', $salesOrder->code, 10);
        $stock($to->id);
        // Baris aset (tidak direservasi) di gudang tujuan tidak boleh ikut dihitung.
        $salesOrder->items()->create(['item_id' => $variant->id, 'asset_id' => Asset::factory()->create(['item_id' => $variant->item_id])->id, 'quantity' => 1, 'price' => 0, 'source_warehouse_id' => $to->id]);
        $permission   = Permission::create(['module' => 'inventory', 'name' => 'delivery_note_sync_wh', 'model' => DeliveryNote::class]);
        $deliveryNote = DeliveryNote::create(['code' => 'DN-SYNC-WH', 'delivery_date' => now(), 'reference_to_id' => $permission->id, 'referenceable_type' => SalesOrder::class, 'referenceable_id' => $salesOrder->id]);
        $row          = DeliveryNoteItem::create(['delivery_note_id' => $deliveryNote->id, 'item_id' => $variant->id, 'source_warehouse_id' => $to->id, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $soItem->id, 'quantity' => 4, 'valuation_rates' => []]);
        $deliveryNote->forceFill(['status' => [FormStatus::DELIVERED]])->saveQuietly();
        ModelConnection::create(['model_type' => SalesOrder::class, 'model_id' => $salesOrder->id, 'reference_type' => DeliveryNote::class, 'reference_id' => $deliveryNote->id]);

        $salesOrder->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::TO_BILL]])->saveQuietly();
        app(SalesOrderService::class)->syncItems($salesOrder->fresh());

        $held = fn (string $warehouseId): float => (float) ($stock($warehouseId)->details['reservations'][$salesOrder->code] ?? 0);
        $this->assertSame([0.0, 6.0], [$held($from->id), $held($to->id)]);
        $this->assertSame(4.0, (float) $row->fresh()->reservation_released);
    }

    private function connectInvoice(SalesOrder $salesOrder, SalesOrderItem $soItem, FormStatus $status): void {
        $invoice = SalesInvoice::factory()->create(['date' => now(), 'sales_order_id' => $salesOrder->id]);
        SalesInvoiceItem::factory()->create([
            'sales_invoice_id'    => $invoice->id,
            'sales_order_item_id' => $soItem->id,
            'quantity'            => 5,
            'discount_amount'     => 0,
        ]);
        $invoice->forceFill(['status' => [$status]])->saveQuietly();
        ModelConnection::create(['model_type' => SalesOrder::class, 'model_id' => $salesOrder->id, 'reference_type' => SalesInvoice::class, 'reference_id' => $invoice->id]);
    }
}
