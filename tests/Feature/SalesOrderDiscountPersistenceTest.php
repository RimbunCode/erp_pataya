<?php

namespace Tests\Feature;

use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\Item;
use App\Models\Inventory\Unit;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Sales\SalesOrderService;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Finances\TaxFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Inventory\WarehouseFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesOrderDiscountPersistenceTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // Pola sama dengan PurchaseOrderDiscountPersistenceTest -- initPermissions() men-seed
        // kolom runtime (code, status, dst) dan FormatingSeries yang dibutuhkan generate kode dokumen.
        foreach ([User::class, FormatingSeries::class, SalesOrder::class] as $model) {
            $model::initPermissions();
        }

        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Auth::login(User::factory()->create());
    }

    /**
     * @return array{item_id: string, unit_id: string}
     */
    private function createItemWithUnit(): array {
        $unit = Unit::create([
            'code' => 'UNIT-' . Str::random(6),
            'name' => 'Unit ' . Str::random(6),
        ]);

        $item = Item::factory()->create(['default_unit_id' => $unit->id]);

        $itemVariant = ItemVariantFactory::new()->for($item, 'item')->create();

        $itemUnitId = (string) Str::ulid();
        DB::table('item_units')->insert([
            'id'         => $itemUnitId,
            'item_id'    => $itemVariant->item_id,
            'unit_id'    => $itemVariant->default_unit_id,
            'is_default' => true,
            'order'      => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['item_id' => $itemVariant->id, 'unit_id' => $itemUnitId];
    }

    /**
     * Fixture baku dari requirements.md Part 5: line 1 = 10x100.000 @ PPN 11%,
     * line 2 = 5x200.000 @ 10%.
     */
    private function buildPayload(?string $discountOn = null, float $discountRate = 0, float $discountAmount = 0): array {
        $country        = Country::query()->find('IDN') ?? CountryFactory::new()->create(['code' => 'IDN']);
        $customer       = CustomerFactory::new()->create(['country_id' => $country->code]);
        $customerBranch = Branch::where('branchable_type', Customer::class)
            ->where('branchable_id', $customer->id)
            ->where('is_main_branch', true)
            ->firstOrFail();
        $warehouse = WarehouseFactory::new()->create();

        $line1    = $this->createItemWithUnit();
        $line2    = $this->createItemWithUnit();
        $taxPpn11 = TaxFactory::new()->create(['rate' => 11]);
        $taxPph10 = TaxFactory::new()->create(['rate' => 10]);

        return [
            'customer'          => ['id' => $customer->id],
            'customer_branch'   => ['id' => $customerBranch->id],
            'branch'            => ['code' => 'HQ', 'name' => 'Head Office'],
            'date'              => now()->toDateString(),
            'discount_on'       => $discountOn,
            'discount_rate'     => $discountRate,
            'discount_amount'   => $discountAmount,
            'payment_schedules' => [],
            'items'             => [
                [
                    'id'               => (string) Str::ulid(),
                    'item'             => ['id' => $line1['item_id']],
                    'unit'             => ['id' => $line1['unit_id']],
                    'source_warehouse' => ['id' => $warehouse->id],
                    'tax'              => ['id' => $taxPpn11->id],
                    'quantity'         => 10,
                    'price'            => 100000,
                ],
                [
                    'id'               => (string) Str::ulid(),
                    'item'             => ['id' => $line2['item_id']],
                    'unit'             => ['id' => $line2['unit_id']],
                    'source_warehouse' => ['id' => $warehouse->id],
                    'tax'              => ['id' => $taxPph10->id],
                    'quantity'         => 5,
                    'price'            => 200000,
                ],
            ],
        ];
    }

    /**
     * Q-MT-12 Opsi A: pajak order memakai TaxEngine (faktor DPP 11/12 dari versi aturan), sama dengan invoice. Angka lama (PPN 11% penuh) bergeser: 10 jt x 11/12 x 11% dan 10 jt x 11/12 x 10%.
     */
    public function test_case_a_create_without_discount(): void {
        $salesOrder = app(SalesOrderService::class)->create($this->buildPayload());

        // Re-fetch -- lihat catatan yang sama di PurchaseOrderDiscountPersistenceTest
        // soal HasMany::create() men-cache relasi items dengan nilai sebelum
        // applyDiscountToItems() jalan.
        $salesOrder = $salesOrder->fresh(['items']);

        $this->assertEqualsWithDelta(2000000, $salesOrder->items->sum('net_amount'), 0.01);
        $this->assertEqualsWithDelta(0, $salesOrder->items->sum('discount_amount'), 0.01, 'tanpa diskon, discount_amount harus 0');
        $this->assertEqualsWithDelta(192500, $salesOrder->items->sum('tax_amount'), 0.01);
        $this->assertEqualsWithDelta(2192500, $salesOrder->amount, 0.01);
    }

    public function test_case_b_create_with_ten_percent_discount_on_net_total(): void {
        $salesOrder = app(SalesOrderService::class)->create(
            $this->buildPayload('net_total', 10, 200000),
        );

        $salesOrder->refresh();
        $salesOrder->load('items');

        // basic_amount (kotor) TIDAK berubah -- diskon disimpan di discount_amount terpisah
        $this->assertEqualsWithDelta(2000000, $salesOrder->items->sum('basic_amount'), 0.01, 'basic_amount kotor tidak boleh berubah');
        $this->assertEqualsWithDelta(200000, $salesOrder->items->sum('discount_amount'), 0.01);
        $this->assertEqualsWithDelta(1800000, $salesOrder->items->sum('net_amount'), 0.01, 'DPP header harus turun setelah diskon, bukan beku');
        $this->assertEqualsWithDelta(173250, $salesOrder->items->sum('tax_amount'), 0.01, 'Pajak harus dihitung ulang dari basic_amount yang sudah dipotong diskon');
        $this->assertEqualsWithDelta(1973250, $salesOrder->amount, 0.01);

        $reloaded = $salesOrder->fresh(['items']);
        $this->assertEqualsWithDelta(1800000, $reloaded->items->sum('net_amount'), 0.01);
        $this->assertEqualsWithDelta(173250, $reloaded->items->sum('tax_amount'), 0.01);
        $this->assertEqualsWithDelta(1973250, $reloaded->amount, 0.01);
    }

    public function test_a_percent_discount_amount_comes_from_the_rate_not_from_the_client(): void {
        $salesOrder = app(SalesOrderService::class)->create($this->buildPayload('net_total', 10, 0))->fresh();

        $this->assertEqualsWithDelta(200000, $salesOrder->discount_amount, 0.01);
        $this->assertEqualsWithDelta(1973250, $salesOrder->amount, 0.01);
    }

    public function test_case_c_create_with_ten_percent_discount_on_grand_total(): void {
        $salesOrder = app(SalesOrderService::class)->create(
            $this->buildPayload('grand_total', 10, 219250),
        );

        $salesOrder->refresh();
        $salesOrder->load('items');

        // Diskon 219.250 = 10% dari grand total baru (2.192.500). Alokasi basis grand_total mengurangi neto dengan
        // diskon/(1 + tarif efektif) (tarif x faktor DPP; GAPB-10, 26 Desember 2026), jadi neto 1.800.000, pajak 173.250,
        // dan total tepat 2.192.500 - 219.250 = 1.973.250.
        $this->assertEqualsWithDelta(1800000, $salesOrder->items->sum('net_amount'), 0.01);
        $this->assertEqualsWithDelta(173250, $salesOrder->items->sum('tax_amount'), 0.01);
        $this->assertEqualsWithDelta(1973250, $salesOrder->amount, 0.01);
    }

    public function test_update_recalculates_discount_after_items_change(): void {
        $service = app(SalesOrderService::class);
        $created = $service->create($this->buildPayload('net_total', 10, 200000));
        // Re-fetch -- lihat catatan yang sama di PurchaseOrderDiscountPersistenceTest soal
        // DataTable::logForCreated() meninggalkan $this->dataAfter dirty tanpa property
        // terdeklarasi, menyebabkan save() berikutnya pada instance yang sama gagal.
        $salesOrder = $created->fresh(['items']);

        $payload                         = $this->buildPayload('net_total', 10, 200000);
        $payload['items'][0]['id']       = $salesOrder->items[0]->id;
        $payload['items'][1]['id']       = $salesOrder->items[1]->id;
        $payload['items'][0]['quantity'] = 20;
        $payload['discount_amount']      = 300000;

        $updated = $service->update($salesOrder, $payload);
        $updated->load('items');

        $newSumBasic = $updated->items->sum('net_amount');
        $newSumTax   = $updated->items->sum('tax_amount');

        $this->assertEqualsWithDelta($newSumBasic + $newSumTax, $updated->amount, 0.01, 'Total == DPP + Tax harus tetap benar setelah update dengan item berubah');
        $this->assertEqualsWithDelta($newSumBasic, $updated->fresh(['items'])->items->sum('net_amount'), 0.01, 'nilai persisted harus sama dengan yang di-load ulang');
    }

    public function test_a_nominal_discount_is_kept_and_its_rate_is_derived_by_the_server(): void {
        $order = app(SalesOrderService::class)->create([...$this->buildPayload('net_total', 55, 150000), 'discount_type' => 'amount'])->fresh();

        $this->assertSame('amount', $order->discount_type);
        $this->assertEqualsWithDelta(150000, $order->discount_amount, 0.001);
        $this->assertEqualsWithDelta(7.5, $order->discount_rate, 0.000001);
    }

    public function test_the_discount_type_of_an_old_client_follows_the_rate(): void {
        $percent = app(SalesOrderService::class)->create($this->buildPayload('net_total', 10, 0))->fresh();
        $nominal = app(SalesOrderService::class)->create($this->buildPayload('net_total', 0, 100000))->fresh();

        $this->assertSame('percentage', $percent->discount_type);
        $this->assertSame('amount', $nominal->discount_type);
        $this->assertEqualsWithDelta(5, $nominal->discount_rate, 0.000001);
    }

    public function test_updating_items_keeps_a_nominal_discount_and_moves_its_rate(): void {
        $service = app(SalesOrderService::class);
        $order   = $service->create([...$this->buildPayload('net_total', 0, 150000), 'discount_type' => 'amount'])->fresh(['items']);

        $payload                         = [...$this->buildPayload('net_total', $order->discount_rate, 150000), 'discount_type' => 'amount'];
        $payload['items'][0]['id']       = $order->items[0]->id;
        $payload['items'][1]['id']       = $order->items[1]->id;
        $payload['items'][0]['quantity'] = 20;
        $service->update($order, $payload);

        $this->assertEqualsWithDelta(150000, $order->fresh()->discount_amount, 0.001);
        $this->assertEqualsWithDelta(5, $order->fresh()->discount_rate, 0.000001);
    }
}
