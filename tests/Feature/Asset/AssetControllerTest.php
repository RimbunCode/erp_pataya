<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\Supplier;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AssetControllerTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        // Aset dijaga menurut cabang (29 Desember 2026); skenario di sini bukan soal cabang, jadi penggunanya cabang utama.
        $main = Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true]);
        User::created(fn (User $user) => $user->branches()->attach($main->id));

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            HandleInertiaRequests::class,
            LanguageMiddleware::class,
        ]);

        // initPermissions() bukan cuma soal permission -- ia juga
        // runtime-patch kolom shared trait (Submitable: status/code/
        // branch_id/dst; TreeView: parent_id/lft/rgt/depth) via
        // Schema::hasColumn() check (lihat DataTable::initPermissions()).
        // Semua model submitable/tree yang dipakai helper test ini (termasuk
        // PurchaseOrder/PurchaseReceipt/PurchaseInvoice/Supplier untuk
        // consistency test PO) WAJIB disertakan di sini, atau create()-nya
        // gagal "no column named ..." tergantung urutan/isolasi test run.
        foreach ([
            FormatingSeries::class, Asset::class,
            Supplier::class,
            PurchaseOrder::class, PurchaseReceipt::class, PurchaseInvoice::class,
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
    }

    /**
     * AssetService::create()/update() memakai DB::beginTransaction() manual TANPA
     * try/catch + rollback (bug produksi terpisah — lihat catatan di
     * test_store_fails_due_to_missing_code_on_create). Ketika exception terjadi
     * di dalam transaksi itu, transaksi tertinggal terbuka dan merusak test
     * berikutnya ("cannot start a transaction within a transaction"). Rollback
     * paksa di sini murni test hygiene — TIDAK menutupi bug produksinya, yang
     * tetap perlu diperbaiki di AssetService itu sendiri.
     */
    protected function tearDown(): void {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function permissions(): array {
        return [
            'permissions' => [
                Asset::class => [
                    0 => [
                        [
                            'model'        => Asset::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => [
                                'select' => true,
                                'read'   => true,
                                'write'  => true,
                                'create' => true,
                                'delete' => true,
                                'submit' => true,
                                'cancel' => true,
                                'amend'  => true,
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * [FIXED] Sebelumnya AssetService::create() tidak pernah mengisi `code`
     * (kolom NOT NULL) — cuma diisi di submit(). Sekarang create() memanggil
     * FormatingSeries::generate(Asset::class, $data, true) untuk kode DRAFT
     * (isDraft=true, nomor urut terpisah dari kode final submit), sesuai
     * keputusan desain: kode draft di create(), kode final di submit().
     */
    public function test_store_creates_asset_with_draft_code(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $item     = ItemFactory::new()->create(['is_fixed_asset' => true]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'            => 'Toyota Avanza B 1234 XYZ',
                'asset_category'        => ['id' => $category->id],
                'asset_location'        => ['id' => $location->id],
                'item_id'               => $item->id,
                'asset_quantity'        => 1,
                'ownership_type'        => 'company',
                'gross_purchase_amount' => 250_000_000,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('assets', [
            'asset_name' => 'Toyota Avanza B 1234 XYZ',
        ]);

        $asset = Asset::where('asset_name', 'Toyota Avanza B 1234 XYZ')->firstOrFail();
        $this->assertNotEmpty($asset->code);
    }

    public function test_store_requires_asset_name_and_category_and_location(): void {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['asset_name', 'asset_category.id', 'asset_location.id']);
    }

    public function test_update_modifies_existing_asset(): void {
        $user  = User::factory()->create();
        $item  = ItemFactory::new()->create(['is_fixed_asset' => true]);
        $asset = Asset::factory()->create(['asset_name' => 'Lama', 'item_id' => $item->id]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'     => 'Baru',
                'asset_category' => ['id' => $asset->asset_category_id],
                'asset_location' => ['id' => $asset->asset_location_id],
                'item_id'        => $item->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('assets', [
            'id'         => $asset->id,
            'asset_name' => 'Baru',
        ]);
    }

    /**
     * [FIXED] Form.jsx (FE asli) mengirim `item` sebagai objek relasi utuh
     * ({id, name, ...}), BUKAN `item_id` flat -- prepareForValidation() harus
     * menormalisasi ini sebelum rule `item_id` required dievaluasi, kalau
     * tidak field yang sudah dipilih user di layar tetap ditolak "required".
     */
    public function test_update_accepts_item_as_nested_relation_object_from_fe(): void {
        $user  = User::factory()->create();
        $item  = ItemFactory::new()->create(['is_fixed_asset' => true]);
        $asset = Asset::factory()->create(['item_id' => null]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'     => $asset->asset_name,
                'asset_category' => ['id' => $asset->asset_category_id],
                'asset_location' => ['id' => $asset->asset_location_id],
                'item'           => ['id' => $item->id, 'name' => $item->name],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('assets', [
            'id'      => $asset->id,
            'item_id' => $item->id,
        ]);
    }

    /**
     * [FIXED] AssetRequest sekarang memvalidasi ownership exclusivity
     * (Requirement 4.3-4.5) via withValidator() — ownership_type=supplier tanpa
     * ownership sekarang ditolak HTTP 422, bukan lolos ke model.
     */
    public function test_ownership_exclusivity_rejected_at_request_level(): void {
        $user  = User::factory()->create();
        $item  = ItemFactory::new()->create(['is_fixed_asset' => true]);
        $asset = Asset::factory()->create(['item_id' => $item->id]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'     => $asset->asset_name,
                'asset_category' => ['id' => $asset->asset_category_id],
                'asset_location' => ['id' => $asset->asset_location_id],
                'item_id'        => $item->id,
                'ownership_type' => 'supplier',
                // ownership sengaja TIDAK diisi
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ownership']);
    }

    /**
     * [FIXED] ownership_type=company tidak mewajibkan ownership — tidak ada
     * model Company (app single-tenant); beda dengan supplier/customer yang
     * memang punya entitas untuk dipilih.
     */
    public function test_ownership_type_company_does_not_require_ownership(): void {
        $user  = User::factory()->create();
        $item  = ItemFactory::new()->create(['is_fixed_asset' => true]);
        $asset = Asset::factory()->create(['item_id' => $item->id]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'     => $asset->asset_name,
                'asset_category' => ['id' => $asset->asset_category_id],
                'asset_location' => ['id' => $asset->asset_location_id],
                'item_id'        => $item->id,
                'ownership_type' => 'company',
                // ownership sengaja TIDAK diisi — tidak wajib
            ])
            ->assertRedirect();
    }

    /**
     * Payload update minimal valid + override ownership (spec asset-ownership-morph
     * Requirement 4). Asset di-create lewat factory (tanpa memicu validasi request).
     */
    private function putOwnership(array $ownership): TestResponse {
        $user  = User::factory()->create();
        $item  = ItemFactory::new()->create(['is_fixed_asset' => true]);
        $asset = Asset::factory()->create(['item_id' => $item->id]);

        return $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'     => $asset->asset_name,
                'asset_category' => ['id' => $asset->asset_category_id],
                'asset_location' => ['id' => $asset->asset_location_id],
                'item_id'        => $item->id,
                ...$ownership,
            ]);
    }

    private function makeSupplier(): Supplier {
        // withoutEvents: hook audit memanggil toArray() dan Supplier::getAddressAttribute()
        // crash bila country null (bug lama, lihat CreateAssetFromPurchaseListenerTest).
        return BaseModel::withoutEvents(
            fn () => Supplier::query()->create(['name' => 'Pemasok', 'is_disabled' => false]),
        );
    }

    public function test_supplier_ownership_with_matching_model_is_accepted_and_stored(): void {
        $supplier = $this->makeSupplier();

        $this->putOwnership([
            'ownership_type' => 'supplier',
            'ownership'      => ['id' => $supplier->id, 'thisModel' => Supplier::class],
        ])->assertRedirect();

        $this->assertSame(
            $supplier->id,
            Asset::query()->latest('created_at')->first()->ownership_id,
        );
    }

    public function test_ownership_model_must_match_type(): void {
        $supplier = $this->makeSupplier();

        $this->putOwnership([
            'ownership_type' => 'customer',
            'ownership'      => ['id' => $supplier->id, 'thisModel' => Supplier::class],
        ])->assertUnprocessable()->assertJsonValidationErrors(['ownership']);
    }

    public function test_ownership_must_exist_for_supplier_and_customer(): void {
        $this->putOwnership([
            'ownership_type' => 'supplier',
            'ownership'      => ['id' => (string) Str::ulid()],
        ])->assertUnprocessable()->assertJsonValidationErrors(['ownership']);
    }

    public function test_company_ownership_must_not_carry_an_owner(): void {
        $this->putOwnership([
            'ownership_type' => 'company',
            'ownership'      => ['id' => (string) Str::ulid()],
        ])->assertUnprocessable()->assertJsonValidationErrors(['ownership']);
    }

    public function test_customer_branch_only_allowed_for_customer_ownership(): void {
        $this->putOwnership([
            'ownership_type'               => 'company',
            'ownership_customer_branch_id' => (string) Str::ulid(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['ownership_customer_branch_id']);
    }

    /**
     * [FIXED] AssetRequest memvalidasi asset_quantity>1 lewat withValidator()
     * — ditolak HTTP 422 rapi kalau allow_bulk_quantity tidak dikirim true
     * (Spec asset-category-simplification: field milik Asset sendiri, bukan
     * lagi AssetCategory), bukan LogicException dari model hook.
     */
    public function test_rentable_quantity_rejected_at_request_level(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $item     = ItemFactory::new()->create(['is_fixed_asset' => true]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'     => 'Excavator Banyak',
                'asset_category' => ['id' => $category->id],
                'asset_location' => ['id' => $location->id],
                'item_id'        => $item->id,
                'asset_quantity' => 5,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['asset_quantity']);
    }

    /**
     * Spec asset-category-simplification, Requirement 2.2/4.2/4.3:
     * allow_bulk_quantity kini milik Asset sendiri, independen dari kategori.
     */
    public function test_allow_bulk_quantity_true_accepts_quantity_greater_than_one(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $item     = ItemFactory::new()->create(['is_fixed_asset' => true]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'          => 'Excavator Banyak',
                'asset_category'      => ['id' => $category->id],
                'asset_location'      => ['id' => $location->id],
                'item_id'             => $item->id,
                'asset_quantity'      => 5,
                'allow_bulk_quantity' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('assets', [
            'asset_name'          => 'Excavator Banyak',
            'allow_bulk_quantity' => true,
        ]);
    }

    // ─── Spec asset-management-purchase-integration-v2 ─────────────────────

    private function makeFixedAssetItem(): array {
        $item    = ItemFactory::new()->create(['is_fixed_asset' => true]);
        $variant = ItemVariantFactory::new()->create(['item_id' => $item->id]);

        return [$item, $variant];
    }

    private function makePurchaseOrderItem(ItemVariant $variant, float $quantity = 1, float $rate = 1000): PurchaseOrderItem {
        // PurchaseOrder::create() manual (BUKAN PurchaseOrderFactory) --
        // PurchaseOrderFactory::definition() eager-execute
        // SupplierFactory::new()->create() di dalam array literal, jadi
        // override supplier_id=>null di create([...]) TIDAK mencegah side
        // effect itu (SupplierFactory dipanggil DULUAN sebelum override
        // diterapkan). Test ini tidak butuh Supplier sama sekali
        // (supplier_id nullable), jadi manual create lebih simpel.
        $user = User::factory()->create();
        $po   = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-' . fake()->unique()->randomNumber(8),
            'date'          => now(),
            'supplier_id'   => null,
            'created_by_id' => $user->id,
            'status'        => [FormStatus::SUBMITTED],
        ]));

        return PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id'           => $variant->id,
            'quantity'          => $quantity,
            'rate'              => $rate,
        ]);
    }

    private function makeReceiptItem(ItemVariant $variant, ?PurchaseOrderItem $poItem = null, float $quantity = 1): PurchaseReceiptItem {
        $user    = User::factory()->create();
        $receipt = BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'          => 'PR-' . fake()->unique()->randomNumber(8),
            'date'          => now(),
            'created_by_id' => $user->id,
            'status'        => [FormStatus::SUBMITTED],
        ]));

        return PurchaseReceiptItem::create([
            'purchase_receipt_id'    => $receipt->id,
            'purchase_order_item_id' => $poItem?->id,
            'item_id'                => $variant->id,
            'quantity'               => $quantity,
        ]);
    }

    private function makeInvoiceItem(ItemVariant $variant, ?PurchaseOrderItem $poItem = null, float $quantity = 1, float $rate = 1000): PurchaseInvoiceItem {
        $user    = User::factory()->create();
        $invoice = BaseModel::withoutEvents(fn () => PurchaseInvoice::create([
            'code'          => 'PI-' . fake()->unique()->randomNumber(8),
            'date'          => now(),
            'created_by_id' => $user->id,
            'status'        => [FormStatus::SUBMITTED],
        ]));

        $invoiceItem = PurchaseInvoiceItem::create([
            'purchase_invoice_id'    => $invoice->id,
            'purchase_order_item_id' => $poItem?->id,
            'item_id'                => $variant->id,
            'quantity'               => $quantity,
            'rate'                   => $rate,
        ]);

        // basic_amount/amount adalah generated column (quantity * rate) --
        // refresh supaya instance PHP tidak stale (Eloquent tidak otomatis
        // membaca ulang generated column setelah create()).
        return $invoiceItem->refresh();
    }

    public function test_item_id_must_be_fixed_asset(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $item     = ItemFactory::new()->create(['is_fixed_asset' => false]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'     => 'Non Fixed Asset Item',
                'asset_category' => ['id' => $category->id],
                'asset_location' => ['id' => $location->id],
                'item_id'        => $item->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['item_id']);
    }

    public function test_purchase_receipt_item_already_converted_rejected(): void {
        $user             = User::factory()->create();
        $category         = AssetCategory::factory()->create();
        $location         = AssetLocation::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $receiptItem      = $this->makeReceiptItem($variant);

        Asset::factory()->create([
            'item_id'                  => $item->id,
            'asset_category_id'        => $category->id,
            'asset_location_id'        => $location->id,
            'purchase_receipt_item_id' => $receiptItem->id,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'               => 'Sudah Dikonversi',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'asset_quantity'           => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purchase_receipt_item_id']);
    }

    public function test_an_invoice_row_billing_the_receipt_row_without_a_purchase_order_is_accepted(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $receiptItem      = $this->makeReceiptItem($variant);
        $invoiceItem      = $this->makeInvoiceItem($variant);
        $invoiceItem->forceFill(['purchase_receipt_item_id' => $receiptItem->id])->saveQuietly();
        $asset = Asset::factory()->create([
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $receiptItem->id,
            'purchase_invoice_item_id' => $invoiceItem->id,
            'net_purchase_amount'      => 1000,
            'gross_purchase_amount'    => 1000,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'               => 'Tanpa PO',
                'asset_category'           => ['id' => $asset->asset_category_id],
                'asset_location'           => ['id' => $asset->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'purchase_invoice_item_id' => $invoiceItem->id,
                'asset_quantity'           => 1,
            ])
            ->assertRedirect();
    }

    public function test_a_revision_may_keep_the_purchase_link_only_while_its_origin_is_dead(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $receiptItem      = $this->makeReceiptItem($variant);
        $origin           = Asset::factory()->create(['item_id' => $item->id, 'purchase_receipt_item_id' => $receiptItem->id, 'status' => [FormStatus::ACTIVE]]);
        $revision         = Asset::factory()->create(['item_id' => $item->id, 'purchase_receipt_item_id' => $receiptItem->id, 'amended_from_id' => $origin->id]);
        $save             = fn (array $extra = []) => $this->actingAs($user)->withSession($this->permissions())->putJson(route('assets.update', $revision), [
            'asset_name'               => 'Revisi',
            'asset_category'           => ['id' => $revision->asset_category_id],
            'asset_location'           => ['id' => $revision->asset_location_id],
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $receiptItem->id,
            'asset_quantity'           => 1,
            ...$extra,
        ]);

        $save()->assertUnprocessable()->assertJsonValidationErrors(['purchase_receipt_item_id']);

        $origin->forceFill(['status' => [FormStatus::REJECTED]])->saveQuietly();
        $save()->assertRedirect();

        // Isian opsional yang dikosongkan menjadi 0; harga perolehan yang dikosongkan ditolak.
        $save(['additional_asset_cost' => null, 'expected_value_after_useful_life' => null])->assertRedirect();
        $this->assertSame([0.0, 0.0], [(float) $revision->fresh()->additional_asset_cost, (float) $revision->fresh()->expected_value_after_useful_life]);
        $blank = $save(['gross_purchase_amount' => null])->assertUnprocessable();
        $this->assertStringContainsString('required', $blank->json('errors.gross_purchase_amount.0'));

        // Dokumen yang sudah keluar dari draft tidak dapat diubah.
        $revision->forceFill(['status' => [FormStatus::ACTIVE]])->saveQuietly();
        $save()->assertUnprocessable()->assertJsonValidationErrors(['status' => __('core/errors.update_not_draft')]);
    }

    public function test_a_split_piece_can_be_edited_while_sharing_its_receipt_row(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $receiptItem      = $this->makeReceiptItem($variant, quantity: 3);
        $make             = fn (int $quantity) => Asset::factory()->create([
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $receiptItem->id,
            'asset_quantity'           => $quantity,
            'allow_bulk_quantity'      => true,
        ]);
        $piece = $make(1);
        $make(2);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $piece), [
                'asset_name'               => 'Pecahan',
                'asset_category'           => ['id' => $piece->asset_category_id],
                'asset_location'           => ['id' => $piece->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'asset_quantity'           => 1,
            ])
            ->assertRedirect();

        $this->assertEquals(1, $piece->fresh()->asset_quantity);
    }

    public function test_a_split_piece_keeps_its_values_when_saved_with_both_links(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $poItem           = $this->makePurchaseOrderItem($variant, quantity: 3);
        $receiptItem      = $this->makeReceiptItem($variant, $poItem, quantity: 3);
        $invoiceItem      = $this->makeInvoiceItem($variant, $poItem, quantity: 3);
        $make             = fn (int $quantity) => Asset::factory()->create([
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $receiptItem->id,
            'purchase_invoice_item_id' => $invoiceItem->id,
            'asset_quantity'           => $quantity,
            'allow_bulk_quantity'      => true,
            'net_purchase_amount'      => $quantity * 1000,
            'gross_purchase_amount'    => $quantity * 1000,
        ]);
        $piece = $make(1);
        $make(2);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $piece), [
                'asset_name'               => 'Pecahan',
                'asset_category'           => ['id' => $piece->asset_category_id],
                'asset_location'           => ['id' => $piece->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'purchase_invoice_item_id' => $invoiceItem->id,
                'asset_quantity'           => 1,
            ])
            ->assertRedirect();

        $piece->refresh();
        $this->assertEquals([1, 1000, 1000], [(int) $piece->asset_quantity, (int) $piece->net_purchase_amount, (int) $piece->gross_purchase_amount]);
    }

    public function test_a_single_unit_asset_cannot_be_relinked_to_a_bulk_receipt_row(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $asset            = Asset::factory()->create(['item_id' => $item->id, 'purchase_receipt_item_id' => $this->makeReceiptItem($variant)->id]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $asset), [
                'asset_name'               => 'Pindah baris',
                'asset_category'           => ['id' => $asset->asset_category_id],
                'asset_location'           => ['id' => $asset->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $this->makeReceiptItem($variant, quantity: 5)->id,
                'asset_quantity'           => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['asset_quantity']);
    }

    public function test_a_new_invoice_link_is_limited_by_the_invoice_row_quantity(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $poItem           = $this->makePurchaseOrderItem($variant, quantity: 3);
        $receiptItem      = $this->makeReceiptItem($variant, $poItem, quantity: 3);
        $invoiceItem      = $this->makeInvoiceItem($variant, $poItem, quantity: 1);
        $make             = fn (?string $invoiceItemId) => Asset::factory()->create([
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $receiptItem->id,
            'purchase_invoice_item_id' => $invoiceItemId,
            'asset_quantity'           => 1,
        ]);
        $make($invoiceItem->id);
        $piece = $make(null);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $piece), [
                'asset_name'               => 'Pecahan',
                'asset_category'           => ['id' => $piece->asset_category_id],
                'asset_location'           => ['id' => $piece->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'purchase_invoice_item_id' => $invoiceItem->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purchase_invoice_item_id']);
    }

    public function test_the_last_live_piece_can_be_edited_when_its_siblings_are_canceled(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $receiptItem      = $this->makeReceiptItem($variant, quantity: 3);
        $make             = fn (int $quantity, FormStatus $status) => Asset::factory()->create([
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $receiptItem->id,
            'asset_quantity'           => $quantity,
            'allow_bulk_quantity'      => true,
            'status'                   => [$status],
        ]);
        $piece = $make(1, FormStatus::DRAFT);
        $make(2, FormStatus::CANCELED);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $piece), [
                'asset_name'               => 'Pecahan terakhir',
                'asset_category'           => ['id' => $piece->asset_category_id],
                'asset_location'           => ['id' => $piece->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
            ])
            ->assertRedirect();
    }

    public function test_assets_from_two_receipts_billed_by_one_invoice_row_stay_editable(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $poItem           = $this->makePurchaseOrderItem($variant, quantity: 2);
        $invoiceItem      = $this->makeInvoiceItem($variant, $poItem, quantity: 2);
        $make             = fn (PurchaseReceiptItem $row) => Asset::factory()->create([
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $row->id,
            'purchase_invoice_item_id' => $invoiceItem->id,
            'asset_quantity'           => 1,
        ]);
        $first = $make($this->makeReceiptItem($variant, $poItem));
        $make($this->makeReceiptItem($variant, $poItem));

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->putJson(route('assets.update', $first), [
                'asset_name'               => 'Penerimaan pertama',
                'asset_category'           => ['id' => $first->asset_category_id],
                'asset_location'           => ['id' => $first->asset_location_id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $first->purchase_receipt_item_id,
                'purchase_invoice_item_id' => $invoiceItem->id,
            ])
            ->assertRedirect();
    }

    public function test_a_new_link_must_point_to_an_effective_document(): void {
        $user             = User::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $asset            = Asset::factory()->create(['item_id' => $item->id]);
        $row              = $this->makeReceiptItem($variant);
        $save             = fn () => $this->actingAs($user)->withSession($this->permissions())->putJson(route('assets.update', $asset), [
            'asset_name'               => 'Tautan',
            'asset_category'           => ['id' => $asset->asset_category_id],
            'asset_location'           => ['id' => $asset->asset_location_id],
            'item_id'                  => $item->id,
            'purchase_receipt_item_id' => $row->id,
        ]);

        foreach ([FormStatus::DRAFT, FormStatus::CANCELED] as $status) {
            $row->purchaseReceipt->forceFill(['status' => [$status]])->saveQuietly();
            $save()->assertUnprocessable()->assertJsonValidationErrors(['purchase_receipt_item_id']);
        }
        $row->purchaseReceipt->forceFill(['status' => [FormStatus::SUBMITTED], 'return_against_id' => $this->makeReceiptItem($variant)->purchase_receipt_id])->saveQuietly();
        $save()->assertUnprocessable()->assertJsonValidationErrors(['purchase_receipt_item_id']);

        // Tautan yang sudah tersimpan tidak dinilai ulang.
        $asset->forceFill(['purchase_receipt_item_id' => $row->id])->saveQuietly();
        $save()->assertRedirect();
    }

    public function test_a_new_link_to_another_branch_is_reported_as_missing(): void {
        $own              = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $other            = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        [$item, $variant] = $this->makeFixedAssetItem();
        $row              = $this->makeReceiptItem($variant);
        $row->purchaseReceipt->forceFill(['branch_id' => $other->id])->saveQuietly();
        $user = User::factory()->create();
        $user->branches()->sync([$own->id]);
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create(['branch_id' => $own->id]);
        $store    = fn (string $rowId, string $name = 'Cabang lain') => $this->actingAs($user)
            ->withSession([...$this->permissions(), 'currentBranch' => $own->id])
            ->postJson(route('assets.store'), [
                'asset_name'               => $name,
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $rowId,
            ]);

        foreach ([$row->id, (string) Str::ulid()] as $rowId) {
            foreach (['Cabang lain', ''] as $name) {
                $this->assertSame(
                    [__('validation.exists', ['attribute' => 'purchase_receipt_item_id'])],
                    $store($rowId, $name)->assertUnprocessable()->json('errors.purchase_receipt_item_id'),
                );
            }
        }

        // Cabang lain yang boleh dipakai pengguna diterima, dengan tanggal dari dokumennya.
        $user->branches()->sync([$own->id, $other->id]);
        BranchScopeCache::forget();
        $store($row->id)->assertRedirect();
        $this->assertNotNull(Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $row->id)->firstOrFail()->purchase_date);
    }

    public function test_purchase_receipt_item_mismatched_item_rejected(): void {
        $user         = User::factory()->create();
        $category     = AssetCategory::factory()->create();
        $location     = AssetLocation::factory()->create();
        [, $variantA] = $this->makeFixedAssetItem();
        [$itemB]      = $this->makeFixedAssetItem();
        $receiptItem  = $this->makeReceiptItem($variantA);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'               => 'Item Mismatch',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $itemB->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'asset_quantity'           => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purchase_receipt_item_id']);
    }

    /**
     * asset_quantity SELALU di-override server-side dari baris Receipt
     * (AssetService::applyPurchaseLinkOverrides) -- nilai yang dikirim FE
     * (999, sengaja salah di sini) diabaikan, bukan ditolak. Ini disengaja:
     * FE tidak wajib bisa menghitung nilai akurat sendiri (lihat gap
     * `rate`/`amount` PurchaseInvoiceItem yang ter-gate visibleFor untuk user
     * tanpa akses Purchase -- backend jadi satu-satunya sumber kebenaran).
     */
    public function test_asset_quantity_is_overridden_from_receipt_item_regardless_of_sent_value(): void {
        $user = User::factory()->create();
        // allow_bulk_quantity=true eksplisit -- quantity 3 (dari override
        // Receipt) dicek DUA layer: AssetRequest::validateRentableQuantity()
        // DAN Asset::booted() saving hook, keduanya kini baca field yang sama
        // (allow_bulk_quantity milik Asset sendiri). Default false, jadi wajib
        // dikirim eksplisit di payload di sini.
        $category         = AssetCategory::factory()->create();
        $location         = AssetLocation::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $receiptItem      = $this->makeReceiptItem($variant, quantity: 3);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'               => 'Quantity Overridden',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'asset_quantity'           => 999,
                'allow_bulk_quantity'      => true,
            ])
            ->assertRedirect();

        $asset = Asset::where('asset_name', 'Quantity Overridden')->firstOrFail();
        $this->assertEquals(3, $asset->asset_quantity);
    }

    public function test_net_purchase_amount_is_overridden_from_invoice_item_regardless_of_sent_value(): void {
        $user             = User::factory()->create();
        $category         = AssetCategory::factory()->create();
        $location         = AssetLocation::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $invoiceItem      = $this->makeInvoiceItem($variant, quantity: 1, rate: 1000);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'               => 'Amount Overridden',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $item->id,
                'purchase_invoice_item_id' => $invoiceItem->id,
                'net_purchase_amount'      => 999999,
            ])
            ->assertRedirect();

        $asset = Asset::where('asset_name', 'Amount Overridden')->firstOrFail();
        $this->assertEquals($invoiceItem->basic_amount, $asset->net_purchase_amount);
        $this->assertEquals($invoiceItem->amount, $asset->gross_purchase_amount);
    }

    public function test_receipt_and_invoice_from_different_purchase_order_rejected(): void {
        $user             = User::factory()->create();
        $category         = AssetCategory::factory()->create();
        $location         = AssetLocation::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $poItemA          = $this->makePurchaseOrderItem($variant);
        $poItemB          = $this->makePurchaseOrderItem($variant);
        $receiptItem      = $this->makeReceiptItem($variant, $poItemA);
        $invoiceItem      = $this->makeInvoiceItem($variant, $poItemB);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'               => 'PO Berbeda',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $item->id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'purchase_invoice_item_id' => $invoiceItem->id,
                'asset_quantity'           => 1,
                'net_purchase_amount'      => $invoiceItem->basic_amount,
                'gross_purchase_amount'    => $invoiceItem->amount,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purchase_invoice_item_id']);
    }

    public function test_receipt_and_invoice_from_same_purchase_order_accepted(): void {
        $user = User::factory()->create();
        // allow_bulk_quantity=true -- quantity 2, lihat catatan di
        // test_asset_quantity_is_overridden_from_receipt_item_regardless_of_sent_value.
        $category         = AssetCategory::factory()->create();
        $location         = AssetLocation::factory()->create();
        [$item, $variant] = $this->makeFixedAssetItem();
        $poItem           = $this->makePurchaseOrderItem($variant, quantity: 2, rate: 5000);
        $receiptItem      = $this->makeReceiptItem($variant, $poItem, quantity: 2);
        $invoiceItem      = $this->makeInvoiceItem($variant, $poItem, quantity: 2, rate: 5000);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->postJson(route('assets.store'), [
                'asset_name'               => 'PO Sama',
                'asset_category'           => ['id' => $category->id],
                'asset_location'           => ['id' => $location->id],
                'item_id'                  => $item->id,
                'purchase_receipt_id'      => $receiptItem->purchase_receipt_id,
                'purchase_receipt_item_id' => $receiptItem->id,
                'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
                'purchase_invoice_item_id' => $invoiceItem->id,
                'asset_quantity'           => 2,
                'net_purchase_amount'      => $invoiceItem->basic_amount,
                'gross_purchase_amount'    => $invoiceItem->amount,
                'allow_bulk_quantity'      => true,
            ])
            ->assertRedirect();

        $asset = Asset::where('asset_name', 'PO Sama')->firstOrFail();
        $this->assertEquals($receiptItem->id, $asset->purchase_receipt_item_id);
        $this->assertEquals($invoiceItem->id, $asset->purchase_invoice_item_id);
    }

    /** QA RT35A-5: aset buatan job antrean tidak punya pembuat; izin yang menentukan. */
    public function test_an_asset_without_creator_is_submitted_by_permission_but_not_by_only_creator(): void {
        $asset = Asset::factory()->create([
            'item_id' => ItemFactory::new()->create(['is_fixed_asset' => true])->id,
            'status'  => [FormStatus::DRAFT],
        ]);
        $this->assertNull($asset->created_by_id);
        $user                                                       = User::factory()->create();
        $onlyOwn                                                    = $this->permissions();
        $onlyOwn['permissions'][Asset::class][0][0]['only_creator'] = true;

        $this->actingAs($user)->withSession($onlyOwn)->put(route('assets.submit', $asset))->assertForbidden();
        $this->actingAs($user)->withSession($this->permissions())->put(route('assets.submit', $asset))->assertRedirect();

        $this->assertNotContains(FormStatus::DRAFT, (array) $asset->fresh()->status);
    }

    // Guard kelengkapan pembelian di AssetService::submit() (Requirement 7)
    // di-test di tests/Unit/Asset/AssetServiceSubmitGuardTest.php -- LogicException
    // dari submit() dirender sebagai HTTP 500 (bukan 422, tidak ada mapping
    // ValidationException), jadi pola test resmi yang sudah ada untuk guard
    // ini adalah unit test langsung ke Service, bukan lewat HTTP feature test.
}
