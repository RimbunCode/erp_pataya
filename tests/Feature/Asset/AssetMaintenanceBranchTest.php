<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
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
use App\Models\Core\Log;
use App\Models\User\User;
use App\Services\Asset\Maintenance\AssetMaintenanceTeamService;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Connection\ConnectionAccess;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Jadwal perawatan mengikuti Aturan Cabang lewat cabang lokasi asetnya (keputusan pemilik produk 29 Desember 2026). */
class AssetMaintenanceBranchTest extends TestCase {
    use RefreshDatabase;

    private Branch $own;
    private Branch $reachable;
    private Branch $foreign;
    private User $user;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware([EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        AssetService::initPermissions();
        AssetMaintenance::initPermissions();
        foreach (Schema::getTables() as $table) {
            if (! Schema::hasColumn($table['name'], 'is_example')) {
                Schema::table($table['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->own       = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->reachable = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->foreign   = Branch::create(['name' => 'Cabang C', 'code' => 'CC']);
        $this->user      = User::factory()->create();
        $this->user->branches()->attach([$this->own->id, $this->reachable->id]);
        $this->user->forceFill(['default_branch_id' => $this->own->id])->save();
        BranchScopeCache::forget();
    }

    private function maintenanceIn(?Branch $branch): AssetMaintenance {
        $location = $branch ? AssetLocation::factory()->create(['branch_id' => $branch->id])->id : null;
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => $location]);

        return AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
    }

    private function send(string $method, string $uri, array $data = [], ?User $user = null, bool $onlyCreator = false) {
        $all = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true];

        // Route menyimpan instance controller antar request dalam satu proses tes; di server dibangun baru tiap request.
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        return $this->actingAs($user ?? $this->user)
            ->withSession(['currentBranch' => $this->own->id, 'permissions' => [AssetMaintenance::class => [0 => [['model' => AssetMaintenance::class, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => $all]]]]])
            ->json($method, $uri, $data);
    }

    public function test_detail_follows_the_branch_of_the_asset_location(): void {
        $task = fn (AssetMaintenance $maintenance) => AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id]);
        $mine = $this->maintenanceIn($this->own);
        $this->assertSame($this->own->id, $mine->branch_id);
        $this->send('GET', route('assetMaintenances.show', $mine))->assertOk();
        $this->send('GET', route('assetMaintenanceTasks.show', $task($mine)))->assertRedirect();

        $other = $this->maintenanceIn($this->reachable);
        $this->send('GET', route('assetMaintenances.show', $other))->assertConflict()->assertJsonPath('documentBranch.id', $this->reachable->id);
        $this->send('GET', route('assetMaintenanceTasks.show', $task($other)))->assertConflict();

        foreach ([$this->maintenanceIn($this->foreign), $this->maintenanceIn(null)] as $hidden) {
            $this->send('GET', route('assetMaintenances.show', $hidden))->assertNotFound();
            $this->send('GET', route('assetMaintenanceTasks.show', $task($hidden)))->assertNotFound();
        }
    }

