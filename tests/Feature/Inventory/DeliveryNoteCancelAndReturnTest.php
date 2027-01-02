<?php

namespace Tests\Feature\Inventory;

use App\Enums\FormStatus;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\Customer;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Models\User\User;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Inventory\DeliveryNoteService;
use App\Services\Sales\InternalOrderService;
use App\Services\Sales\SalesOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\Support\InitsDependentTables;
use Tests\Support\RecordsRowLocks;
use Tests\TestCase;

/**
 * Pembatalan Delivery Note dan retur Delivery Note (keputusan pemilik produk 13 Desember 2026): pembatalan membalik stok,
 * layer FIFO, reservasi, delivered_quantity dan returned_quantity; ditolak bila ada faktur/retur aktif atau barang retur sudah
 * terpakai. Perbaikan retur: batas jumlah di server, satuan returned_quantity, layer retur sebagian, FIFO lintas layer.
 */
class DeliveryNoteCancelAndReturnTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RecordsRowLocks, RefreshDatabase;
    use InitsDependentTables;

    private DeliveryNoteService $service;

    protected function setUp(): void {
        parent::setUp();
        $this->initDependentTables();

        $this->setUpFinanceFixtures([DeliveryNote::class, InternalOrder::class, SalesOrder::class, SalesInvoice::class, StockLedgerEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, FiscalYear::class, FiscalPeriod::class]);
        Event::fake([DeliveryNoteGeneralLedgerPostingRequested::class]);
        $this->service = new DeliveryNoteService;
    }

    /**
     * @param  list<array{rate: float, quantity: float}>  $queue
     * @return array{variant: ItemVariant, warehouse: Warehouse, itemUnit: mixed, stock: Stock}
     */
    private function stocked(array $queue, ?string $reservationKey = null): array {
        $fixture = $this->makeInventoryFixture('CN-' . Str::random(4));
        $stock   = Stock::create([
            'item_variant_id'   => $fixture['variant']->id,
            'warehouse_id'      => $fixture['warehouse']->id,
            'conversion_factor' => 1,
            'item_unit_id'      => $fixture['itemUnit']->id,
            'quantity'          => array_sum(array_column($queue, 'quantity')),
            'stock_queue'       => $queue,
        ]);
        if ($reservationKey !== null) {
            $stock->updateDetails('increment', 'reservations', $reservationKey, array_sum(array_column($queue, 'quantity')));
        }

        return [...$fixture, 'stock' => $stock->fresh()];
    }

    private function internalOrder(): InternalOrder {
        return InternalOrder::create(['code' => 'IO-' . Str::random(5), 'date' => now(), 'created_by_id' => $this->user->id]);
    }

    private function orderItem(InternalOrder $order, array $fixture, float $quantity): InternalOrderItem {
        return InternalOrderItem::create([
            'internal_order_id' => $order->id,
            'item_id'           => $fixture['variant']->id,
            'quantity'          => $quantity,
        ]);
    }

    private function note(InternalOrder|SalesOrder $header, ?DeliveryNote $returnAgainst = null, ?string $date = null): DeliveryNote {
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert([
            'id'         => $permissionId, 'module' => 'inventory', 'name' => 'dn_cancel_' . Str::random(6), 'model' => DeliveryNote::class,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $id = (string) Str::ulid();
        DB::table('delivery_notes')->insert([
            'id'                 => $id,
            'code'               => 'DN-' . Str::random(5),
            'created_by_id'      => $this->user->id,
            'delivery_date'      => $date ?? now()->subDay(),
            'reference_to_id'    => $permissionId,
            'referenceable_type' => $header::class,
            'referenceable_id'   => $header->id,
            'return_against_id'  => $returnAgainst?->id,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        return DeliveryNote::withoutEvents(fn () => DeliveryNote::findOrFail($id));
    }

    private function line(DeliveryNote $note, array $fixture, float $quantity, ?object $source = null, ?DeliveryNoteItem $returnAgainstItem = null, float $conversionFactor = 1): DeliveryNoteItem {
        $id = (string) Str::ulid();
        DB::table('delivery_note_items')->insert([
            'id'                     => $id,
            'delivery_note_id'       => $note->id,
            'item_id'                => $fixture['variant']->id,
            'item_unit_id'           => $fixture['itemUnit']->id,
            'source_warehouse_id'    => $fixture['warehouse']->id,
            'referenceable_type'     => $source ? $source::class : null,
            'referenceable_id'       => $source?->id,
            'return_against_item_id' => $returnAgainstItem?->id,
            'quantity'               => $quantity,
            'conversion_factor'      => $conversionFactor,
            'valuation_rates'        => json_encode([]),
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);

        return DeliveryNoteItem::findOrFail($id);
    }

    private function approve(DeliveryNote $note): DeliveryNote {
        $this->service->onApproved($note->fresh());

        return $note->fresh();
    }

    /** @return array{0: DeliveryNote, 1: DeliveryNoteItem} */
    private function deliver(InternalOrder $order, array $fixture, InternalOrderItem $source, float $quantity): array {
        $note = $this->note($order);
        $line = $this->line($note, $fixture, $quantity, $source);

        return [$this->approve($note), $line->fresh()];
    }

    /** @return array{0: DeliveryNote, 1: DeliveryNoteItem} */
    private function giveBack(InternalOrder $order, DeliveryNote $origin, array $fixture, InternalOrderItem $source, DeliveryNoteItem $originLine, float $quantity, float $conversionFactor = 1): array {
        $note = $this->note($order, $origin);
        $line = $this->line($note, $fixture, $quantity, $source, $originLine, $conversionFactor);

        return [$this->approve($note), $line->fresh()];
    }

    private function stockOf(array $fixture): Stock {
        return Stock::where('item_variant_id', $fixture['variant']->id)->where('warehouse_id', $fixture['warehouse']->id)->firstOrFail();
    }

    /** @return list<array{0: float, 1: float}> [rate, quantity] tiap layer queue */
    private function queueOf(array $fixture): array {
        return array_map(fn (array $layer): array => [(float) $layer['rate'], (float) $layer['quantity']], $this->stockOf($fixture)->stock_queue);
    }

    private function assertMessage(string $key, callable $action): void {
        try {
            $action();
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    /**
     * Draft Delivery Note atas Internal Order yang sudah diajukan, siap diajukan lewat HTTP.
     *
     * @return array{0: DeliveryNote, 1: InternalOrder, 2: array<string, mixed>}
     */
    private function draftNoteForSubmit(): array {

        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]], $order->code);
        $source  = $this->orderItem($order, $fixture, 10);
        DB::table('internal_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::TO_DELIVER->value])]);
        $note = $this->note($order);
        $this->line($note, $fixture, 4, $source);
        DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([FormStatus::DRAFT->value]), 'branch_id' => $this->branch->id]);

        return [$note, $order, $fixture];
    }

    private function submitOverHttp(DeliveryNote $note): TestResponse {
        $permissions = [DeliveryNote::class => [0 => [['model' => DeliveryNote::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true, 'submit' => true]]]]];

        return $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->putJson(route('deliveryNotes.submit', $note->id));
    }

    #[Test]
    public function a_draft_note_of_a_canceled_order_cannot_be_submitted(): void {
        [$note, $order] = $this->draftNoteForSubmit();
        DB::table('internal_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $code = $note->fresh()->code;

        $this->actingAs($this->user);
        $this->assertMessage('status', fn () => $this->service->submit($note->fresh()));
        $this->assertSame($code, $note->fresh()->code);
    }

    #[Test]
    public function submitting_the_same_delivery_note_twice_moves_stock_once(): void {
        [$note, , $fixture] = $this->draftNoteForSubmit();

        $this->submitOverHttp($note)->assertRedirect();
        $this->submitOverHttp($note)->assertStatus(422)->assertJsonValidationErrors('status');

        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
    }

    #[Test]
    public function a_draft_whose_order_was_canceled_is_neither_submitted_nor_approved(): void {
        [$note, $order, $fixture] = $this->draftNoteForSubmit();
        DB::table('internal_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->submitOverHttp($note)->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertMessage('status', fn () => $this->service->onApproved($note->fresh()));

        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
    }

    #[Test]
    public function a_completed_sales_order_accepts_no_new_delivery(): void {
        $order = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now()]);
        DB::table('sales_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::COMPLETED->value])]);
        $note = $this->note($order);

        foreach (['submit', 'onApproved'] as $action) {
            try {
                $this->service->{$action}($note->fresh());
                $this->fail("Ekspektasi {$action} ditolak.");
            } catch (ValidationException $exception) {
                $this->assertSame(__('core/errors.source_completed'), $exception->errors()['status'][0] ?? null);
            }
        }
    }

    /** Retur sewa menaikkan `delivered_quantity`, jadi sisa kirim dihitung dari pengiriman bersih retur. */
    #[Test]
    public function rented_asset_can_be_sent_again_only_after_it_is_returned(): void {
        $order  = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now(), 'is_rent' => true]);
        $source = SalesOrderItem::create(['sales_order_id' => $order->id, 'asset_id' => Asset::factory()->create()->id, 'quantity' => 1, 'price' => 0]);
        $row    = fn (DeliveryNote $note, FormStatus $status, ?DeliveryNoteItem $origin = null): DeliveryNoteItem => tap(
            DeliveryNoteItem::create([
                'delivery_note_id'       => $note->id,
                'asset_id'               => $source->asset_id,
                'referenceable_type'     => SalesOrderItem::class,
                'referenceable_id'       => $source->id,
                'return_against_item_id' => $origin?->id,
                'quantity'               => 1,
                'valuation_rates'        => [],
            ]),
            fn () => DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([$status->value])]),
        );

        $delivery = $this->note($order);
        $sent     = $row($delivery, FormStatus::DELIVERED);
        $this->assertSame([$source->id => 0.0], $this->service->redeliverableQuantities($order->fresh()));

        $row($this->note($order, $delivery), FormStatus::RETURNED, $sent);
        $this->assertSame([$source->id => 1.0], $this->service->redeliverableQuantities($order->fresh()));

        // Retur sewa menaikkan `delivered_quantity`; dengan toleransi terisi pengiriman ulang tetap diterima.
        SalesSetting::current()->update(['over_delivery_tolerance_percent' => 0]);
        DB::table('sales_order_items')->where('id', $source->id)->update(['delivered_quantity' => 2]);
        $again = DeliveryNoteItem::create([
            'delivery_note_id'   => $this->note($order)->id,
            'asset_id'           => $source->asset_id,
            'referenceable_type' => SalesOrderItem::class,
            'referenceable_id'   => $source->id,
            'quantity'           => 1,
            'valuation_rates'    => [],
        ]);
        $this->assertSame([], $this->service->overDeliveryErrors(collect([$again->load('referenceable')])));
    }

    #[Test]
    public function a_return_into_another_warehouse_restores_the_reservation_at_the_order_warehouse(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]], $order->code);
        $source  = $this->orderItem($order, $fixture, 10);
        $source->update(['source_warehouse_id' => $fixture['warehouse']->id]);
        $other         = Warehouse::create(['branch_id' => $this->branch->id, 'name' => 'Gudang Retur', 'code' => 'GR-' . Str::random(4)]);
        [$note, $line] = $this->deliver($order, $fixture, $source, 4);
        $return        = $this->note($order, $note);
        $row           = $this->line($return, $fixture, 4, $source, $line);
        DB::table('delivery_note_items')->where('id', $row->id)->update(['source_warehouse_id' => $other->id]);
        $return = $this->approve($return);

        $returned = fn (): Stock => Stock::query()->where('warehouse_id', $other->id)->firstOrFail();
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $returned()->reserved_quantity, 0.0001);

        $this->service->cancel($return);

        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $returned()->quantity, 0.0001);
    }

    #[Test]
    public function cancelling_a_return_releases_nothing_when_the_return_restored_no_reservation(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 10]], $order->code);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 4);
        DB::table('internal_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::COMPLETED->value])]);
        [$return, $returnLine] = $this->giveBack($order, $note, $fixture, $source, $line, 4);
        $this->assertNotNull($returnLine->reservation_released);
        DB::table('internal_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::TO_DELIVER->value])]);

        $this->service->cancel($return);

        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
    }

    /** Retur disetujui selagi pesanan Selesai, lalu Buka Kembali memegang sisa 10: batal retur harus melepas 4 yang diretur. */
    #[Test]
    public function cancelling_a_return_after_the_order_was_reopened_leaves_the_undelivered_remainder(): void {
        $order   = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now()]);
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]], $order->code);
        $source  = SalesOrderItem::create([
            'sales_order_id'      => $order->id, 'item_id' => $fixture['variant']->id, 'item_unit_id' => $fixture['itemUnit']->id,
            'source_warehouse_id' => $fixture['warehouse']->id, 'quantity' => 10, 'price' => 0,
        ]);
        $note = $this->note($order);
        $line = $this->line($note, $fixture, 4, $source);
        $note = $this->approve($note);

        // Keadaan sesudah Tandai Selesai: status Selesai dan reservasi dilepas.
        DB::table('sales_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::COMPLETED->value])]);
        $this->stockOf($fixture)->updateDetails('decrement', 'reservations', $order->code, 6);
        $return = $this->note($order, $note);
        $this->line($return, $fixture, 4, $source->fresh(), $line->fresh());
        $return = $this->approve($return);
        $this->assertEqualsWithDelta(0.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);

        app(SalesOrderService::class)->reopen($order->fresh());
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);

        $this->service->cancel($return);

        $this->assertEqualsWithDelta(4.0, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
    }

    /** Dua retur sebelum Buka Kembali: yang kedua dibatalkan lebih dulu, pesanan terkirim penuh, reservasinya habis. */
    #[Test]
    public function cancelling_any_of_several_returns_after_reopening_leaves_no_stray_reservation(): void {
        $order   = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now()]);
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]], $order->code);
        $source  = SalesOrderItem::create([
            'sales_order_id'      => $order->id, 'item_id' => $fixture['variant']->id, 'item_unit_id' => $fixture['itemUnit']->id,
            'source_warehouse_id' => $fixture['warehouse']->id, 'quantity' => 10, 'price' => 0,
        ]);
        $send = function (float $quantity) use ($order, $fixture, $source): array {
            $note = $this->note($order);
            $line = $this->line($note, $fixture, $quantity, $source->fresh());

            return [$this->approve($note), $line];
        };
        [$note, $line] = $send(10);
        $giveBack      = function () use ($order, $note, $fixture, $source, $line): DeliveryNote {
            $return = $this->note($order, $note);
            $this->line($return, $fixture, 4, $source->fresh(), $line->fresh());

            return $this->approve($return);
        };
        $giveBack();
        $second = $giveBack();
        $send(4);
        $this->assertEqualsWithDelta(4.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);

        DB::table('sales_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::COMPLETED->value])]);
        $this->stockOf($fixture)->updateDetails('decrement', 'reservations', $order->code, 4);
        app(SalesOrderService::class)->reopen($order->fresh());
        $this->assertEqualsWithDelta(4.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);

        $this->service->cancel($second);

        $this->assertEqualsWithDelta(10.0, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
    }

    /** Kirim berlebih (12 dari 10) lalu dua retur: retur pertama tidak mencadangkan apa pun, tetapi batalnya tetap menutup sisa kirim. */
    #[Test]
    public function cancelling_the_return_of_an_over_delivery_leaves_no_stray_reservation(): void {
        SalesSetting::current()->update(['over_delivery_tolerance_percent' => 20]);
        $order   = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now()]);
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 20]], $order->code);
        $source  = SalesOrderItem::create([
            'sales_order_id'      => $order->id, 'item_id' => $fixture['variant']->id, 'item_unit_id' => $fixture['itemUnit']->id,
            'source_warehouse_id' => $fixture['warehouse']->id, 'quantity' => 10, 'price' => 0,
        ]);
        $held = (float) $this->stockOf($fixture)->reserved_quantity;
        $this->stockOf($fixture)->updateDetails('decrement', 'reservations', $order->code, $held - 10);
        $note     = $this->note($order);
        $line     = $this->line($note, $fixture, 12, $source);
        $note     = $this->approve($note);
        $giveBack = function () use ($order, $note, $fixture, $source, $line): DeliveryNote {
            $return = $this->note($order, $note);
            $this->line($return, $fixture, 2, $source->fresh(), $line->fresh());

            return $this->approve($return);
        };
        $first = $giveBack();
        $this->assertEqualsWithDelta(0.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
        $giveBack();
        $this->assertEqualsWithDelta(2.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);

        $this->service->cancel($first);

        $this->assertEqualsWithDelta(10.0, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->stockOf($fixture)->reserved_quantity, 0.0001);
    }

    #[Test]
    public function an_asset_service_line_cannot_be_returned(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 5]]);
        $source  = $this->orderItem($order, $fixture, 1);
        DB::table('internal_order_items')->where('id', $source->id)->update(['referenceable_type' => AssetService::class, 'referenceable_id' => (string) Str::ulid()]);
        $source        = $source->fresh();
        [$note, $line] = $this->deliver($order, $fixture, $source, 1);

        $return = $this->note($order, $note);
        $this->line($return, $fixture, 1, $source, $line);

        $this->assertMessage('items', fn () => $this->approve($return));
        $this->assertEqualsWithDelta(1.0, (float) $source->fresh()->delivered_quantity, 0.0001);

        // Saat simpan juga ditolak, walau baris retur tidak mengirim sumbernya.
        $data      = ['return_against' => ['id' => $note->id], 'items' => [['item' => ['id' => $fixture['variant']->id], 'quantity' => 1, 'return_against_item' => ['id' => $line->id]]]];
        $validator = ValidatorFacade::make($data, []);
        $request   = DeliveryNoteRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $request->withValidator($validator);
        $validator->passes();
        $this->assertContains(__('inventory/deliveryNote.service_line_cannot_be_returned'), $validator->errors()->get('items.0.return_against_item'));
    }

    #[Test]
    public function fifo_pick_crosses_layer_boundary_and_cancel_restores_stock_layers_reservation_and_delivered_quantity(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 5], ['rate' => 12, 'quantity' => 5]], $order->code);
        $source  = $this->orderItem($order, $fixture, 10);

        [$note, $line] = $this->deliver($order, $fixture, $source, 8);

        // 5 x 10 + 3 x 12 = 86 (bukan 8 x 10 = 80), sisa queue 2 x 12 sesuai stok.
        $this->assertEqualsWithDelta(86.0, (float) array_sum(array_map(fn (array $l): float => $l['rate'] * $l['quantity'], $line->valuation_rates)), 0.0001);
        $this->assertSame([[12.0, 2.0]], $this->queueOf($fixture));
        $this->assertEqualsWithDelta(2.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertEqualsWithDelta(8.0, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertEqualsWithDelta(2.0, (float) ($this->stockOf($fixture)->details['reservations'][$order->code] ?? 0), 0.0001);

        $this->service->cancel($note->fresh());

        $this->assertSame([FormStatus::CANCELED], $note->fresh()->status);
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertSame([[10.0, 5.0], [12.0, 5.0]], $this->queueOf($fixture));
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->details['reservations'][$order->code], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertSame(0, StockLedgerEntry::count());
    }

    #[Test]
    public function cancel_is_idempotent_and_a_draft_delivery_note_has_no_stock_effect(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 5]]);
        $source  = $this->orderItem($order, $fixture, 5);
        $draft   = $this->note($order);
        $this->line($draft, $fixture, 2, $source);

        $this->service->cancel($draft->fresh());

        $this->assertSame([FormStatus::CANCELED], $draft->fresh()->status);
        $this->assertEqualsWithDelta(5.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $source->fresh()->delivered_quantity, 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_while_an_active_return_exists_and_changes_nothing(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 4);
        [$return]      = $this->giveBack($order, $note, $fixture, $source, $line, 1);

        $this->assertMessage('status', fn () => $this->service->cancel($note->fresh()));

        $this->assertNotContains(FormStatus::CANCELED, $note->fresh()->status);
        $this->assertEqualsWithDelta(7.0, (float) $this->stockOf($fixture)->quantity, 0.0001);

        // Retur dibatalkan lebih dulu, baru dokumen asal boleh dibatalkan.
        $this->service->cancel($return);
        $this->service->cancel($note->fresh());
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertSame([[10.0, 10.0]], $this->queueOf($fixture));
    }

    #[Test]
    public function cancel_is_rejected_while_an_active_sales_invoice_bills_the_delivered_order_row(): void {
        $fixture  = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $customer = Customer::query()->create(['name' => 'Pelanggan', 'is_disabled' => false]);
        $order    = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now(), 'customer_id' => $customer->id, 'created_by_id' => $this->user->id]);
        $source   = SalesOrderItem::create(['sales_order_id' => $order->id, 'item_id' => $fixture['variant']->id, 'quantity' => 10, 'price' => 0]);

        $note = $this->note($order);
        $this->line($note, $fixture, 4, $source);
        $note = $this->approve($note);

        $invoice = SalesInvoice::create(['date' => now(), 'amount' => 100, 'paid_amount' => 0, 'status' => [FormStatus::UNPAID], 'branch_id' => $this->branch->id, 'code' => 'SI-' . Str::random(5), 'sales_order_id' => $order->id]);
        SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'sales_order_item_id' => $source->id, 'quantity' => 4]);

        $this->assertMessage('status', fn () => $this->service->cancel($note->fresh()));
        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->quantity, 0.0001);

        DB::table('sales_invoices')->where('id', $invoice->id)->update(['status' => json_encode([FormStatus::CANCELED->value]), 'canceled_at' => now()]);

        $this->service->cancel($note->fresh());
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
    }

    #[Test]
    public function return_prefill_carries_the_item_of_the_source_line(): void {
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $order   = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now(), 'created_by_id' => $this->user->id]);
        $source  = SalesOrderItem::create(['sales_order_id' => $order->id, 'item_id' => $fixture['variant']->id, 'quantity' => 1, 'price' => 0]);
        $note    = $this->note($order);
        $this->line($note, $fixture, 1, $source);
        DB::table('delivery_notes')->where('id', $note->id)->update(['branch_id' => $this->branch->id]);
        $permissions = [DeliveryNote::class => [0 => [['model' => DeliveryNote::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true]]]]];
        // SQLite tidak punya `json_overlaps` yang dipakai halaman ini.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);

        $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->get(route('deliveryNotes.create', ['ref' => "deliveryNote/{$note->id}"]))
            ->assertInertia(fn ($page) => $page
                ->where('defaultData.items.0.referenceable.item.id', $fixture['variant']->id)
                // Faktor satuan ikut diisikan agar batas jumlah tetap benar saat satuan baris diganti.
                ->has('defaultData.items.0.conversion_factor')
                ->has('defaultData.items.0.required_conversion_factor'));
    }

    #[Test]
    public function delivered_quantity_is_kept_in_the_source_line_unit(): void {
        // Pesanan 1 lusin, baris Delivery Note diganti ke 1 pcs: baru 1/12 lusin terkirim.
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 12]], $order->code);
        $source  = $this->orderItem($order, $fixture, 1);
        $source->update(['conversion_factor' => 12]);

        [$note] = $this->deliver($order, $fixture, $source, 1);

        $this->assertEqualsWithDelta(1 / 12, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertEqualsWithDelta(11.0, (float) $this->stockOf($fixture)->quantity, 0.0001);

        $this->service->cancel($note->fresh());
        $this->assertEqualsWithDelta(0.0, (float) $source->fresh()->delivered_quantity, 0.0001);
    }

    #[Test]
    public function partial_return_puts_back_only_the_returned_share_of_the_origin_layers(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 5], ['rate' => 12, 'quantity' => 5]], $order->code);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 8);

        [$first, $firstLine] = $this->giveBack($order, $note, $fixture, $source, $line, 6);
        // 5 x 10 + 1 x 12 = 62, bukan seluruh nilai asal (86).
        $this->assertEqualsWithDelta(62.0, (float) array_sum(array_map(fn (array $l): float => $l['rate'] * $l['quantity'], $firstLine->valuation_rates)), 0.0001);
        $this->assertEqualsWithDelta(6.0, (float) $line->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(8.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertEqualsWithDelta(2.0, (float) $source->fresh()->delivered_quantity, 0.0001);

        [, $secondLine] = $this->giveBack($order, $note, $fixture, $source, $line, 2);
        // Sisa layer asal: 2 x 12 = 24.
        $this->assertEqualsWithDelta(24.0, (float) array_sum(array_map(fn (array $l): float => $l['rate'] * $l['quantity'], $secondLine->valuation_rates)), 0.0001);

        // Batas jumlah retur diperiksa di server saat approve (tanpa efek samping).
        $over = $this->note($order, $note);
        $this->line($over, $fixture, 1, $source, $line);
        $this->assertMessage('items', fn () => $this->approve($over));
        $this->assertEqualsWithDelta(8.0, (float) $line->fresh()->returned_quantity, 0.0001);

        // Retur pertama dibatalkan: kapasitas layernya bebas lagi untuk retur berikutnya.
        $this->service->cancel($first);
        $this->assertEqualsWithDelta(2.0, (float) $line->fresh()->returned_quantity, 0.0001);
        [, $thirdLine] = $this->giveBack($order, $note, $fixture, $source, $line, 6);
        $this->assertEqualsWithDelta(62.0, (float) array_sum(array_map(fn (array $l): float => $l['rate'] * $l['quantity'], $thirdLine->valuation_rates)), 0.0001);
    }

    #[Test]
    public function returned_quantity_is_kept_in_the_origin_line_unit_not_the_stock_unit(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 20]]);
        $source  = $this->orderItem($order, $fixture, 10);
        $note    = $this->note($order);
        $origin  = $this->line($note, $fixture, 3, $source, null, 2.0);
        $note    = $this->approve($note);
        $this->assertEqualsWithDelta(14.0, (float) $this->stockOf($fixture)->quantity, 0.0001);

        $this->assertEqualsWithDelta(6.0, (float) $source->fresh()->delivered_quantity, 0.0001);

        $this->giveBack($order, $note, $fixture, $source, $origin->fresh(), 1, 2.0);

        $this->assertEqualsWithDelta(1.0, (float) $origin->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(2.0, (float) $origin->fresh()->unreturned_quantity, 0.0001);
        $this->assertEqualsWithDelta(16.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) $source->fresh()->delivered_quantity, 0.0001);
    }

    #[Test]
    public function cancelling_a_return_reverses_stock_layers_reservation_and_returned_quantity(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 5], ['rate' => 12, 'quantity' => 5]], $order->code);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 8);
        [$return]      = $this->giveBack($order, $note, $fixture, $source, $line, 6);
        $this->assertEqualsWithDelta(8.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $reservationAfterReturn = (float) $this->stockOf($fixture)->details['reservations'][$order->code];

        $this->service->cancel($return);

        $this->assertSame([FormStatus::CANCELED], $return->fresh()->status);
        $this->assertEqualsWithDelta(2.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertSame([[12.0, 2.0]], $this->queueOf($fixture));
        $this->assertEqualsWithDelta(0.0, (float) $line->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(8.0, (float) $source->fresh()->delivered_quantity, 0.0001);
        $this->assertEqualsWithDelta($reservationAfterReturn - 6.0, (float) ($this->stockOf($fixture)->details['reservations'][$order->code] ?? 0), 0.0001);
        $this->assertSame(0, DB::table('stock_return_applications')->whereNull('reversed_at')->count());

        // Jumlah itu dapat diretur lagi.
        [, $again] = $this->giveBack($order, $note, $fixture, $source, $line->fresh(), 8);
        $this->assertEqualsWithDelta(86.0, (float) array_sum(array_map(fn (array $l): float => $l['rate'] * $l['quantity'], $again->valuation_rates)), 0.0001);
    }

    #[Test]
    public function cancelling_a_return_is_rejected_when_the_returned_goods_were_already_delivered_again(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 5], ['rate' => 12, 'quantity' => 5]]);
        $source        = $this->orderItem($order, $fixture, 20);
        [$note, $line] = $this->deliver($order, $fixture, $source, 8);
        [$return]      = $this->giveBack($order, $note, $fixture, $source, $line, 6);
        $this->deliver($order, $fixture, $source, 8);
        $this->assertEqualsWithDelta(0.0, (float) $this->stockOf($fixture)->quantity, 0.0001);

        $this->assertMessage('status', fn () => $this->service->cancel($return->fresh()));

        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
        $this->assertEqualsWithDelta(6.0, (float) $line->fresh()->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_when_the_document_date_is_in_a_closed_period(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source  = $this->orderItem($order, $fixture, 10);
        $date    = now()->subDays(35)->toDateString();
        $periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subDays(35)->year, now()->year]) as $year) {
            $periods->generateYear($year);
        }

        $note = $this->note($order, null, $date);
        $this->line($note, $fixture, 3, $source);
        $note = $this->approve($note);

        $this->enforceClosedPeriod($date);

        $this->assertMessage('status', fn () => $this->service->cancel($note->fresh()));
        $this->assertEqualsWithDelta(7.0, (float) $this->stockOf($fixture)->quantity, 0.0001);

        // Periode soft closed tidak menghalangi pembatalan, tanpa izin khusus (keputusan 26 Desember 2026, no. 22).
        $periods->resolve($periods->bookingDate($date))->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->service->cancel($note->fresh());
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
    }

    #[Test]
    public function cancel_restores_only_the_reservation_that_was_released_and_never_more_than_the_open_order(): void {
        SalesSetting::current()->update(['over_delivery_tolerance_percent' => 50]);
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 20]], $order->code);
        // Reservasi 20 dipecah: pesanan 10 saja yang dicadangkan.
        $this->stockOf($fixture)->updateDetails('decrement', 'reservations', $order->code, 10);
        $source = $this->orderItem($order, $fixture, 10);

        [$first]  = $this->deliver($order, $fixture, $source, 6);
        [$second] = $this->deliver($order, $fixture, $source, 6);
        $this->assertEqualsWithDelta(0.0, (float) ($this->stockOf($fixture)->details['reservations'][$order->code] ?? 0), 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) DB::table('delivery_note_items')->where('delivery_note_id', $second->id)->value('reservation_released'), 0.0001);

        $this->service->cancel($first->fresh());

        // Sisa pesanan 4, bukan 6 (jumlah yang dikirim DN pertama).
        $this->assertEqualsWithDelta(4.0, (float) $this->stockOf($fixture)->details['reservations'][$order->code], 0.0001);
        $this->assertEqualsWithDelta(6.0, (float) $source->fresh()->delivered_quantity, 0.0001);
    }

    #[Test]
    public function cancel_does_not_invent_a_reservation_when_the_delivery_warehouse_had_none(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source  = $this->orderItem($order, $fixture, 10);
        [$note]  = $this->deliver($order, $fixture, $source, 4);
        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertSame([[10.0, 6.0]], $this->queueOf($fixture));

        $this->service->cancel($note->fresh());

        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertSame([[10.0, 10.0]], $this->queueOf($fixture));
        $this->assertSame([], (array) ($this->stockOf($fixture)->details['reservations'] ?? []));
    }

    #[Test]
    public function cancel_is_rejected_for_a_rental_asset_line(): void {
        $customer = Customer::query()->create(['name' => 'Pelanggan', 'is_disabled' => false]);
        $order    = SalesOrder::create(['code' => 'SO-' . Str::random(5), 'date' => now(), 'customer_id' => $customer->id, 'created_by_id' => $this->user->id, 'is_rent' => true]);
        $fixture  = $this->stocked([['rate' => 10, 'quantity' => 1]]);
        $source   = SalesOrderItem::create(['sales_order_id' => $order->id, 'item_id' => $fixture['variant']->id, 'quantity' => 1, 'price' => 0]);
        $asset    = Asset::factory()->create();

        $note = $this->note($order);
        $line = $this->line($note, $fixture, 1, $source);
        DB::table('delivery_note_items')->where('id', $line->id)->update(['asset_id' => $asset->id]);
        DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([FormStatus::DELIVERED->value])]);

        $this->assertMessage('status', fn () => $this->service->cancel($note->fresh()));
        $this->assertNotContains(FormStatus::CANCELED, $note->fresh()->status);
    }

    #[Test]
    public function approving_a_return_against_a_document_that_is_not_delivered_is_rejected(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source  = $this->orderItem($order, $fixture, 10);
        $origin  = $this->note($order);
        $line    = $this->line($origin, $fixture, 4, $source);

        $return = $this->note($order, $origin);
        $this->line($return, $fixture, 1, $source, $line);

        $this->assertMessage('items', fn () => $this->approve($return));
        $this->assertEqualsWithDelta(10.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $line->fresh()->returned_quantity, 0.0001);
    }

    #[Test]
    public function cancelling_a_return_whose_layer_was_revalued_gets_the_specific_message(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 5]]);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 5);
        [$return]      = $this->giveBack($order, $note, $fixture, $source, $line, 5);

        $stock                                 = $this->stockOf($fixture);
        $queue                                 = $stock->stock_queue;
        $queue[array_key_last($queue)]['rate'] = 11;
        $stock->update(['stock_queue' => $queue]);

        try {
            $this->service->cancel($return->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('inventory/deliveryNote.cancel_return_layer_changed'), $exception->errors()['status'][0]);
        }
        $this->assertEqualsWithDelta(5.0, (float) $line->fresh()->returned_quantity, 0.0001);
    }

    #[Test]
    public function cancel_is_rejected_for_a_return_that_contains_an_asset_line(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 5]]);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 2);
        $asset         = Asset::factory()->create();

        $return = $this->note($order, $note);
        $row    = $this->line($return, $fixture, 1, $source, $line);
        DB::table('delivery_note_items')->where('id', $row->id)->update(['asset_id' => $asset->id]);
        DB::table('delivery_notes')->where('id', $return->id)->update(['status' => json_encode([FormStatus::RETURNED->value])]);

        $this->assertMessage('status', fn () => $this->service->cancel($return->fresh()));
        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
    }

    #[Test]
    public function reservation_restore_converts_the_line_unit_to_the_stock_unit(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 20]], $order->code);
        $source  = $this->orderItem($order, $fixture, 5);
        // Baris pesanan dan baris kirim bersatuan isi 2: pesanan 10 unit stok, kirim 6.
        $source->update(['conversion_factor' => 2]);
        $note = $this->note($order);
        $this->line($note, $fixture, 3, $source, null, 2.0);
        $note = $this->approve($note);
        $this->assertEqualsWithDelta(14.0, (float) ($this->stockOf($fixture)->details['reservations'][$order->code] ?? 0), 0.0001);

        $this->service->cancel($note->fresh());

        $this->assertEqualsWithDelta(20.0, (float) $this->stockOf($fixture)->details['reservations'][$order->code], 0.0001);
    }

    #[Test]
    public function delivered_quantity_follows_the_order_line_unit_across_delivery_and_cancel(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 30]]);
        $source  = $this->orderItem($order, $fixture, 1);
        DB::table('internal_order_items')->where('id', $source->id)->update(['conversion_factor' => 12]);
        $source = $source->fresh();

        $notes = [];
        foreach ([1, 2, 3] as $ignored) {
            $note = $this->note($order);
            $this->line($note, $fixture, 4, $source);
            $notes[] = $this->approve($note);
        }
        // Tiga kali 4 pcs = tepat 1 box.
        $this->assertSame(1.0, (float) $source->fresh()->delivered_quantity);

        $this->service->cancel($notes[0]->fresh());
        $this->assertEqualsWithDelta(2 / 3, (float) $source->fresh()->delivered_quantity, 0.0001);
    }

    #[Test]
    public function request_rejects_a_return_against_a_delivery_note_that_is_not_delivered(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 4);

        $errors = function () use ($note, $line, $fixture): array {
            $data = ['items' => [[
                'id'                  => (string) Str::ulid(),
                'item'                => ['id' => $fixture['variant']->id],
                'quantity'            => 1,
                'source_warehouse'    => ['id' => $fixture['warehouse']->id],
                'unit'                => ['id' => $fixture['itemUnit']->id],
                'return_against_item' => ['id' => $line->id],
            ]], 'return_against' => ['id' => $note->id]];
            $validator = ValidatorFacade::make($data, ['items.*.quantity' => ['nullable', 'numeric']]);
            $request   = DeliveryNoteRequest::create('/', 'POST', $data);
            $request->setContainer(app());
            $request->withValidator($validator);
            $validator->passes();

            return $validator->errors()->toArray();
        };

        $this->assertArrayNotHasKey('return_against.id', $errors());
        DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([FormStatus::DRAFT->value])]);
        $this->assertArrayHasKey('return_against.id', $errors());
    }

    private function enforceClosedPeriod(string $date): void {
        $periods = app(FiscalPeriodService::class);
        $period  = $periods->resolve($periods->bookingDate($date));
        $this->assertNotNull($period);
        $this->switchPeriodEnforcement();
        $period->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
    }

    #[Test]
    public function request_rejects_a_return_row_over_the_remaining_returnable_quantity(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source        = $this->orderItem($order, $fixture, 10);
        [$note, $line] = $this->deliver($order, $fixture, $source, 4);

        $row = fn (float $quantity): array => [
            'id'                  => (string) Str::ulid(),
            'item'                => ['id' => $fixture['variant']->id],
            'quantity'            => $quantity,
            'source_warehouse'    => ['id' => $fixture['warehouse']->id],
            'unit'                => ['id' => $fixture['itemUnit']->id],
            'return_against_item' => ['id' => $line->id],
        ];
        $validate = function (array $items) use ($note) {
            $data      = ['items' => $items, 'return_against' => ['id' => $note->id]];
            $validator = ValidatorFacade::make($data, ['items.*.quantity' => ['nullable', 'numeric']]);
            $request   = DeliveryNoteRequest::create('/', 'POST', $data);
            $request->setContainer(app());
            $request->withValidator($validator);
            $validator->passes();

            return $validator;
        };

        $this->assertArrayNotHasKey('items.0.quantity', $validate([$row(4)])->errors()->toArray());
        $this->assertArrayHasKey('items.0.quantity', $validate([$row(5)])->errors()->toArray());
    }

    private function cancelInternalOrderOverHttp(InternalOrder $order): TestResponse {
        $permissions = [InternalOrder::class => [0 => [['model' => InternalOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'cancel' => true]]]]];

        return $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->putJson(route('internalOrders.cancel', $order->id));
    }

    #[Test]
    public function an_internal_order_with_an_active_delivery_note_cannot_be_canceled(): void {
        [$note, $order] = $this->draftNoteForSubmit();
        DB::table('internal_orders')->where('id', $order->id)->update(['branch_id' => $this->branch->id]);
        DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([FormStatus::DELIVERED->value])]);

        $this->cancelInternalOrderOverHttp($order)->assertStatus(422)->assertJsonPath('message', SourceDocumentGuard::dependentsMessage($order->fresh()));
        $this->assertContains(FormStatus::TO_DELIVER, (array) $order->fresh()->status);

        DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->cancelInternalOrderOverHttp($order)->assertRedirect();
        $this->assertContains(FormStatus::CANCELED, (array) $order->fresh()->status);
    }

    #[Test]
    public function amending_a_delivery_note_does_not_copy_processing_markers(): void {
        [$note] = $this->draftNoteForSubmit();
        DB::table('delivery_note_items')->where('delivery_note_id', $note->id)->update(['processed_at' => now(), 'returned_quantity' => 1]);
        DB::table('delivery_notes')->where('id', $note->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $revision = DeliveryNote::findOrFail($note->id)->amend();

        $line = DB::table('delivery_note_items')->where('delivery_note_id', $revision->id)->first();
        $this->assertNull($line->processed_at);
        $this->assertEqualsWithDelta(0.0, (float) $line->returned_quantity, 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) $line->quantity, 0.0001);
    }

    #[Test]
    public function submitting_keeps_other_users_drafts_and_rejects_the_one_that_exceeds_the_order(): void {
        [$note, $order, $fixture] = $this->draftNoteForSubmit();
        $source                   = InternalOrderItem::query()->where('internal_order_id', $order->id)->firstOrFail();
        $other                    = $this->note($order);
        $this->line($other, $fixture, 8, $source);
        DB::table('delivery_notes')->where('id', $other->id)->update(['status' => json_encode([FormStatus::DRAFT->value]), 'branch_id' => $this->branch->id, 'created_by_id' => User::factory()->create()->id]);

        $this->submitOverHttp($note)->assertRedirect();
        $this->assertSame('["draft"]', DB::table('delivery_notes')->where('id', $other->id)->value('status'));

        // Pesanan 10, sudah terkirim 4: 8 berikutnya berlebih.
        $this->submitOverHttp($other)->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertEqualsWithDelta(6.0, (float) $this->stockOf($fixture)->quantity, 0.0001);
    }

    #[Test]
    public function the_cancel_route_locks_the_order_header_before_the_delivery_note(): void {
        [$note, $order] = $this->draftNoteForSubmit();
        $this->submitOverHttp($note)->assertRedirect();

        $log = $this->recordRowLocks(fn () => $this->cancelOverHttp(DeliveryNote::class, 'deliveryNotes', $note->id)->assertRedirect());

        $this->assertLessThan($this->firstTouch($log, 'delivery_notes', $note->id), $this->firstTouch($log, 'internal_orders', $order->id));
    }

    #[Test]
    public function internal_order_status_locks_the_header_first_and_keeps_statuses_written_by_others(): void {
        $order   = $this->internalOrder();
        $fixture = $this->stocked([['rate' => 10, 'quantity' => 5]]);
        $this->orderItem($order, $fixture, 5);
        $stale = $order->fresh();
        DB::table('internal_orders')->where('id', $order->id)->update(['status' => json_encode([FormStatus::TO_DELIVER->value, FormStatus::CLOSED->value])]);

        $log = $this->recordRowLocks(fn () => app(InternalOrderService::class)->updateInternalOrderStatus($stale));

        $this->assertLessThan($this->firstTouch($log, 'internal_order_items', $order->id), $this->firstTouch($log, 'internal_orders', $order->id));
        $this->assertContains(FormStatus::CLOSED, $order->fresh()->status);
    }

    #[Test]
    public function a_return_pointing_at_another_order_line_than_the_delivery_is_rejected(): void {
        $order         = $this->internalOrder();
        $fixture       = $this->stocked([['rate' => 10, 'quantity' => 10]]);
        $source        = $this->orderItem($order, $fixture, 5);
        $other         = $this->orderItem($order, $fixture, 5);
        [$note, $line] = $this->deliver($order, $fixture, $source, 4);

        $this->assertMessage('items', fn () => $this->giveBack($order, $note, $fixture, $other, $line, 1));

        $this->assertEqualsWithDelta(0.0, (float) $other->fresh()->delivered_quantity, 0.0001);
    }
}
