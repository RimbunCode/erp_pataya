<?php

namespace Tests\Feature;

use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\Sales\RentalDurationService;
use App\Utils;
use Carbon\Carbon;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Menguji logic mapping item rental di SalesInvoiceController::create() (baris ~90-107)
 * secara terisolasi -- BUKAN lewat HTTP request penuh, karena controller memanggil query
 * `whereRaw('json_overlaps(...)')` (baris ~47) yang MySQL-only dan tidak didukung SQLite
 * (test environment project ini). Ini bug infrastruktur test pre-existing, di luar scope
 * spec rental-actual-duration -- lihat catatan yang sama di spec invoice-dpp-adjustment
 * soal SalesOrderFactory usang dan MySQL80 zombie.
 *
 * Test ini mereplikasi persis logic mapping (bukan memanggil method controller), untuk
 * membuktikan behavior yang sama: price di-override untuk SO rental, tidak berubah untuk
 * SO non-rental.
 */
class SalesInvoiceRentalPrefillTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        // Kolom `status` dibuat saat izin model diinisialisasi, bukan oleh migrasi.
        if (! Schema::hasColumn('delivery_notes', 'status')) {
            Schema::table('delivery_notes', fn ($t) => $t->json('status')->nullable());
        }
    }

    private function makeSalesOrder(bool $isRent, float $price = 3_000_000): SalesOrder {
        $itemVariant = ItemVariantFactory::new()->create();

        $salesOrderId = (string) Str::ulid();
        DB::table('sales_orders')->insert([
            'id'         => $salesOrderId,
            'date'       => now(),
            'is_rent'    => $isRent,
            'amount'     => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sales_order_items')->insert([
            'id'             => (string) Str::ulid(),
            'sales_order_id' => $salesOrderId,
            'item_id'        => $itemVariant->id,
            'quantity'       => 1,
            'price'          => $price,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return SalesOrder::find($salesOrderId);
    }

    private function makePermissionId(): string {
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert([
            'id'         => $permissionId,
            'module'     => 'inventory',
            'name'       => 'dn_test_' . $permissionId,
            'model'      => 'App\\Models\\Inventory\\DeliveryNote',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $permissionId;
    }

    /**
     * Replikasi persis mapping items di SalesInvoiceController::create().
     */
    private function mapItems(SalesOrder $so, ?Carbon $rentalCutoffDate): array {
        $rentalDurationService = app(RentalDurationService::class);

        return $so->items->map(function ($item) use ($so, $rentalDurationService, $rentalCutoffDate) {
            $itemData = [
                ...$item->toArray(),
                'id'                  => Utils::generateRandom(5),
                'sales_order_item_id' => $item->id,
            ];

            if ($so->is_rent) {
                $period = $rentalDurationService->nextUnbilledPeriod($item, $rentalCutoffDate ?? Carbon::today());

                $itemData['price']                = $item->price * $rentalDurationService->billingFactor($item, $period['duration']['segments']);
                $itemData['rental_duration_days'] = $period['days'];
                $itemData['rental_status']        = $period['duration']['status'];
            }

            return $itemData;
        })->toArray();
    }

    public function test_rental_sales_order_prefills_price_from_duration_calculation(): void {
        $so     = $this->makeSalesOrder(isRent: true, price: 3_000_000);
        $soItem = $so->items->first();

        $deliveryNoteId = (string) Str::ulid();
        DB::table('delivery_notes')->insert([
            'id'                 => $deliveryNoteId,
            'delivery_date'      => '2026-08-01',
            'reference_to_id'    => $this->makePermissionId(),
            'referenceable_type' => SalesOrder::class,
            'referenceable_id'   => $so->id,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
        DB::table('delivery_note_items')->insert([
            'id'                 => (string) Str::ulid(),
            'delivery_note_id'   => $deliveryNoteId,
            'referenceable_type' => SalesOrderItem::class,
            'referenceable_id'   => $soItem->id,
            'item_id'            => $soItem->item_id,
            'valuation_rates'    => json_encode([]),
            'quantity'           => 1,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        // 45 hari sejak 2026-08-01 -> cutoff 2026-09-14 (1 bulan penuh + 15 hari)
        $items = $this->mapItems($so->fresh(), Carbon::parse('2026-09-14'));

        $expectedPrice = 3_000_000 + 15 * (3_000_000 / 30);
        $this->assertEqualsWithDelta($expectedPrice, $items[0]['price'], 0.01);
        $this->assertSame(45, $items[0]['rental_duration_days']);
        $this->assertSame('running', $items[0]['rental_status']);
    }

    public function test_non_rental_sales_order_price_is_unchanged(): void {
        $so    = $this->makeSalesOrder(isRent: false, price: 3_000_000);
        $items = $this->mapItems($so->fresh(), null);

        $this->assertSame(3_000_000.0, $items[0]['price']);
        $this->assertArrayNotHasKey('rental_duration_days', $items[0]);
        $this->assertArrayNotHasKey('rental_status', $items[0]);
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 24: hanya sisa periode yang belum ditagih. */
    public function test_billed_periods_are_left_out_of_the_next_prefill(): void {
        $so     = $this->makeSalesOrder(isRent: true);
        $soItem = $so->items->first();
        $noteId = (string) Str::ulid();
        DB::table('delivery_notes')->insert(['id' => $noteId, 'delivery_date' => '2026-08-01', 'reference_to_id' => $this->makePermissionId(), 'referenceable_type' => SalesOrder::class, 'referenceable_id' => $so->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('delivery_note_items')->insert(['id' => (string) Str::ulid(), 'delivery_note_id' => $noteId, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $soItem->id, 'item_id' => $soItem->item_id, 'valuation_rates' => json_encode([]), 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $invoice = function (array $status, ?string $until) use ($soItem): void {
            $id = (string) Str::ulid();
            DB::table('sales_invoices')->insert(['id' => $id, 'date' => '2026-08-20', 'status' => json_encode($status), 'amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sales_invoice_items')->insert(['id' => (string) Str::ulid(), 'sales_invoice_id' => $id, 'sales_order_item_id' => $soItem->id, 'item_id' => $soItem->item_id, 'quantity' => 1, 'price' => 1, 'rental_billed_until' => $until, 'created_at' => now(), 'updated_at' => now()]);
        };
        $service = app(RentalDurationService::class);
        $days    = fn () => collect($service->nextUnbilledPeriod($soItem, Carbon::parse('2026-09-14'))['duration']['segments'])->sum('duration_days');

        $invoice(['canceled'], '2026-09-10');
        $this->assertSame(45, $days());
        $invoice(['approved'], null);
        $this->assertSame(25, $days());
        $invoice(['approved'], '2026-08-31');
        $this->assertSame(14, $days());
        $invoice(['approved'], '2026-09-20');
        $this->assertSame(0, $days());
        // Faktur yang dikredit penuh: periodenya bisa ditagih lagi.
        DB::table('sales_invoice_items')->where('rental_billed_until', '2026-09-20')->update(['returned_quantity' => 1]);
        $this->assertSame(14, $days());
    }

    /** Pengiriman atau retur untuk baris SO; `$returnOf` = id baris pengiriman yang diretur. */
    private function deliver(SalesOrder $so, string $date, float $quantity, ?string $returnOf = null): string {
        $soItem = $so->items->first();
        $noteId = (string) Str::ulid();
        $lineId = (string) Str::ulid();
        DB::table('delivery_notes')->insert(['id' => $noteId, 'delivery_date' => $date, 'reference_to_id' => $this->makePermissionId(), 'referenceable_type' => SalesOrder::class, 'referenceable_id' => $so->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('delivery_note_items')->insert(['id' => $lineId, 'delivery_note_id' => $noteId, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $soItem->id, 'item_id' => $soItem->item_id, 'valuation_rates' => json_encode([]), 'quantity' => $quantity, 'return_against_item_id' => $returnOf, 'created_at' => now(), 'updated_at' => now()]);

        return $lineId;
    }

    /** Keputusan pemilik produk 27 Desember 2026: nilai dihitung per segmen, bukan jumlah hari dikali seluruh kuantitas. */
    public function test_price_is_the_sum_of_every_segment_value(): void {
        $so = $this->makeSalesOrder(isRent: true);
        DB::table('sales_order_items')->where('sales_order_id', $so->id)->update(['quantity' => 10]);
        $so    = SalesOrder::find($so->id);
        $first = $this->deliver($so, '2026-09-01', 6);
        $this->deliver($so, '2026-09-11', 4);
        $this->deliver($so, '2026-09-20', 2, returnOf: $first);
        $service = app(RentalDurationService::class);
        $soItem  = $so->items->first();

        $period = $service->nextUnbilledPeriod($soItem, Carbon::parse('2026-09-30'));
        $price  = 3_000_000 * $service->billingFactor($soItem, $period['duration']['segments']);

        // 2 unit x 20 hari + 4 unit x 30 hari + 4 unit x 20 hari = 240 unit-hari @100.000, dibagi 10 unit per baris.
        $this->assertEqualsWithDelta(24_000_000, $price * 10, 0.01);
        $this->assertSame(70, $period['days']);
        $this->assertEqualsWithDelta(3_000_000, $service->impliedMonthlyRate($soItem, $price, 70, null, Carbon::parse('2026-09-30')), 0.001);
    }

    /** Periode faktur yang dibatalkan (celah) ditawarkan lagi, dibatasi sampai faktur berikutnya. */
    public function test_the_earliest_gap_is_offered_before_the_tail(): void {
        $so     = $this->makeSalesOrder(isRent: true);
        $soItem = $so->items->first();
        $this->deliver($so, '2026-08-01', 1);
        foreach ([[['approved'], '2026-08-01', '2026-08-10'], [['canceled'], '2026-08-11', '2026-08-20'], [['approved'], '2026-08-21', '2026-08-31']] as [$status, $from, $until]) {
            $id = (string) Str::ulid();
            DB::table('sales_invoices')->insert(['id' => $id, 'date' => $until, 'status' => json_encode($status), 'amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sales_invoice_items')->insert(['id' => (string) Str::ulid(), 'sales_invoice_id' => $id, 'sales_order_item_id' => $soItem->id, 'item_id' => $soItem->item_id, 'quantity' => 1, 'price' => 1, 'rental_billed_from' => $from, 'rental_billed_until' => $until, 'created_at' => now(), 'updated_at' => now()]);
        }
        $service = app(RentalDurationService::class);
        $period  = fn () => $service->nextUnbilledPeriod($soItem, Carbon::parse('2026-09-14'));

        $this->assertSame(['2026-08-11', '2026-08-20', 10], [$period()['from']->toDateString(), $period()['until']->toDateString(), $period()['days']]);

        $this->travelTo('2026-08-31 12:00:00');
        $this->assertTrue($service->hasUnbilledPeriod(SalesOrder::find($so->id)->load('items')->setAttribute('is_rent', true)));
    }
}
