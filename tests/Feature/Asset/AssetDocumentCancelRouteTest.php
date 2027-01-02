<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\Branch;
use App\Models\Core\GlPostingStatus;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Asset\AssetServiceService;
use App\Services\Asset\AssetValueAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\InitsDependentTables;
use Tests\TestCase;

/** Tombol Cancel pada Asset Service dan Asset Value Adjustment (temuan QA AST-8 dan W11A-3), serta tugas perawatan. */
class AssetDocumentCancelRouteTest extends TestCase {
    use InitsDependentTables;
    use RefreshDatabase;

    private Branch $branch;
    private User $user;

    protected function setUp(): void {
        parent::setUp();
        $this->initDependentTables();
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        AssetService::initPermissions();
        AssetValueAdjustment::initPermissions();
        // Pembatalan servis memeriksa pesanan turunannya (kolom status dibuat initPermissions).
        SalesOrder::initPermissions();
        InternalOrder::initPermissions();
        $this->user   = User::factory()->create();
        $this->branch = Branch::create(['name' => 'Pusat', 'code' => 'PST', 'is_main_branch' => true]);
        $this->user->branches()->attach($this->branch->id);
    }

    /**
     * @param  class-string  $model
     */
    private function send(string $method, string $uri, string $model, array $data = [], array $permissions = ['select', 'read', 'write', 'create', 'cancel']) {
        return $this->actingAs($this->user)
            ->withSession(['currentBranch' => $this->branch->id, 'permissions' => [$model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => \array_fill_keys($permissions, true)]]]]])
            ->json($method, $uri, $data);
    }

    private function maintenanceTask(Asset $asset, string $name = 'Ganti oli'): AssetMaintenanceTask {
        $maintenance = AssetMaintenance::firstWhere('asset_id', $asset->id) ?? AssetMaintenance::factory()->create(['asset_id' => $asset->id]);

        return AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id, 'task_name' => $name]);
    }

    /** @return array<string, mixed> */
    private function taskPayload(string $name): array {
        return ['task_name' => $name, 'maintenance_type' => 'preventive', 'periodicity' => 30, 'next_due_date' => '2026-12-30'];
    }

    public function test_cancel_route_cancels_an_asset_service_and_reactivates_the_asset(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'branch_id' => $this->branch->id]);
        (new AssetServiceService)->submit($service);

        $this->send('PUT', route('assetServices.cancel', $service), AssetService::class)->assertRedirect();

        $this->assertSame([FormStatus::CANCELED], $service->fresh()->status);
        $this->assertContains(FormStatus::ACTIVE, $asset->fresh()->status);
    }

    /** approve() mengunci instance lalu aset; urutan terbalik di cancel() membuat keduanya saling menunggu (deadlock). */
    public function test_cancel_reads_the_approval_instance_before_the_asset(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create([
            'type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'branch_id' => $this->branch->id, 'status' => [FormStatus::NEED_APPROVAL],
        ]);
        $tables = [];
        DB::listen(function ($query) use (&$tables): void {
            if (\preg_match('/from ["`](approval_instances|assets)["`]/', $query->sql, $match)) {
                $tables[] = $match[1];
            }
        });

        (new AssetServiceService)->cancel($service->fresh());

        $this->assertSame(['approval_instances', 'assets'], \array_slice($tables, 0, 2));
        $this->assertSame([FormStatus::CANCELED], $service->fresh()->status);
    }

    /** @return array<string, array{0: string, 1: float}> */
    public static function postingStatuses(): array {
        return [
            'sudah diposting: nilai dikembalikan' => ['posted', 5000.0],
            'belum diposting: nilai tidak diubah' => ['pending', 6000.0],
        ];
    }

    #[DataProvider('postingStatuses')]
    public function test_cancel_route_restores_the_asset_value_only_when_it_was_applied(string $status, float $expected): void {
        $asset      = Asset::factory()->create(['gross_purchase_amount' => 6000]);
        $adjustment = AssetValueAdjustment::factory()->create([
            'asset_id' => $asset->id, 'current_asset_value' => 5000, 'new_asset_value' => 6000, 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id,
        ]);
        GlPostingStatus::create(['referenceable_type' => AssetValueAdjustment::class, 'referenceable_id' => $adjustment->id, 'status' => $status]);

        $this->send('PUT', route('assetValueAdjustments.cancel', $adjustment), AssetValueAdjustment::class)->assertRedirect();

        $this->assertSame([FormStatus::CANCELED], $adjustment->fresh()->status);
        $this->assertSame($expected, (float) $asset->fresh()->gross_purchase_amount);

        // Salinan basi dari permintaan lain yang bersamaan tidak mengurangi nilai dua kali.
        (new AssetValueAdjustmentService)->cancel($adjustment);
        $this->assertSame($expected, (float) $asset->fresh()->gross_purchase_amount);
    }

    public function test_cancel_route_keeps_an_applied_value_adjustment_once_the_asset_is_disposed(): void {
        $asset      = Asset::factory()->create(['gross_purchase_amount' => 6000, 'status' => [FormStatus::SCRAPPED]]);
        $adjustment = AssetValueAdjustment::factory()->create([
            'asset_id' => $asset->id, 'current_asset_value' => 5000, 'new_asset_value' => 6000, 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id,
        ]);
        GlPostingStatus::create(['referenceable_type' => AssetValueAdjustment::class, 'referenceable_id' => $adjustment->id, 'status' => 'posted']);

        $this->send('PUT', route('assetValueAdjustments.cancel', $adjustment), AssetValueAdjustment::class)->assertStatus(422);

        $this->assertSame([FormStatus::SUBMITTED], $adjustment->fresh()->status);
        $this->assertSame(6000.0, (float) $asset->fresh()->gross_purchase_amount);
    }

    public function test_cancel_route_keeps_a_value_increase_that_the_book_value_still_needs(): void {
        $asset = Asset::factory()->create([
            'gross_purchase_amount'            => 6000, 'additional_asset_cost' => 0, 'opening_accumulated_depreciation' => 0,
            'expected_value_after_useful_life' => 5500, 'status' => [FormStatus::ACTIVE],
        ]);
        $adjustment = AssetValueAdjustment::factory()->create([
            'asset_id' => $asset->id, 'current_asset_value' => 5000, 'new_asset_value' => 6000, 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id,
        ]);
        GlPostingStatus::create(['referenceable_type' => AssetValueAdjustment::class, 'referenceable_id' => $adjustment->id, 'status' => 'posted']);

        $this->send('PUT', route('assetValueAdjustments.cancel', $adjustment), AssetValueAdjustment::class)->assertStatus(422);

        $this->assertSame(6000.0, (float) $asset->fresh()->gross_purchase_amount);
    }

    public function test_asset_stays_in_maintenance_until_its_last_open_service_is_canceled(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = new AssetServiceService;
        $first   = $service->generateForTask($this->maintenanceTask($asset));
        $second  = $service->generateForTask($this->maintenanceTask($asset, 'Ganti filter'));

        $service->cancel($first);
        $this->assertContains(FormStatus::IN_MAINTENANCE, $asset->fresh()->status);

        $service->cancel($second);
        $this->assertContains(FormStatus::ACTIVE, $asset->fresh()->status);
    }

    /** Servis perawatan tidak bercabang; pengguna cabang biasa tetap harus melihatnya saat status aset ditentukan. */
    public function test_branch_user_canceling_a_repair_keeps_the_asset_in_maintenance(): void {
        $branch = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $user   = User::factory()->create();
        $user->branches()->attach($branch->id);
        // Kolom ini ada di MySQL (ditambah migrasi transaksi) tetapi tidak di SQLite; isinya selalu kosong.
        if (! Schema::hasColumn('assets', 'branch_id')) {
            Schema::table('assets', fn ($table) => $table->ulid('branch_id')->nullable());
        }
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => AssetLocation::factory()->create(['branch_id' => $branch->id])->id]);
        $service = new AssetServiceService;
        $service->generateForTask($this->maintenanceTask($asset));
        $repair = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'branch_id' => $branch->id]);

        // Mengajukan maupun membatalkan sebagai pengguna cabang (temuan QA W11A-14).
        $this->actingAs($user)->withSession(['currentBranch' => $branch->id]);
        $service->submit($repair);
        $this->assertContains(FormStatus::OUT_OF_ORDER, Asset::withoutGlobalScope('branch')->find($asset->id)->status);

        $service->cancel($repair);

        $this->assertContains(FormStatus::IN_MAINTENANCE, Asset::withoutGlobalScope('branch')->find($asset->id)->status);
    }

    public function test_branch_user_cannot_submit_a_repair_for_an_asset_in_another_branch(): void {
        $branch = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $user   = User::factory()->create();
        $user->branches()->attach($branch->id);
        $asset  = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => AssetLocation::factory()->create(['branch_id' => $this->branch->id])->id]);
        $repair = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'branch_id' => $branch->id]);

        $this->actingAs($user)->withSession(['currentBranch' => $branch->id]);
        try {
            (new AssetServiceService)->submit($repair);
            $this->fail('Perbaikan aset cabang lain harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('asset.id', $e->errors());
        }

        $this->assertSame([FormStatus::ACTIVE], Asset::withoutGlobalScope('branch')->find($asset->id)->status);

        // Pengguna cabang utama boleh.
        $this->actingAs($this->user)->withSession(['currentBranch' => $this->branch->id]);
        (new AssetServiceService)->submit($repair);
        $this->assertContains(FormStatus::OUT_OF_ORDER, Asset::withoutGlobalScope('branch')->find($asset->id)->status);
    }

    /** Servis yang selesai sesudah permintaan batal memuat dokumennya tidak boleh menjadi batal. */
    public function test_cancel_rejects_a_service_completed_in_the_meantime(): void {
        $repair = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => Asset::factory()->create()->id, 'status' => [FormStatus::IN_PROGRESS]]);
        $stale  = AssetService::find($repair->id);
        $repair->update(['status' => [FormStatus::COMPLETED]]);

        try {
            (new AssetServiceService)->cancel($stale);
            $this->fail('Servis yang sudah selesai tidak boleh dibatalkan.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame([FormStatus::COMPLETED], $repair->fresh()->status);
    }

    public function test_canceling_an_unapproved_repair_leaves_the_asset_status_alone(): void {
        $asset  = Asset::factory()->create(['status' => [FormStatus::ISSUED]]);
        $repair = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::NEED_APPROVAL]]);

        (new AssetServiceService)->cancel($repair);

        $this->assertSame([FormStatus::CANCELED], $repair->fresh()->status);
        $this->assertSame([FormStatus::ISSUED], $asset->fresh()->status);
    }

    /** Persetujuan yang selesai sesudah permintaan batal memuat dokumennya tetap diperhitungkan. */
    public function test_cancel_uses_the_current_status_instead_of_the_loaded_copy(): void {
        $asset  = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $repair = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::NEED_APPROVAL]]);
        $stale  = AssetService::find($repair->id);
        (new AssetServiceService)->onApproved($repair);

        (new AssetServiceService)->cancel($stale);

        $this->assertSame([FormStatus::CANCELED], $repair->fresh()->status);
        $this->assertContains(FormStatus::ACTIVE, $asset->fresh()->status);
    }

    public function test_maintenance_with_two_tasks_is_saved(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);

        $this->send('POST', route('assetMaintenances.store'), AssetMaintenance::class, [
            'asset' => ['id' => $asset->id], 'tasks' => [$this->taskPayload('Ganti oli'), $this->taskPayload('Ganti filter')],
        ])->assertRedirect();

        $this->assertSame(2, AssetMaintenanceTask::count());
        $this->assertSame(2, AssetService::where('type', AssetServiceType::MAINTENANCE_TASK)->count());
    }

    public function test_task_routes_read_the_tasks_list(): void {
        $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);

        $this->send('POST', route('assetMaintenances.tasks.store', $maintenance), AssetMaintenance::class, [
            'asset_id' => $asset->id, 'tasks' => [$this->taskPayload('Ganti oli')],
        ])->assertRedirect();
        $task = $maintenance->tasks()->sole();

        $this->send('PUT', route('assetMaintenances.tasks.update', $task), AssetMaintenance::class, [
            'asset_id' => $asset->id, 'tasks' => [$this->taskPayload('Ganti filter')],
        ])->assertRedirect();
        $this->assertSame('Ganti filter', $task->fresh()->task_name);
    }

    public function test_task_link_opens_its_maintenance(): void {
        $task = $this->maintenanceTask(Asset::factory()->create());

        $this->send('GET', route('assetMaintenanceTasks.show', $task), AssetMaintenance::class)
            ->assertRedirect(route('assetMaintenances.show', $task->asset_maintenance_id));
    }

    public function test_task_link_requires_read_permission(): void {
        $task = $this->maintenanceTask(Asset::factory()->create());

        $this->send('GET', route('assetMaintenanceTasks.show', $task), AssetMaintenance::class, [], ['select'])->assertForbidden();
    }
}
