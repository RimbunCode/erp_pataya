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
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetCompleteDataControllerTest extends TestCase {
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

        // Root cause (2026-08-31): PurchaseReceipt dipakai di makePurchaseReceipt()
        // helper tapi tidak ikut initPermissions() -> Laravel meng-cache daftar
        // "guardable columns" per model class (GuardsAttributes::isGuardableColumn())
        // dari schema SAAT ITU (belum ada kolom code/created_by_id, karena baru
        // ditambah runtime oleh initPermissions() — bukan migration). Cache itu
        // TIDAK PERNAH di-refresh sepanjang proses, jadi kalau test class lain
        // yang jalan SESUDAHNYA baru memanggil initPermissions() (nambah kolom
        // code di schema), mass-assignment tetap diam-diam nge-drop 'code' utk
        // SEMUA test PurchaseReceipt selanjutnya di proses yang sama -> NOT NULL
        // constraint violation di file yang sama sekali tidak terkait.
        foreach ([FormatingSeries::class, Asset::class, PurchaseReceipt::class] as $model) {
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

    private function grantAsset(array $permissions = ['select', 'read', 'write']): static {
        return $this->withSession([
            'permissions' => [
                Asset::class => [0 => [['model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($permissions, true)]]],
            ],
            'permissions_version' => '0|0|0|0',
        ]);
    }

    protected function tearDown(): void {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * FK purchase_receipt_id di assets tabel enforced (SQLite :memory: aktif
     * foreign_keys) — butuh record PurchaseReceipt beneran, bukan ULID acak.
     */
    private function makePurchaseReceipt(User $user): PurchaseReceipt {
        return BaseModel::withoutEvents(fn () => PurchaseReceipt::create([
            'code'          => 'PR-' . fake()->unique()->randomNumber(8),
            'date'          => now(),
            'created_by_id' => $user->id,
        ]));
    }

    public function test_completes_data_in_single_mode(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $receipt  = $this->makePurchaseReceipt($user);
        $asset    = Asset::factory()->create([
            'asset_category_id'   => null,
            'asset_location_id'   => null,
            'asset_quantity'      => 1,
            'purchase_receipt_id' => $receipt->id,
        ]);

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), [
                'mode'                 => 'single',
                'source_document_type' => 'purchase_receipt',
                'source_document_id'   => $asset->purchase_receipt_id,
                'asset_category'       => ['id' => $category->id],
                'asset_location'       => ['id' => $location->id],
            ])
            ->assertRedirect();

        $asset->refresh();
        $this->assertEquals($category->id, $asset->asset_category_id);
        $this->assertEquals($location->id, $asset->asset_location_id);
        $this->assertEquals(1, $asset->asset_quantity, 'asset_quantity tidak boleh berubah pada mode single.');
    }

    public function test_completes_data_in_split_mode_creates_multiple_assets_with_distinct_category_location(): void {
        $user      = User::factory()->create();
        $categoryA = AssetCategory::factory()->create();
        $categoryB = AssetCategory::factory()->create();
        $locationA = AssetLocation::factory()->create();
        $receipt   = $this->makePurchaseReceipt($user);
        $asset     = Asset::factory()->bulkQuantity()->create([
            'asset_category_id'   => null,
            'asset_location_id'   => null,
            'asset_quantity'      => 5,
            'purchase_receipt_id' => $receipt->id,
        ]);

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), [
                'mode'                 => 'split',
                'source_document_type' => 'purchase_receipt',
                'source_document_id'   => $asset->purchase_receipt_id,
                'rows'                 => [
                    ['asset_category' => ['id' => $categoryA->id], 'asset_location' => ['id' => $locationA->id], 'quantity' => 3],
                    ['asset_category' => ['id' => $categoryB->id], 'asset_location' => ['id' => $locationA->id], 'quantity' => 2],
                ],
            ])
            ->assertRedirect();

        $this->assertSoftDeleted($asset);
        $this->assertEquals(1, Asset::where('asset_category_id', $categoryA->id)->count());
        $this->assertEquals(1, Asset::where('asset_category_id', $categoryB->id)->count());
    }

    public function test_rejects_completion_when_asset_already_submitted(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $receipt  = $this->makePurchaseReceipt($user);
        $asset    = Asset::factory()->create([
            'asset_category_id'   => $category->id,
            'asset_location_id'   => $location->id,
            'status'              => [FormStatus::SUBMITTED],
            'purchase_receipt_id' => $receipt->id,
        ]);

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), [
                'mode'                 => 'single',
                'source_document_type' => 'purchase_receipt',
                'source_document_id'   => $asset->purchase_receipt_id,
                'asset_category'       => ['id' => $category->id],
                'asset_location'       => ['id' => $location->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => __('asset/asset.cannot_complete_after_submit')]);
    }

    public function test_rejects_split_rows_quantity_mismatch(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $receipt  = $this->makePurchaseReceipt($user);
        $asset    = Asset::factory()->bulkQuantity()->create([
            'asset_category_id'   => null,
            'asset_location_id'   => null,
            'asset_quantity'      => 3,
            'purchase_receipt_id' => $receipt->id,
        ]);

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), [
                'mode'                 => 'split',
                'source_document_type' => 'purchase_receipt',
                'source_document_id'   => $asset->purchase_receipt_id,
                'rows'                 => [
                    ['asset_category' => ['id' => $category->id], 'asset_location' => ['id' => $location->id], 'quantity' => 5],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows']);
    }

    public function test_rejects_missing_category_or_location_in_single_mode(): void {
        $user  = User::factory()->create();
        $asset = Asset::factory()->create([
            'asset_category_id' => null,
            'asset_location_id' => null,
        ]);

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), ['mode' => 'single'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['asset_category_id', 'asset_location_id', 'source_document_type', 'source_document_id']);
    }

    /**
     * Requirement 6.6: aksi ini hanya boleh dipakai dari halaman dokumen
     * Purchase yang benar-benar jadi sumber Asset tersebut — mencegah user
     * melengkapi Asset milik dokumen lain lewat manipulasi request langsung.
     */
    public function test_rejects_completion_when_source_document_does_not_match(): void {
        $user         = User::factory()->create();
        $category     = AssetCategory::factory()->create();
        $location     = AssetLocation::factory()->create();
        $receipt      = $this->makePurchaseReceipt($user);
        $otherReceipt = $this->makePurchaseReceipt($user);
        $asset        = Asset::factory()->create([
            'asset_category_id'   => null,
            'asset_location_id'   => null,
            'purchase_receipt_id' => $receipt->id,
        ]);

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), [
                'mode'                 => 'single',
                'source_document_type' => 'purchase_receipt',
                'source_document_id'   => $otherReceipt->id, // beda dari asset->purchase_receipt_id
                'asset_category'       => ['id' => $category->id],
                'asset_location'       => ['id' => $location->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_document_id']);

        $asset->refresh();
        $this->assertNull($asset->asset_category_id, 'Asset tidak boleh berubah kalau source document tidak cocok.');
    }

    public function test_completion_requires_write_permission(): void {
        $asset = Asset::factory()->create(['asset_category_id' => null, 'asset_location_id' => null]);

        $this->grantAsset(['select', 'read'])->actingAs(User::factory()->create())
            ->putJson(route('assets.completeData', $asset), ['mode' => 'single'])
            ->assertForbidden();
    }

    public function test_split_rejects_fractional_quantities(): void {
        $user     = User::factory()->create();
        $category = AssetCategory::factory()->create();
        $location = AssetLocation::factory()->create();
        $receipt  = $this->makePurchaseReceipt($user);
        $asset    = Asset::factory()->bulkQuantity()->create([
            'asset_category_id'   => null,
            'asset_location_id'   => null,
            'asset_quantity'      => 1,
            'purchase_receipt_id' => $receipt->id,
        ]);
        $row = ['asset_category' => ['id' => $category->id], 'asset_location' => ['id' => $location->id], 'quantity' => 0.5];

        $this->grantAsset()->actingAs($user)
            ->putJson(route('assets.completeData', $asset), [
                'mode'                 => 'split',
                'source_document_type' => 'purchase_receipt',
                'source_document_id'   => $receipt->id,
                'rows'                 => [$row, $row],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.0.quantity', 'rows.1.quantity']);
    }

    public function test_user_of_another_branch_cannot_complete(): void {
        $own   = Branch::create(['name' => 'Cabang A', 'code' => 'CBA', 'is_main_branch' => false]);
        $other = Branch::create(['name' => 'Cabang B', 'code' => 'CBB', 'is_main_branch' => false]);
        $asset = Asset::factory()->create(['asset_location_id' => AssetLocation::factory()->create(['branch_id' => $other->id])->id]);

        $user = User::factory()->create();
        $user->branches()->sync([$own->id]);
        BranchScopeCache::forget();

        $this->grantAsset()->withSession(['currentBranch' => $own->id])->actingAs($user)
            ->putJson(route('assets.completeData', $asset), ['mode' => 'single'])
            ->assertNotFound();
    }
}
