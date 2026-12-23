<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Core\ApprovalScheme;
use App\Models\Core\Branch;
use App\Models\Core\Log;
use App\Models\Core\Todo;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\CommandBranchScope;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Log aktivitas mengikuti aturan daftar cabang: log dokumen cabang lain tidak tampil dan rinciannya dijawab 404.
 */
class LogBranchScopeTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private Branch $mainBranch;
    private User $limited;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware(LanguageMiddleware::class);
        $this->withoutVite();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, SalesOrder::class, Log::class] as $model) {
            $model::initPermissions();
        }

        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach([$this->branchA->id]);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();
        BranchScopeCache::forget();
    }

    private function makeLog(string $type, string $id): Log {
        return Log::create([
            'user_id'       => $this->limited->id,
            'loggable_type' => $type,
            'loggable_id'   => $id,
            'action'        => 'created',
            'activity'      => ['en' => 'Dibuat'],
        ]);
    }

    private function actAs(User $user, string $branchId): void {
        BranchScopeCache::forget();
        $this->actingAs($user);
        session(['currentBranch' => $branchId]);
    }

    /** @return list<string> */
    private function visibleLogIds(): array {
        $logs = Log::query();
        app(CommandBranchScope::class)->constrainMorphed($logs, 'loggable_type', 'loggable_id');

        return $logs->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function test_log_dokumen_cabang_lain_tidak_tampil_dan_log_tanpa_cabang_tetap_tampil(): void {
        $own     = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $other   = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $todo    = Todo::factory()->create();
        $ownLog  = $this->makeLog(SalesOrder::class, (string) $own->id);
        $othLog  = $this->makeLog(SalesOrder::class, (string) $other->id);
        $todoLog = $this->makeLog(Todo::class, (string) $todo->id);

        $this->actAs($this->limited, $this->branchA->id);
        $visible = $this->visibleLogIds();

        $this->assertContains((string) $ownLog->id, $visible);
        $this->assertContains((string) $todoLog->id, $visible);
        $this->assertNotContains((string) $othLog->id, $visible);
    }

    public function test_log_dokumen_terhapus_lunak_cabang_lain_tetap_tersaring(): void {
        $other = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $log   = $this->makeLog(SalesOrder::class, (string) $other->id);
        $other->delete();

        $this->actAs($this->limited, $this->branchA->id);

        $this->assertNotContains((string) $log->id, $this->visibleLogIds());
    }

    public function test_pengguna_cabang_utama_melihat_semua_log(): void {
        $own   = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $other = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $logA  = $this->makeLog(SalesOrder::class, (string) $own->id);
        $logB  = $this->makeLog(SalesOrder::class, (string) $other->id);

        $admin = User::factory()->create();
        $admin->branches()->attach([$this->mainBranch->id]);
        $this->actAs($admin, $this->mainBranch->id);
        $visible = $this->visibleLogIds();

        $this->assertContains((string) $logA->id, $visible);
        $this->assertContains((string) $logB->id, $visible);
    }

    public function test_rincian_log_dokumen_cabang_lain_dijawab_404(): void {
        $own   = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $other = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $logA  = $this->makeLog(SalesOrder::class, (string) $own->id);
        $logB  = $this->makeLog(SalesOrder::class, (string) $other->id);

        $logPermission = [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $this->withSession(['permissions' => $logPermission, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($this->limited);

        $this->get(route('logs.show', $logB))->assertNotFound();
        $this->get(route('logs.show', $logA))->assertOk();
    }

    public function test_log_persetujuan_mengikuti_cabang_dokumen_yang_disetujui(): void {
        $logs = [];
        foreach (['own' => $this->branchA, 'other' => $this->branchB] as $key => $branch) {
            $order    = SalesOrderFactory::new()->create(['branch_id' => $branch->id]);
            $instance = ApprovalInstance::forceCreate(['document_type' => SalesOrder::class, 'document_id' => $order->id, 'approval_scheme_id' => ApprovalScheme::forceCreate([
                'name' => "Skema {$key}", 'permission_id' => Permission::where('model', SalesOrder::class)->value('id'), 'name_model' => 'Sales Order', 'model' => SalesOrder::class,
            ])->id]);
            $step       = ApprovalInstanceStep::forceCreate(['approval_instance_id' => $instance->id, 'sequence' => 1, 'approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $this->limited->id]);
            $logs[$key] = [$this->makeLog(ApprovalInstanceStep::class, (string) $step->id), $this->makeLog(ApprovalInstance::class, (string) $instance->id)];
        }

        $this->actAs($this->limited, $this->branchA->id);
        $visible = $this->visibleLogIds();
        foreach ([0, 1] as $i) {
            $this->assertContains((string) $logs['own'][$i]->id, $visible);
            $this->assertNotContains((string) $logs['other'][$i]->id, $visible);
        }

        $logPermission = [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $this->withSession(['permissions' => $logPermission, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($this->limited);
        $this->get(route('logs.show', $logs['other'][0]))->assertNotFound();
        $this->get(route('logs.show', $logs['own'][0]))->assertOk();
    }

    public function test_log_tidak_bisa_diakses_lewat_lookup_generik(): void {
        $other = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $this->makeLog(SalesOrder::class, (string) $other->id);

        $logPermission = [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $this->withSession(['permissions' => $logPermission, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->actingAs($this->limited);

        $this->postJson('/model/datatable', ['model' => Log::class])->assertNotFound();
        $this->postJson('/model', ['model' => Log::class])->assertNotFound();
        $this->postJson('/model/select-data', ['model' => Log::class])->assertNotFound();
    }

    public function test_rincian_log_dokumen_cabang_lain_yang_boleh_dipakai_meminta_konfirmasi_pindah_cabang(): void {
        $other = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $logB  = $this->makeLog(SalesOrder::class, (string) $other->id);
        $this->limited->branches()->attach([$this->branchB->id]);
        BranchScopeCache::forget();

        $logPermission = [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $this->withSession(['permissions' => $logPermission, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($this->limited);

        $response = $this->get(route('logs.show', $logB));
        $response->assertStatus(409);
        $response->assertSee('BranchConfirm', false);
    }
}
