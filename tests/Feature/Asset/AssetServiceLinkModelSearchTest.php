<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetOwnershipType;
use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\CoreSetting;
use App\Models\Core\Currency;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Model;
use App\Models\Sales\Customer;
use App\Models\User\User;
use Database\Factories\Inventory\ItemFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AffiliatesWithMainBranch;
use Tests\TestCase;

/**
 * Bug pre-existing: AssetService dan AssetServiceConsumedItem tidak punya
 * templateLink() sama sekali — ModelController::__invoke() (endpoint search
 * AssetServiceLinkModel/AssetServiceConsumedItemLinkModel di
 * SalesOrders/InternalOrders Form.jsx) 500 error setiap kali dipanggil,
 * UNCONDITIONAL, sebelum fix ini. Requirement 4.5/7.1/7.2/9.2, spec
 * asset-service-billing: butuh endpoint ini hidup utk auto-derive
 * item/customer/price saat baris referenceable dipilih.
 */
class AssetServiceLinkModelSearchTest extends TestCase {
    use AffiliatesWithMainBranch, RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        foreach ([FormatingSeries::class, AssetService::class, Asset::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->user = User::factory()->create();
        // Sejak SEC-10 pencarian model bagi pengguna tanpa afiliasi cabang gagal-tertutup; pengguna uji cabang utama tidak dibatasi.
        $this->affiliateWithMainBranch($this->user);
    }

    private function search(string $model, array $with = [], array $fields = []): array {
        $response = $this
            ->actingAs($this->user)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson('/model', ['model' => $model, 'with' => $with, 'fields' => $fields]);

        $response->assertOk();

        return $response->json('data');
    }

    #[Test]
    public function asset_service_search_no_longer_500s(): void {
        AssetService::factory()->create();

        $data = $this->search(AssetService::class);

        $this->assertCount(1, $data);
    }

    /** Form Asset mengisi nilai perolehan dari baris faktur yang dipilih (keputusan 26 Desember 2026, no. 2). */
    #[Test]
    public function purchase_invoice_item_search_carries_the_acquisition_cost_when_requested(): void {
        PurchaseInvoice::initPermissions();
        foreach (['IDR' => 0, 'USD' => 2] as $code => $minorUnit) {
            Currency::query()->withoutGlobalScopes()->updateOrCreate(['code' => $code], ['name' => $code, 'symbol' => $code, 'minor_unit' => $minorUnit]);
        }
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        $variant = ItemVariant::factory()->create(['item_id' => ItemFactory::new()->create(['is_fixed_asset' => true])->id]);
        $invoice = Model::withoutEvents(fn () => PurchaseInvoice::create(['code' => 'PI-1', 'date' => now(), 'currency_code' => 'USD', 'exchange_rate' => 15000, 'created_by_id' => $this->user->id, 'branch_id' => $this->user->fresh()->branches()->value('branches.id')]));
        PurchaseInvoiceItem::create(['purchase_invoice_id' => $invoice->id, 'item_id' => $variant->id, 'quantity' => 2, 'rate' => 1000]);
        // Baris faktur dijaga izin `select` Purchase Invoice, kolom harganya izin `write`.
        $this->withCredentials()->withSession([
            'permissions'         => [PurchaseInvoice::class => [0 => [['model' => PurchaseInvoice::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $invoice->branch_id,
        ]);

        $row = $this->search(PurchaseInvoiceItem::class, ['item.item', 'purchaseInvoice'], ['basic_amount', 'acquisition_cost'])[0];

        $this->assertEquals(2000, $row['basic_amount']);
        // Faktur valas: memakai kurs faktur, bukan jumlah mata uang dokumen.
        $this->assertEquals(30000000, $row['acquisition_cost']);
        $this->assertArrayNotHasKey('acquisition_cost', $this->search(PurchaseInvoiceItem::class)[0]);

        // Dihitung dalam satu batch: jumlah query tidak naik bersama jumlah baris.
        $queries = function () use (&$rows): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $rows = $this->search(PurchaseInvoiceItem::class, ['item.item', 'purchaseInvoice'], ['basic_amount', 'acquisition_cost']);

            return count(DB::getQueryLog());
        };
        $queries();
        $one = $queries();
        foreach ([1, 2, 3] as $i) {
            PurchaseInvoiceItem::create(['purchase_invoice_id' => $invoice->id, 'item_id' => $variant->id, 'quantity' => 2, 'rate' => 1000]);
        }
        $this->assertLessThanOrEqual($one, $queries());
        $this->assertSame([30000000, 30000000, 30000000, 30000000], array_map(fn ($value) => (int) $value, array_column($rows, 'acquisition_cost')));
    }

    #[Test]
    public function asset_service_consumed_item_search_no_longer_500s(): void {
        AssetServiceConsumedItem::factory()->create();

        $data = $this->search(AssetServiceConsumedItem::class);

        $this->assertCount(1, $data);
    }

    #[Test]
    public function consumed_item_with_resolves_item_variant_for_auto_derive(): void {
        // Requirement 4.5
        $itemVariant = ItemVariant::factory()->create();
        AssetServiceConsumedItem::factory()->create(['item_id' => $itemVariant->id]);

        $data = $this->search(AssetServiceConsumedItem::class, ['item', 'item.defaultUom']);

        $this->assertSame($itemVariant->id, $data[0]['item']['id']);
        $this->assertArrayHasKey('default_uom', $data[0]['item']);
    }

    #[Test]
    public function asset_service_with_resolves_customer_when_bill_to_renter(): void {
        // Requirement 7.1
        $customer     = Customer::query()->create(['name' => 'Renter', 'is_disabled' => false]);
        $assetService = AssetService::factory()->create([
            'bill_to_renter' => true,
            'customer_id'    => $customer->id,
        ]);

        $data = $this->search(AssetService::class, ['customer', 'customerBranch']);

        $found = collect($data)->firstWhere('id', $assetService->id);
        $this->assertSame($customer->id, $found['customer']['id']);
    }

    #[Test]
    public function asset_service_with_resolves_ownership_customer_via_repair_asset(): void {
        // Requirement 7.2
        // `phone` = kolom non-templateLink non-linkable: TIDAK boleh bocor lewat morph.
        $customer = Customer::query()->create(['name' => 'Owner', 'phone' => '0812-RAHASIA', 'is_disabled' => false]);
        $item     = Item::factory()->create(['is_fixed_asset' => true]);
        $category = AssetCategory::factory()->create();
        $asset    = Asset::factory()->create([
            'asset_category_id' => $category->id,
            'item_id'           => $item->id,
            'ownership_type'    => AssetOwnershipType::CUSTOMER,
            'ownership_id'      => $customer->id,
            'status'            => [FormStatus::ACTIVE],
        ]);
        $assetService = AssetService::factory()->create([
            'asset_id'       => $asset->id,
            'bill_to_renter' => false,
        ]);

        $data = $this->search(AssetService::class, ['asset.ownership', 'asset.ownershipCustomerBranch']);

        $found = collect($data)->firstWhere('id', $assetService->id);
        $this->assertSame($customer->id, $found['asset']['ownership']['id']);
        // Morph ber-tipe enum string tetap disaring kolom aman model targetnya.
        $this->assertSame('Owner', $found['asset']['ownership']['name']);
        $this->assertArrayNotHasKey('phone', $found['asset']['ownership']);
    }

    #[Test]
    public function consumed_item_with_resolves_asset_service_customer_for_part_row(): void {
        // Requirement 7.1, baris part
        $customer     = Customer::query()->create(['name' => 'Renter', 'is_disabled' => false]);
        $assetService = AssetService::factory()->create([
            'bill_to_renter' => true,
            'customer_id'    => $customer->id,
        ]);
        AssetServiceConsumedItem::factory()->create(['asset_service_id' => $assetService->id]);

        $data = $this->search(AssetServiceConsumedItem::class, ['assetService.customer', 'assetService.customerBranch']);

        $this->assertSame($customer->id, $data[0]['asset_service']['customer']['id']);
    }
}
