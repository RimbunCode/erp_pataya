<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Http\Requests\Sales\Rules\OffSourceItemRules;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Core\Branch;
use App\Models\Core\DefaultRules\DefaultTaxRule;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\PermissionChecker;
use Database\Factories\Finances\TaxFactory;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Spec delivery-note-sales-invoice-off-source-items: SalesInvoiceRequest menerima satu
 * `items[]` dengan tiga sumber per baris -- baris SO, ItemVariant bebas, Asset bebas.
 */
class SalesInvoiceRequestAssetItemsTest extends TestCase {
    use RefreshDatabase;

    private Item $regularItem;
    private Item $assetItem;
    private Asset $asset;
    private ItemVariant $freeVariant;
    private SalesOrderItem $regularSoItem;
    private SalesOrderItem $assetSoItem;
    private string $taxId;
    private string $unitId;

    protected function setUp(): void {
        parent::setUp();
        $this->grantOffSourcePermission(true);

        $this->regularItem = Item::factory()->create(['is_fixed_asset' => false]);
        $this->assetItem   = Item::factory()->create(['is_fixed_asset' => true, 'is_stock_item' => false]);
        $this->asset       = $this->makeAsset($this->assetItem);
        $this->freeVariant = ItemVariant::factory()->create(['item_id' => $this->regularItem->id, 'is_stock_item' => true]);
        $this->taxId       = TaxFactory::new()->create()->id;

        $unit         = Unit::create(['code' => 'UNIT-' . Str::random(6), 'name' => 'Unit ' . Str::random(6)]);
        $this->unitId = (string) Str::ulid();
        DB::table('item_units')->insert([
            'id'         => $this->unitId,
            'item_id'    => $this->regularItem->id,
            'unit_id'    => $unit->id,
            'is_default' => true,
            'order'      => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        SalesOrder::initPermissions();
        SalesInvoice::initPermissions();
        DeliveryNote::initPermissions();
        $salesOrder = SalesOrder::create([
            'code'          => fake()->unique()->bothify('SO-####'),
            'date'          => now(),
            'customer_id'   => Customer::query()->create(['name' => 'Z', 'is_disabled' => false])->id,
            'created_by_id' => User::factory()->create()->id,
        ]);

        $this->regularSoItem = $this->makeSalesOrderItem($salesOrder, $this->regularItem, 5);
        $this->assetSoItem   = $this->makeSalesOrderItem($salesOrder, $this->assetItem, 5, $this->asset);
    }

    private function makeSalesOrderItem(SalesOrder $salesOrder, Item $item, float $quantity, ?Asset $asset = null): SalesOrderItem {
        $variant = $asset ? null : ItemVariant::factory()->create(['item_id' => $item->id, 'is_stock_item' => $item->is_stock_item]);

        return SalesOrderItem::create([
            'sales_order_id' => $salesOrder->id,
            'item_id'        => $variant?->id,
            'asset_id'       => $asset?->id,
            'quantity'       => $quantity,
            'price'          => 0,
        ]);
    }

    private function makeAsset(Item $item, bool $rentable = true): Asset {
        $category = AssetCategory::factory()->create();
        $asset    = $rentable
            ? Asset::factory()->rentable()->create(['asset_category_id' => $category->id, 'item_id' => $item->id])
            : Asset::factory()->create(['asset_category_id' => $category->id, 'item_id' => $item->id, 'is_rentable' => false]);
        $asset->forceFill(['status' => [FormStatus::ACTIVE]])->save();

        return $asset;
    }

    private function grantOffSourcePermission(bool $granted): void {
        app()->instance(PermissionChecker::class, new PermissionChecker(
            $granted ? [SalesInvoice::class => [0 => [['permissions' => [OffSourceItemRules::PERMISSION => true]]]]] : [],
        ));
    }

    /**
     * @return array<string,mixed>
     */
    private function itemRules(SalesInvoiceRequest $request): array {
        return collect($request->rules())
            ->filter(fn ($rule, $key) => str_starts_with($key, 'items'))
            ->all();
    }

    private function validate(array $data): Validator {
        $request = SalesInvoiceRequest::create('/', 'POST', $data);
        $request->setContainer(app());

        $validator = ValidatorFacade::make($data, $this->itemRules($request));
        $request->withValidator($validator);

        return $validator;
    }

    /** Baris dari SO: ItemVariant (dengan unit) atau Asset (tanpa unit). */
    private function soRow(SalesOrderItem $soItem, string $id, array $extra = []): array {
        return [
            'id'               => $id,
            'sales_order_item' => ['id' => $soItem->id],
            'quantity'         => 5,
            'tax'              => ['id' => $this->taxId],
            ...($soItem->asset_id
                ? ['asset' => ['id' => $soItem->asset_id]]
                : ['unit' => ['id' => $this->unitId]]),
            ...$extra,
        ];
    }

    private function freeItemRow(string $id = 'f1', array $extra = []): array {
        return [
            'id'       => $id,
            'item'     => ['id' => $this->freeVariant->id],
            'quantity' => 2,
            'unit'     => ['id' => $this->unitId],
            'tax'      => ['id' => $this->taxId],
            'price'    => 1500,
            ...$extra,
        ];
    }

    private function freeAssetRow(Asset $asset, string $id = 'fa1', array $extra = []): array {
        return [
            'id'       => $id,
            'asset'    => ['id' => $asset->id],
            'quantity' => 1,
            'tax'      => ['id' => $this->taxId],
            'price'    => 9000,
            ...$extra,
        ];
    }

    #[Test]
    public function rules_use_a_single_required_items_list_with_three_optional_sources(): void {
        $request = SalesInvoiceRequest::create('/', 'POST', []);
        $request->setContainer(app());
        $rules = $request->rules();

        $this->assertSame(['required', 'array', 'min:1'], array_slice($rules['items'], 0, 3));
        $this->assertArrayNotHasKey('asset_items', $rules);
        $this->assertArrayNotHasKey('asset_items.*.asset.id', $rules);
        $this->assertContains('required_without_all:items.*.item.id,items.*.asset.id', $rules['items.*.sales_order_item.id']);
        $this->assertContains('nullable', $rules['items.*.tax.id']);
        $this->assertContains('required_without:items.*.sales_order_item.id', $rules['items.*.price']);
    }

    #[Test]
    public function accepts_so_rows_and_free_rows_together(): void {
        $validator = $this->validate(['items' => [
            $this->soRow($this->regularSoItem, 'r1'),
            $this->soRow($this->assetSoItem, 'a1'),
            $this->freeItemRow(),
            $this->freeAssetRow($this->asset),
        ]]);

        $this->assertFalse($validator->fails(), json_encode($validator->errors()->toArray()));
    }

    #[Test]
    public function invoice_tolerance_applies_to_source_quantity_and_gross_value(): void {
        $this->regularSoItem->update(['quantity' => 10, 'price' => 100]);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 10]);

        $withinLimit = $this->validate(['items' => [$this->soRow($this->regularSoItem, 'within', ['quantity' => 11, 'price' => 100])]]);
        $this->assertFalse($withinLimit->fails(), json_encode($withinLimit->errors()->toArray()));

        $overValue = $this->validate(['items' => [$this->soRow($this->regularSoItem, 'over-value', ['quantity' => 10, 'price' => 111])]]);
        $this->assertArrayHasKey('items.0.price', $overValue->errors()->toArray());

        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $strict = $this->validate(['items' => [$this->soRow($this->regularSoItem, 'strict', ['quantity' => 10.01, 'price' => 100])]]);
        $this->assertArrayHasKey('items.0.quantity', $strict->errors()->toArray());
    }

