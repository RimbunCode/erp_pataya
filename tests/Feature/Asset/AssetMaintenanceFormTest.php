<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetService;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Asset\Maintenance\AssetMaintenanceTeam;
use App\Models\Core\Branch;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** T-ASSET-18/19: bentuk kiriman form Maintenance dari UI benar-benar tersimpan. */
class AssetMaintenanceFormTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        AssetService::initPermissions();
        $this->user = User::factory()->create();
    }

    private function send(string $method, string $uri, array $data = []) {
        $all = ['select' => true, 'read' => true, 'write' => true, 'create' => true];

        return $this->actingAs($this->user)
            ->withSession(['permissions' => [AssetMaintenance::class => [0 => [['model' => AssetMaintenance::class, 'level' => 0, 'only_creator' => false, 'permissions' => $all]]]]])
            ->json($method, $uri, $data);
    }

    public function test_deleting_a_team_in_use_is_refused_with_422(): void {
        $this->user->branches()->attach(Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true])->id);
        $team = AssetMaintenanceTeam::factory()->create();
        AssetMaintenance::factory()->create(['maintenance_team_id' => $team->id]);
        $grant = ['model' => AssetMaintenanceTeam::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'delete' => true]];

        $this->actingAs($this->user)->withSession(['permissions' => [AssetMaintenanceTeam::class => [0 => [$grant]]]])
            ->deleteJson(route('assetMaintenanceTeams.destroy', $team->id))
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertNotSoftDeleted($team);
    }

    public function test_ui_payload_creates_updates_and_removes_tasks(): void {
        // Rincian dijaga menurut cabang; aset di sini tanpa lokasi, jadi hanya pengguna cabang utama yang bisa membukanya.
        $this->user->branches()->attach(Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true])->id);
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => null]);
        $team  = AssetMaintenanceTeam::factory()->create();
        $task  = ['id' => 'abc12', 'task_name' => 'Ganti oli', 'maintenance_type' => 'preventive', 'periodicity' => 30, 'next_due_date' => '2026-12-30', 'description' => 'Oli mesin', 'assign_to' => ['id' => $this->user->id]];

        $this->send('POST', route('assetMaintenances.store'), [
            'asset'            => ['id' => $asset->id],
            'maintenance_team' => ['id' => $team->id],
            'tasks'            => [$task],
        ])->assertRedirect();

        $maintenance = AssetMaintenance::where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame($team->id, $maintenance->maintenance_team_id);
        $saved = $maintenance->tasks()->firstOrFail();
        $this->assertSame($this->user->id, $saved->assign_to_id);
        $this->assertSame('Oli mesin', $saved->description);

        // Kirim balik persis yang dikembalikan halaman rincian, dengan satu nama diubah.
        $props = $this->actingAs($this->user)
            ->withSession(['permissions' => [AssetMaintenance::class => [0 => [['model' => AssetMaintenance::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]]])
            ->get(route('assetMaintenances.show', $maintenance), ['X-Inertia' => 'true'])
            ->json('props');
        $shown = $props['assetMaintenance'];
        $this->assertSame($asset->asset_name, $props['breadcrumbs'][1]['name']);
        $this->assertSame($team->id, $shown['maintenance_team']['id']);
        $shown['tasks'][0]['task_name'] = 'Ganti filter';

        $this->send('PUT', route('assetMaintenances.update', $maintenance), $shown)->assertRedirect();
        $this->assertSame('Ganti filter', $saved->fresh()->task_name);
        $this->assertSame($this->user->id, $saved->fresh()->assign_to_id);
        $this->assertSame(1, $maintenance->tasks()->count());

        // Tugas dengan servis terbuka menahan penghapusan (W6-1, 1 Januari 2027).
        $this->send('PUT', route('assetMaintenances.update', $maintenance), [...$shown, 'tasks' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('delete');
        $this->assertSame(1, $maintenance->tasks()->count());
        DB::table('asset_services')->update(['status' => json_encode([FormStatus::CANCELED->value])]);

        $this->send('PUT', route('assetMaintenances.update', $maintenance), [...$shown, 'tasks' => []])->assertRedirect();
        $this->assertSame(0, $maintenance->tasks()->count());
    }

    public function test_adding_a_task_while_the_asset_is_under_repair_keeps_it_out_of_order(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER], 'asset_location_id' => null]);
        $team  = AssetMaintenanceTeam::factory()->create();

        $this->send('POST', route('assetMaintenances.store'), [
            'asset'            => ['id' => $asset->id],
            'maintenance_team' => ['id' => $team->id],
            'tasks'            => [['id' => 'abc12', 'task_name' => 'Ganti oli', 'maintenance_type' => 'preventive', 'periodicity' => 30, 'next_due_date' => '2026-12-30']],
        ])->assertRedirect();

        $this->assertSame([FormStatus::NEED_CONFIRMATION], AssetService::sole()->status);
        $this->assertSame([FormStatus::OUT_OF_ORDER], $asset->fresh()->status);
    }

    /** Keputusan pemilik produk 29 Desember 2026: pengguna cabang ditolak menambah tugas untuk aset cabang lain. */
    public function test_a_branch_user_cannot_add_a_task_for_an_asset_in_another_branch(): void {
        $branch = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $other  = Branch::create(['name' => 'Lain', 'code' => 'LN']);
        $this->user->branches()->attach($branch->id);
        // Kolom ini ada di MySQL (ditambah migrasi transaksi) tetapi tidak di SQLite; isinya selalu kosong.
        if (! Schema::hasColumn('assets', 'branch_id')) {
            Schema::table('assets', fn ($table) => $table->ulid('branch_id')->nullable());
        }
        $asset = fn (?string $branchId) => Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => $branchId ? AssetLocation::factory()->create(['branch_id' => $branchId])->id : null]);
        $team  = AssetMaintenanceTeam::factory()->create();
        $store = fn (Asset $target) => $this->withSession(['currentBranch' => $branch->id])->send('POST', route('assetMaintenances.store'), [
            'asset'            => ['id' => $target->id],
            'maintenance_team' => ['id' => $team->id],
            'tasks'            => [['id' => 'abc12', 'task_name' => 'Ganti oli', 'maintenance_type' => 'preventive', 'periodicity' => 30, 'next_due_date' => '2026-12-30']],
        ]);

        $store($asset($other->id))->assertUnprocessable()->assertJsonValidationErrors(['asset.id' => __('asset/service.asset_not_in_branch')]);
        $this->assertSame([0, 0, 0], [AssetMaintenance::count(), AssetMaintenanceTask::count(), AssetService::withoutGlobalScope('branch')->count()]);

        $store($asset($branch->id))->assertRedirect();
        $store($asset(null))->assertRedirect();
        $this->assertSame([$branch->id, $branch->id], AssetService::withoutGlobalScope('branch')->pluck('branch_id')->all());
    }
}
