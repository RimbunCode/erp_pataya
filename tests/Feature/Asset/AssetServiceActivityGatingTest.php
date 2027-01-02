<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use App\Services\Asset\AssetServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Support\AffiliatesWithMainBranch;
use Tests\TestCase;

class AssetServiceActivityGatingTest extends TestCase {
    use AffiliatesWithMainBranch, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            HandleInertiaRequests::class,
            LanguageMiddleware::class,
        ]);

        foreach ([FormatingSeries::class, Asset::class, AssetService::class] as $model) {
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

    protected function tearDown(): void {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function permissions(): array {
        return [
            'permissions' => [
                AssetService::class => [
                    0 => [
                        [
                            'model'        => AssetService::class,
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

    public function test_creating_activity_on_draft_service_is_rejected(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset   = Asset::factory()->create();
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->post(route('assetServices.activities.store', $service), [
                'action_date' => now()->toDateTimeString(),
                'description' => 'test',
                'status'      => FormStatus::IN_PROGRESS->value,
            ])
            ->assertSessionHasErrors('status');
    }

    public function test_creating_activity_on_approved_service_is_accepted(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset = Asset::factory()->create();
        // NEED_CONFIRMATION, bukan APPROVED lagi -- spec asset-service-progress-workflow
        // Req 1 AC2, APPROVED tidak lagi persisten pasca-onApproved().
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
            'status'   => [FormStatus::NEED_CONFIRMATION],
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->post(route('assetServices.activities.store', $service), [
                'action_date' => now()->toDateTimeString(),
                'description' => 'test',
                'status'      => FormStatus::IN_PROGRESS->value,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('asset_service_activities', [
            'asset_service_id' => $service->id,
            'description'      => 'test',
        ]);
    }

    /**
     * Requirement 9 AC8: action_date tidak boleh sebelum activity pertama.
     */
    public function test_action_date_before_first_activity_is_rejected(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset   = Asset::factory()->create();
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
            'status'   => [FormStatus::IN_PROGRESS],
        ]);
        $service->activities()->create([
            'action_date' => now(),
            'description' => 'pertama',
            'status'      => FormStatus::IN_PROGRESS,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->post(route('assetServices.activities.store', $service), [
                'action_date' => now()->subDay()->toDateTimeString(),
                'description' => 'backdate ekstrem',
                'status'      => FormStatus::WAITING->value,
            ])
            ->assertSessionHasErrors('action_date');

        $this->assertDatabaseMissing('asset_service_activities', ['description' => 'backdate ekstrem']);
    }

    public function test_the_first_activity_can_be_moved_earlier(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => Asset::factory()->create()->id,
            'status'   => [FormStatus::IN_PROGRESS],
        ]);
        $activity = $service->activities()->create([
            'action_date' => now(),
            'description' => 'pertama',
            'status'      => FormStatus::IN_PROGRESS,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->put(route('assetServices.activities.update', $activity), [
                'action_date' => now()->subMinutes(15)->toDateTimeString(),
                'description' => 'dikoreksi',
                'status'      => FormStatus::IN_PROGRESS->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('dikoreksi', $activity->fresh()->description);
    }

    public function test_only_creator_cannot_change_an_activity_of_another_users_service(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $service = AssetService::factory()->create([
            'type'          => AssetServiceType::REPAIR,
            'asset_id'      => Asset::factory()->create()->id,
            'status'        => [FormStatus::IN_PROGRESS],
            'created_by_id' => User::factory()->create()->id,
        ]);
        $activity    = $service->activities()->create(['action_date' => now(), 'description' => 'asli', 'status' => FormStatus::IN_PROGRESS]);
        $permissions = $this->permissions();

        $permissions['permissions'][AssetService::class][0][0]['only_creator'] = true;

        $this->actingAs($user)
            ->withSession($permissions)
            ->put(route('assetServices.activities.update', $activity), [
                'action_date' => now()->toDateTimeString(),
                'description' => 'ubah',
                'status'      => FormStatus::IN_PROGRESS->value,
            ])
            ->assertForbidden();

        $this->assertSame('asli', $activity->fresh()->description);
    }

    public function test_a_consumed_item_unit_must_belong_to_its_item(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $variant = ItemVariant::factory()->create();
        $unit    = Unit::create(['code' => 'PCS-CI', 'name' => 'Pieces', 'conversion_factor' => 1]);
        $foreign = ItemUnit::create(['item_id' => Item::factory()->create()->id, 'unit_id' => $unit->id, 'conversion_factor' => 100]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->post(route('assetServices.store'), [
                'type'          => 'repair',
                'asset'         => ['id' => Asset::factory()->create()->id],
                'failure_date'  => now()->toDateString(),
                'consumedItems' => [['item' => ['id' => $variant->id], 'unit' => ['id' => $foreign->id], 'quantity' => 1]],
            ])
            ->assertSessionHasErrors('consumedItems.0.unit.id');
    }

    /**
     * Requirement 9 AC10: activity status=completed wajib action_date
     * SETELAH activity terbesar yang sudah ada.
     */
    public function test_completed_action_date_not_latest_is_rejected(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset   = Asset::factory()->create();
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
            'status'   => [FormStatus::IN_PROGRESS],
        ]);
        $service->activities()->create([
            'action_date' => now(),
            'description' => 'terkini',
            'status'      => FormStatus::IN_PROGRESS,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->post(route('assetServices.activities.store', $service), [
                'action_date' => now()->subHour()->toDateTimeString(), // SEBELUM activity terkini
                'description' => 'selesai lebih awal',
                'status'      => FormStatus::COMPLETED->value,
            ])
            ->assertSessionHasErrors('action_date');

        $this->assertDatabaseMissing('asset_service_activities', ['description' => 'selesai lebih awal']);
    }

    /**
     * Requirement 9 AC9: activity tidak bisa ditambah lagi setelah COMPLETED.
     */
    public function test_creating_activity_after_completed_is_rejected(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset   = Asset::factory()->create();
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
            'status'   => [FormStatus::COMPLETED],
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions())
            ->post(route('assetServices.activities.store', $service), [
                // Tanggal masa depan kini ditolak lebih dulu (W5C-A3); yang diuji di sini penguncian sesudah selesai.
                'action_date' => now()->toDateTimeString(),
                'description' => 'harusnya ditolak',
                'status'      => FormStatus::IN_PROGRESS->value,
            ])
            ->assertSessionHasErrors('status');

        $this->assertDatabaseMissing('asset_service_activities', ['description' => 'harusnya ditolak']);
    }

    /**
     * Requirement 2 AC4: stockAvailability() filter is_stock_item, pakai
     * ready_quantity (BUKAN quantity/actual_quantity), difilter branch_id.
     */
    public function test_stock_availability_filters_stock_item_and_branch(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $branch = Branch::create(['name' => 'Test Branch', 'is_main_branch' => true]);
        $asset  = Asset::factory()->create();

        $stockItem       = Item::factory()->create(['is_fixed_asset' => false, 'is_stock_item' => true]);
        $stockVariant    = ItemVariant::factory()->create(['item_id' => $stockItem->id, 'is_stock_item' => true]);
        $nonStockItem    = Item::factory()->create(['is_fixed_asset' => false, 'is_stock_item' => false]);
        $nonStockVariant = ItemVariant::factory()->create(['item_id' => $nonStockItem->id, 'is_stock_item' => false]);

        $unit      = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit  = ItemUnit::create(['item_id' => $stockItem->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $warehouse = Warehouse::create([
            'branch_id' => $branch->id,
            'name'      => 'Test Warehouse',
            'code'      => 'WH-' . fake()->unique()->numerify('####'),
        ]);

        Stock::create([
            'item_variant_id'   => $stockVariant->id,
            'warehouse_id'      => $warehouse->id,
            'item_unit_id'      => $itemUnit->id,
            'quantity'          => 7,
            'conversion_factor' => 1,
            'stock_queue'       => [['quantity' => 7, 'rate' => 1000]],
        ]);

        $service = AssetService::factory()->create([
            'type'      => AssetServiceType::REPAIR,
            'asset_id'  => $asset->id,
            'branch_id' => $branch->id,
            'status'    => [FormStatus::NEED_CONFIRMATION],
        ]);
        AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id, 'item_id' => $stockVariant->id]);
        AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id, 'item_id' => $nonStockVariant->id]);

        $response = $this->actingAs($user)
            ->withSession($this->permissions())
            ->get(route('assetServices.stockAvailability', $service));

        $response->assertOk();
        $data = $response->json();
        $this->assertCount(1, $data, 'item non-stock TIDAK boleh muncul');
        $this->assertSame($stockVariant->id, $data[0]['item_variant_id']);
        $this->assertEqualsWithDelta(7.0, (float) $data[0]['ready_quantity'], 0.001);
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 19 dan 37. */
    public function test_a_completed_activity_completes_the_service_and_locks_its_activities(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::NEED_CONFIRMATION]]);
        $send    = fn (string $method, string $uri, array $data) => $this->actingAs($user)->withSession($this->permissions())->json($method, $uri, $data);

        $send('POST', route('assetServices.activities.store', $service), ['status' => 'completed', 'action_date' => now()->toDateTimeString(), 'pic_id' => $user->id, 'description' => 'Selesai'])->assertRedirect();

        $this->assertNotNull($service->fresh()->completion_date);
        $this->assertSame([FormStatus::ACTIVE], $asset->fresh()->status);

        $activity = $service->activities()->sole();
        $send('PUT', route('assetServices.activities.update', $activity), ['status' => 'in_progress', 'action_date' => now()->toDateTimeString(), 'pic_id' => $user->id, 'description' => 'Buka lagi'])->assertUnprocessable();

        $this->assertSame([FormStatus::COMPLETED], $service->fresh()->status);
        $this->assertSame('Selesai', $activity->fresh()->description);
    }

    /** Keputusan 37: `completed` pada aktivitas yang bukan paling akhir gagal pada pemeriksaan dan tidak mengubah apa pun. */
    public function test_completing_through_an_older_activity_is_rejected_and_rolled_back(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::NEED_CONFIRMATION]]);
        $older   = $service->activities()->create(['status' => FormStatus::IN_PROGRESS, 'action_date' => now()->subDays(2), 'pic_id' => $user->id, 'description' => 'Lama']);
        $service->activities()->create(['status' => FormStatus::WAITING, 'action_date' => now()->subDay(), 'pic_id' => $user->id, 'description' => 'Baru']);

        $data = ['status' => 'completed', 'action_date' => now()->subDays(2)->toDateTimeString(), 'pic_id' => $user->id, 'description' => 'Beres'];
        $this->actingAs($user)->withSession($this->permissions())
            ->json('PUT', route('assetServices.activities.update', $older), $data)
            ->assertUnprocessable();

        // Tanpa validasi request, pemeriksaan complete() tetap menolak dan menggulung perubahan aktivitasnya.
        try {
            app(AssetServiceService::class)->saveActivity($service->fresh(), $data, $older->fresh());
            $this->fail('Harus ditolak.');
        } catch (LogicException) {
        }

        $this->assertSame(FormStatus::IN_PROGRESS, $older->fresh()->status);
        $this->assertSame([FormStatus::WAITING], $service->fresh()->status);
        $this->assertNull($service->fresh()->completion_date);
        $this->assertSame([FormStatus::OUT_OF_ORDER], $asset->fresh()->status);
    }

    /** Keputusan pemilik produk 26 Desember 2026: lampiran aktivitas servis selesai terkunci, lewat rute mana pun. */
    public function test_attachments_of_a_completed_service_cannot_change(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $service  = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'status' => [FormStatus::COMPLETED]]);
        $activity = AssetServiceActivity::withoutEvents(fn () => AssetServiceActivity::factory()->create(['asset_service_id' => $service->id]));
        // Kolom infra File ditambah lewat command init di produksi, bukan migration.
        Schema::table('files', function ($table) {
            foreach (['user_id', 'parent_id'] as $column) {
                $table->ulid($column)->nullable();
            }
            foreach (['lft', 'rgt', 'depth'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->boolean('is_example')->default(false);
        });
        $folder = File::create(['name' => 'AssetServiceActivity', 'mime_type' => 'folder']);
        $file   = File::create(['name' => 'bukti', 'mime_type' => 'text/plain', 'path' => 'files/bukti', 'extension' => 'txt', 'parent_id' => $folder->id]);
        Fileable::create(['fileable_id' => $activity->id, 'fileable_type' => AssetServiceActivity::class, 'file_id' => $file->id]);
        $send = fn (string $method, string $uri, array $data = []) => $this->actingAs($user)->withSession($this->permissions())->json($method, $uri, $data);

        $send('POST', route('assetServices.activities.addFile', $activity), ['filesId' => [$file->id]])->assertUnprocessable();
        $send('DELETE', route('assetServices.activities.removeFile', [$activity, $file]))->assertUnprocessable();
        foreach ([$file, $folder] as $target) {
            try {
                $target->fresh()->delete();
                $this->fail('Harus ditolak.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame(1, $activity->files()->count());
    }
}