    #[Test]
    public function rate_change_stop_rejects_sales_invoice_price_different_from_sales_order(): void {
        $this->regularSoItem->update(['quantity' => 10, 'price' => 100]);
        SalesSetting::current()->update(['rate_change_action' => 'stop']);

        $validator = $this->validate([
            'items' => [$this->soRow($this->regularSoItem, 'changed-rate', ['quantity' => 1, 'price' => 101])],
        ]);

        $this->assertArrayHasKey('items.0.price', $validator->errors()->toArray());
    }

    #[Test]
    public function rate_change_warn_allows_sales_invoice_and_flashes_warning(): void {
        $this->regularSoItem->update(['quantity' => 10, 'price' => 100]);
        SalesSetting::current()->update(['rate_change_action' => 'warn']);
        $data    = ['items' => [$this->soRow($this->regularSoItem, 'warn-rate', ['quantity' => 1, 'price' => 101])]];
        $request = SalesInvoiceRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $request->setLaravelSession(app('session')->driver());
        $validator = ValidatorFacade::make($data, $this->itemRules($request));
        $request->withValidator($validator);

        $this->assertFalse($validator->fails(), json_encode($validator->errors()->toArray()));
        $this->assertNotEmpty($request->session()->get('priceWarnings'));
    }

    #[Test]
    public function rejects_when_the_list_is_empty_and_accepts_a_document_with_only_asset_rows(): void {
        $empty = $this->validate(['items' => []]);
        $this->assertTrue($empty->fails());
        $this->assertArrayHasKey('items', $empty->errors()->toArray());

        $onlyAssets = $this->validate(['items' => [$this->soRow($this->assetSoItem, 'a1')]]);
        $this->assertFalse($onlyAssets->fails(), json_encode($onlyAssets->errors()->toArray()));
    }