    public function test_writes_on_another_branch_are_404_except_for_main_branch_users(): void {
        $other = $this->maintenanceIn($this->reachable);
        $task  = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $other->id]);
        $calls = [
            ['PUT', route('assetMaintenances.update', $other)],
            ['POST', route('assetMaintenances.tasks.store', $other)],
            ['PUT', route('assetMaintenances.tasks.update', $task)],
            ['DELETE', route('assetMaintenances.tasks.destroy', $task)],
        ];
        foreach ($calls as [$method, $uri]) {
            $this->send($method, $uri)->assertNotFound();
        }
        $this->assertNotSoftDeleted($task);

        $main = User::factory()->create();
        $head = Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true]);
        $main->branches()->attach([$head->id, $this->own->id]);
        BranchScopeCache::forget();
        $this->send('DELETE', route('assetMaintenances.tasks.destroy', $task), [], $main)->assertRedirect();
        $this->assertSoftDeleted($task);
    }

    public function test_only_creator_cannot_change_any_maintenance_task(): void {
        $maintenance = $this->maintenanceIn($this->own);
        $task        = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id]);

        $this->send('PUT', route('assetMaintenances.tasks.update', $task), onlyCreator: true)->assertForbidden();
        $this->send('DELETE', route('assetMaintenances.tasks.destroy', $task), onlyCreator: true)->assertForbidden();

        $this->assertNotSoftDeleted($task);
    }

    public function test_an_activity_of_another_branch_service_is_404(): void {
        $service = AssetService::factory()->create(['asset_id' => Asset::factory()->create()->id]);
        DB::table('asset_services')->where('id', $service->id)->update(['branch_id' => $this->foreign->id]);
        $activity = $service->activities()->create(['action_date' => now(), 'description' => 'asli', 'status' => FormStatus::IN_PROGRESS]);
        $write    = [['model' => AssetService::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]];

        $this->actingAs($this->user)
            ->withSession(['currentBranch' => $this->own->id, 'permissions' => [AssetService::class => [0 => $write]]])
            ->putJson(route('assetServices.activities.update', $activity), ['description' => 'ubah'])
            ->assertNotFound();

        $this->assertSame('asli', $activity->fresh()->description);
    }

    public function test_listing_and_log_rules_hide_other_branches(): void {
        $mine   = $this->maintenanceIn($this->own);
        $other  = $this->maintenanceIn($this->reachable);
        $mineT  = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $mine->id]);
        $otherT = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $other->id]);
        $this->actingAs($this->user);
        session(['currentBranch' => $this->own->id]);

        $this->assertSame([$mine->id], AssetMaintenance::pluck('id')->all());
        $scope = app(CommandBranchScope::class);
        $this->assertFalse($scope->canSeeDocument(AssetMaintenance::class, $other->id));
        $this->assertTrue($scope->canSeeDocument(...$scope->loggedDocument(AssetMaintenanceTask::class, $mineT->id)));
        $this->assertFalse($scope->canSeeDocument(...$scope->loggedDocument(AssetMaintenanceTask::class, $otherT->id)));
        // Relasi tugas tetap membaca induknya: servis lama bisa diproses sesudah asetnya pindah cabang.
        $this->assertSame($other->id, $otherT->assetMaintenance->id);
        $this->assertNotNull($mine->asset);

        $log   = fn (AssetMaintenanceTask $task) => Log::create(['user_id' => $this->user->id, 'loggable_type' => AssetMaintenanceTask::class, 'loggable_id' => $task->id, 'action' => 'created', 'activity' => ['en' => 'Dibuat']]);
        $ids   = [$log($mineT)->id, $log($otherT)->id];
        $query = Log::query()->whereIn('id', $ids);
        $scope->constrainMorphed($query, 'loggable_type', 'loggable_id');
        $this->assertSame([$ids[0]], $query->pluck('id')->all());

        LookupGuard::activate(request());
        $this->assertSame([$mineT->id], AssetMaintenanceTask::pluck('id')->all());

        $this->assertArrayNotHasKey('branch_id', AssetMaintenance::getColumns(1));
    }

    public function test_branch_follows_asset_and_location_changes(): void {
        $maintenance = $this->maintenanceIn($this->own);
        $asset       = Asset::withoutGlobalScope('branch')->findOrFail($maintenance->asset_id);
        $branchOf    = fn () => DB::table('asset_maintenances')->where('id', $maintenance->id)->value('branch_id');

        $target = AssetLocation::factory()->create(['branch_id' => $this->reachable->id]);
        $asset->update(['asset_location_id' => $target->id]);
        $this->assertSame($this->reachable->id, $branchOf());

        $target->update(['branch_id' => $this->foreign->id]);
        $this->assertSame($this->foreign->id, $branchOf());
    }

    /** Keputusan pemilik produk 2 Januari 2027: tim mengikuti cabang aktif; tim tanpa cabang berlaku untuk semua cabang. */
    public function test_teams_follow_the_active_branch(): void {
        $team   = fn (?Branch $branch): AssetMaintenanceTeam => AssetMaintenanceTeam::factory()->create(['branch_id' => $branch?->id]);
        $own    = $team($this->own);
        $shared = $team(null);
        $near   = $team($this->reachable);
        $far    = $team($this->foreign);
        $grant  = [AssetMaintenanceTeam::class => [0 => [['model' => AssetMaintenanceTeam::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $as     = fn () => $this->actingAs($this->user)->withSession(['currentBranch' => $this->own->id, 'permissions' => $grant]);

        $listed = $as()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route('model.selectData'), ['model' => AssetMaintenanceTeam::class])->assertOk()->json('data.data');
        $this->assertEqualsCanonicalizing([$own->id, $shared->id], array_column($listed, 'id'));
        // Dropdown form memakai endpoint `model`, juga saat mengambil satu tim.
        $lookup = fn (array $data = []) => $as()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route('model'), ['model' => AssetMaintenanceTeam::class, ...$data])->assertOk()->getContent();
        $this->assertStringContainsString($own->id, $lookup());
        $this->assertStringContainsString($shared->id, $lookup());
        foreach ([$near, $far] as $hidden) {
            $this->assertStringNotContainsString($hidden->id, $lookup());
            $this->assertStringNotContainsString($hidden->team_name, $lookup(['id' => $hidden->id]));
        }
        $as()->getJson(route('assetMaintenanceTeams.show', $far))->assertNotFound();

        // Jadwal yang sudah memakai tim cabang lain tetap menampilkan nama timnya.
        $maintenance = $this->maintenanceIn($this->own);
        $maintenance->update(['maintenance_team_id' => $far->id]);
        $this->assertSame($far->id, $maintenance->fresh()->maintenanceTeam->id);

        $save = fn (AssetMaintenanceTeam $target) => $this->send('PUT', route('assetMaintenances.update', $maintenance), ['asset' => ['id' => $maintenance->asset_id], 'maintenance_team' => ['id' => $target->id]]);
        $save($far)->assertRedirect();
        $save($near)->assertRedirect();
        $save($shared)->assertRedirect();
        $save($far)->assertUnprocessable()->assertJsonValidationErrors('maintenance_team_id');

        // Di endpoint lookup pun jadwal tetap membawa nama timnya, sedangkan tim itu sendiri tersaring.
        LookupGuard::activate(request());
        $this->assertNull(AssetMaintenanceTeam::find($far->id));
        $maintenance->forceFill(['maintenance_team_id' => $far->id])->save();
        $this->assertSame($far->id, $maintenance->fresh()->maintenanceTeam?->id);
    }

    /** Cabang dan manajer yang dikosongkan ikut tersimpan: tim kembali berlaku untuk semua cabang. */
    public function test_a_team_can_be_released_from_its_branch(): void {
        $team    = AssetMaintenanceTeam::factory()->create(['branch_id' => $this->own->id, 'manager_id' => $this->user->id]);
        $service = app(AssetMaintenanceTeamService::class);

        $service->update($team, ['team_name' => 'Tim']);
        $this->assertSame([$this->own->id, $this->user->id], [$team->fresh()->branch_id, $team->fresh()->manager_id]);

        $service->update($team, ['team_name' => 'Tim', 'branch' => null, 'manager' => null]);
        $this->assertSame([null, null], [$team->fresh()->branch_id, $team->fresh()->manager_id]);
    }

    /** Sidebar Koneksi: tugas perawatan tidak punya izin sendiri, tautannya mengikuti jadwal induknya. */
    public function test_connected_tasks_link_when_their_schedule_can_be_opened(): void {
        $task = fn (Branch $branch): string => AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $this->maintenanceIn($branch)->id])->id;
        $own  = $task($this->own);
        $near = $task($this->reachable);
        $far  = $task($this->foreign);
        $open = function (array $grant) use ($own, $near, $far): array {
            $this->actingAs($this->user);
            $this->app->instance(PermissionChecker::class, new PermissionChecker($grant));

            return app(ConnectionAccess::class)->openableIds(AssetMaintenanceTask::class, [$own, $near, $far]);
        };

        $read = [AssetMaintenance::class => [0 => [['model' => AssetMaintenance::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true]]]]];
        $this->assertEqualsCanonicalizing([$own, $near], $open($read));
        $this->assertSame([], $open([]));
    }
}