    #[Test]
    public function rejects_a_row_without_any_source(): void {
        $validator = $this->validate(['items' => [['id' => 'x', 'quantity' => 1, 'tax' => ['id' => $this->taxId], 'price' => 10]]]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('items.0.sales_order_item.id', $validator->errors()->toArray());
    }

    #[Test]
    public function so_source_takes_priority_over_item_and_asset_on_the_same_row(): void {
        $row          = $this->soRow($this->regularSoItem, 'r1');
        $row['item']  = ['id' => $this->freeVariant->id];
        $row['asset'] = ['id' => $this->asset->id];

        $validator = $this->validate(['items' => [$row]]);

        $this->assertFalse($validator->fails(), json_encode($validator->errors()->toArray()));
    }

    #[Test]
    public function free_rows_require_a_price_but_so_rows_do_not(): void {
        $item = $this->freeItemRow();
        unset($item['price']);
        $asset = $this->freeAssetRow($this->asset);
        unset($asset['price']);

        $validator = $this->validate(['items' => [$this->soRow($this->regularSoItem, 'r1'), $item, $asset]]);

        $this->assertEqualsCanonicalizing(['items.1.price', 'items.2.price'], array_keys($validator->errors()->toArray()));
    }

    #[Test]
    public function rows_without_tax_are_rejected_unless_an_explicit_no_tax_rule_matches(): void {
        $salesOrderRow = $this->soRow($this->regularSoItem, 'r1');
        unset($salesOrderRow['tax']);
        $freeItem = $this->freeItemRow('f1');
        unset($freeItem['tax']);
        $asset = $this->freeAssetRow($this->asset);
        unset($asset['tax']);

        $noTaxRows = $this->validate(['items' => [$salesOrderRow, $freeItem, $asset]]);
        $this->assertEqualsCanonicalizing(['items.0.taxes', 'items.1.taxes', 'items.2.taxes'], array_keys($noTaxRows->errors()->toArray()));

        // Aturan "tanpa pajak" eksplisit untuk Sales Invoice dan semua jenis barang mencakup ketiga baris.
        DefaultTaxRule::query()->create(['module' => 'sales', 'document_type' => 'sales_invoice', 'tax_id' => null, 'priority' => 0]);
        $covered = $this->validate(['items' => [$salesOrderRow, $freeItem, $asset]]);
        $this->assertFalse($covered->fails(), json_encode($covered->errors()->toArray()));

        $itemNoUnit = $this->freeItemRow('f2');
        unset($itemNoUnit['unit']);

        $unitError = $this->validate(['items' => [$itemNoUnit]]);
        $this->assertSame(['items.0.unit.id'], array_keys($unitError->errors()->toArray()));
    }

    #[Test]
    public function rejects_a_unit_on_asset_rows(): void {
        $so   = $this->soRow($this->assetSoItem, 'a1', ['unit' => ['id' => $this->unitId]]);
        $free = $this->freeAssetRow($this->asset, 'fa1', ['unit' => ['id' => $this->unitId]]);

        $validator = $this->validate(['items' => [$so, $free]]);

        $this->assertEqualsCanonicalizing(['items.0.unit.id', 'items.1.unit.id'], array_keys($validator->errors()->toArray()));
    }

    #[Test]
    public function rejects_an_asset_id_that_does_not_match_the_selected_sales_order_item(): void {
        $otherAsset = $this->makeAsset($this->assetItem);

        $validator = $this->validate(['items' => [
            $this->soRow($this->assetSoItem, 'a1', ['asset' => ['id' => $otherAsset->id]]),
        ]]);

        $this->assertSame(['items.0.asset.id'], array_keys($validator->errors()->toArray()));
    }

    #[Test]
    public function rejects_a_nonexistent_free_asset(): void {
        $validator = $this->validate(['items' => [
            ['id' => 'fa', 'asset' => ['id' => (string) Str::ulid()], 'quantity' => 1, 'tax' => ['id' => $this->taxId], 'price' => 1],
        ]]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('items.0.asset.id', $validator->errors()->toArray());
    }

    #[Test]
    public function a_non_rentable_asset_is_allowed_on_a_sales_invoice(): void {
        $asset = $this->makeAsset($this->assetItem, rentable: false);

        $validator = $this->validate(['items' => [$this->freeAssetRow($asset)]]);

        $this->assertFalse($validator->fails(), json_encode($validator->errors()->toArray()));
    }

    #[Test]
    public function return_invoice_accepts_free_item_rows_but_rejects_free_asset_rows(): void {
        $original = SalesInvoice::factory()->create();
        $original->forceFill(['status' => [FormStatus::UNPAID]])->save();
        $itemSource  = SalesInvoiceItem::create(['sales_invoice_id' => $original->id, 'item_id' => $this->freeVariant->id, 'item_unit_id' => $this->unitId, 'quantity' => 5, 'price' => 1500]);
        $assetSource = SalesInvoiceItem::create(['sales_invoice_id' => $original->id, 'asset_id' => $this->asset->id, 'quantity' => 1, 'price' => 9000]);

        $data = fn (array $row) => [
            'return_against' => ['id' => $original->id],
            'items'          => [$row],
        ];

        $item = $this->validate($data($this->freeItemRow('f1', ['return_against_item_id' => $itemSource->id])));
        $this->assertFalse($item->fails(), json_encode($item->errors()->toArray()));

        $asset = $this->validate($data($this->freeAssetRow($this->asset, 'fa1', ['return_against_item_id' => $assetSource->id])));
        $this->assertSame(['items.0.asset.id'], array_keys($asset->errors()->toArray()));
    }

    // --- aturan baris di luar dokumen sumber (izin, Asset aktif, milik header) ----

    #[Test]
    public function free_rows_require_the_off_source_permission(): void {
        $this->grantOffSourcePermission(false);

        $validator = $this->validate(['items' => [
            $this->soRow($this->regularSoItem, 'r1'),
            $this->freeItemRow(),
            $this->freeAssetRow($this->asset),
        ]]);

        $this->assertEqualsCanonicalizing(['items.1.asset', 'items.2.asset'], array_keys($validator->errors()->toArray()));
    }

    #[Test]
    public function a_free_asset_must_be_active(): void {
        $this->asset->forceFill(['status' => [FormStatus::SOLD]])->save();

        $validator = $this->validate(['items' => [$this->freeAssetRow($this->asset)]]);

        $this->assertSame(['items.0.asset.id'], array_keys($validator->errors()->toArray()));
    }

    #[Test]
    public function a_free_asset_already_on_a_submitted_sales_invoice_is_rejected(): void {
        $submitted = SalesInvoice::factory()->create(['submitted_at' => now()]);
        SalesInvoiceItem::factory()->create(['sales_invoice_id' => $submitted->id, 'item_id' => null, 'asset_id' => $this->asset->id]);

        $validator = $this->validate(['items' => [$this->freeAssetRow($this->asset)]]);

        $this->assertSame(['items.0.asset.id'], array_keys($validator->errors()->toArray()));
    }

    #[Test]
    public function a_sales_order_row_must_belong_to_the_header_sales_order(): void {
        $other = SalesOrder::create([
            'code'          => fake()->unique()->bothify('SO-####'),
            'date'          => now(),
            'customer_id'   => Customer::query()->create(['name' => 'Y', 'is_disabled' => false])->id,
            'created_by_id' => User::factory()->create()->id,
        ]);
        $foreign = $this->makeSalesOrderItem($other, $this->assetItem, 5, $this->makeAsset($this->assetItem));

        $validator = $this->validate([
            'sales_order' => ['id' => $this->regularSoItem->sales_order_id],
            'items'       => [$this->soRow($this->regularSoItem, 'r1'), $this->soRow($foreign, 'a1')],
        ]);

        $this->assertSame(['items.1.sales_order_item.id'], array_keys($validator->errors()->toArray()));
    }

    // --- pajak majemuk per item (spek finance-multi-tax-per-item, Requirement 2, 8) --------------------

    /**
     * Menjalankan `prepareForValidation()` (normalisasi `tax` menjadi `taxes`) lalu memvalidasi baris.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function validateNormalized(array $rows): array {
        $request = SalesInvoiceRequest::create('/', 'POST', ['items' => $rows]);
        $request->setContainer(app());
        $method = new \ReflectionMethod($request, 'prepareForValidation');
        $method->invoke($request);

        $data      = ['items' => $request->input('items')];
        $validator = ValidatorFacade::make($data, $this->itemRules($request));
        $request->withValidator($validator);

        return ['data' => $data, 'validator' => $validator];
    }

    #[Test]
    public function the_single_tax_form_is_normalized_to_taxes_and_taxes_wins_when_both_are_sent(): void {
        $other = TaxFactory::new()->create();

        $single = $this->validateNormalized([$this->freeItemRow('f1')]);
        $this->assertSame([['id' => $this->taxId]], $single['data']['items'][0]['taxes']);
        $this->assertArrayNotHasKey('tax', $single['data']['items'][0]);
        $this->assertFalse($single['validator']->fails(), json_encode($single['validator']->errors()->toArray()));

        $both = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => [['id' => $other->id]]])]);
        $this->assertSame([['id' => $other->id]], $both['data']['items'][0]['taxes'], 'Bila keduanya dikirim, taxes menang.');
    }

    #[Test]
    public function taxes_accepts_several_existing_taxes_and_requires_each_id_to_exist(): void {
        $ppn = TaxFactory::new()->create(['category' => 'ppn_standard']);
        $pph = TaxFactory::new()->create(['category' => 'pph_23', 'behavior' => 'withholding']);

        $ok = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => [['id' => $ppn->id, 'name' => 'x'], ['id' => $pph->id]]])]);
        $this->assertFalse($ok['validator']->fails(), json_encode($ok['validator']->errors()->toArray()));

        $missing = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => [['id' => (string) Str::ulid()]]])]);
        $this->assertArrayHasKey('items.0.taxes.0.id', $missing['validator']->errors()->toArray());
    }

    #[Test]
    public function forbidden_tax_combinations_are_rejected_on_the_taxes_key(): void {
        $ppn  = TaxFactory::new()->create(['category' => 'ppn_standard']);
        $ppn2 = TaxFactory::new()->create(['category' => 'ppn_standard']);
        $pph  = TaxFactory::new()->create(['category' => 'pph_23', 'behavior' => 'withholding']);
        $six  = TaxFactory::new()->count(6)->create(['category' => 'other'])->map(fn ($tax): array => ['id' => $tax->id])->all();

        $duplicate = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => [['id' => $pph->id], ['id' => $pph->id]]])]);
        $this->assertSame(['items.0.taxes'], array_keys($duplicate['validator']->errors()->toArray()));

        $twoPpn = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => [['id' => $ppn->id], ['id' => $ppn2->id]]])]);
        $this->assertSame(['items.0.taxes'], array_keys($twoPpn['validator']->errors()->toArray()));

        $tooMany = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => $six])]);
        $this->assertArrayHasKey('items.0.taxes', $tooMany['validator']->errors()->toArray(), 'Lebih dari 5 pajak ditolak.');

        $allowed = $this->validateNormalized([$this->freeItemRow('f1', ['taxes' => [['id' => $ppn->id], ['id' => $pph->id]]])]);
        $this->assertFalse($allowed['validator']->fails(), 'PPN + PPh boleh.');
    }

    #[Test]
    public function calculated_item_columns_do_not_pass_validation_into_the_validated_payload(): void {
        $result = $this->validateNormalized([$this->freeItemRow('f1', [
            'dpp_amount'          => 1,
            'tax_amount'          => 1,
            'withholding_amount'  => 1,
            'tax_rate'            => 99,
            'tax_rule_version_id' => 'forged',
        ])]);

        $validated = $result['validator']->validated();
        foreach (['dpp_amount', 'tax_amount', 'withholding_amount', 'tax_rate', 'tax_rule_version_id'] as $column) {
            $this->assertArrayNotHasKey($column, $validated['items'][0], "{$column} tidak boleh datang dari request.");
        }
        $this->assertArrayHasKey('taxes', $validated['items'][0]);
    }

    #[Test]
    public function accepts_a_sold_free_asset_only_up_to_what_was_delivered_for_the_same_order(): void {
        $asset = $this->makeAsset($this->assetItem);
        $asset->forceFill(['status' => [FormStatus::SOLD]])->save();
        $orderId = $this->assetSoItem->sales_order_id;
        $payload = fn (?string $order, int $quantity = 1): array => [
            'sales_order' => ['id' => $order],
            'items'       => [$this->freeAssetRow($asset, 'fa1', ['quantity' => $quantity])],
        ];

        $this->assertTrue($this->validate($payload($orderId))->errors()->has('items.0.asset.id'));

        $note = DeliveryNote::factory()->create(['referenceable_type' => SalesOrder::class, 'referenceable_id' => $orderId]);
        DeliveryNoteItem::create(['delivery_note_id' => $note->id, 'asset_id' => $asset->id, 'quantity' => 1, 'valuation_rates' => [], 'processed_at' => now()]);

        $this->assertFalse($this->validate($payload($orderId))->errors()->has('items.0.asset.id'));
        $this->assertTrue($this->validate($payload($orderId, 2))->errors()->has('items.0.asset.id'));
        $this->assertTrue($this->validate($payload(null))->errors()->has('items.0.asset.id'));
    }

    /** Keputusan pemilik produk 31 Desember 2026: faktur atas SO memakai pelanggan SO itu. */
    #[Test]
    public function rejects_a_customer_other_than_the_customer_of_the_sales_order(): void {
        $orderId = $this->regularSoItem->sales_order_id;
        $owner   = DB::table('sales_orders')->where('id', $orderId)->value('customer_id');
        $other   = Customer::query()->create(['name' => 'Lain', 'is_disabled' => false])->id;
        $rows    = ['items' => [$this->soRow($this->regularSoItem, 'r1')]];

        $this->assertFalse($this->validate([...$rows, 'customer' => ['id' => $owner]])->errors()->has('customer.id'));
        // Tanpa header SO pun baris SO-nya diperiksa.
        $this->assertTrue($this->validate([...$rows, 'customer' => ['id' => $other]])->errors()->has('customer.id'));
        $this->assertTrue($this->validate([...$rows, 'sales_order' => ['id' => $orderId], 'customer' => ['id' => $other]])->errors()->has('customer.id'));
    }

    #[Test]
    public function a_sales_order_row_takes_only_a_unit_of_the_order_line_item(): void {
        $otherUnitId = (string) Str::ulid();
        DB::table('item_units')->insert([
            'id'         => $otherUnitId,
            'item_id'    => Item::factory()->create()->id,
            'unit_id'    => DB::table('item_units')->where('id', $this->unitId)->value('unit_id'),
            'order'      => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $validator = $this->validate(['items' => [$this->soRow($this->regularSoItem, 'r1', ['unit' => ['id' => $otherUnitId]])]]);

        $this->assertArrayHasKey('items.0.unit.id', $validator->errors()->toArray());
    }

    /** Persetujuan tidak memeriksa cabang aset, jadi aset cabang lain harus ditolak saat simpan. */
    #[Test]
    public function a_free_asset_from_another_branch_is_rejected(): void {
        $own   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $other = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $user  = User::factory()->create();
        $user->branches()->attach($own->id);
        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => $own->id]);
        Auth::login($user);
        $errors = function (Branch $branch): array {
            DB::table('assets')->where('id', $this->asset->id)->update(['branch_id' => $branch->id]);

            return $this->validate(['items' => [$this->freeAssetRow($this->asset)]])->errors()->get('items.0.asset.id');
        };

        $this->assertSame([__('sales/offSource.asset_not_in_active_branch')], $errors($other));
        $this->assertSame([], $errors($own));
    }
}
