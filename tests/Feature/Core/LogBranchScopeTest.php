<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Core\ApprovalScheme;
use App\Models\Core\Branch;
use App\Models\Core\Chart;
use App\Models\Core\Command;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\Core\SavedFilter;
use App\Models\Core\Todo;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\CommandSearchIndexService;
use App\Services\Core\SchemaColumnCache;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/**
 * Log aktivitas mengikuti aturan daftar cabang: log dokumen cabang lain tidak tampil dan rinciannya dijawab 404.
 */
class LogBranchScopeTest extends TestCase {
    use InsertsReportData, RefreshDatabase;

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
        foreach ([User::class, SalesOrder::class, Log::class, Warehouse::class] as $model) {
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

    public function test_log_data_anak_mengikuti_cabang_dokumen_induk(): void {
        $logs = [];
        foreach (['own' => $this->branchA, 'other' => $this->branchB] as $key => $branch) {
            $order = SalesOrderFactory::new()->create(['branch_id' => $branch->id]);
            $id    = (string) Str::ulid();
            DB::table('payment_schedules')->insert(['id' => $id, 'payment_scheduleable_type' => SalesOrder::class, 'payment_scheduleable_id' => $order->id, 'due_date' => '2026-12-31', 'payment_amount' => 1, 'invoice_portion' => 100, 'paid_amount' => 0, 'credited_amount' => 0, 'for_internal' => false]);
            $logs[$key] = $this->makeLog(PaymentSchedule::class, $id);
        }

        // Judul jadwal pembayaran memakai kode dokumen induknya (`:referenceTo`), jadi induknya ikut dimuat bersama log.
        $this->assertTrue(Log::with('loggable')->findOrFail($logs['own']->id)->loggable->relationLoaded('referenceTo'));

        $this->actAs($this->limited, $this->branchA->id);
        $visible = $this->visibleLogIds();
        $this->assertContains((string) $logs['own']->id, $visible);
        $this->assertNotContains((string) $logs['other']->id, $visible);

        $scope = app(CommandBranchScope::class);
        $this->assertSame(SalesOrder::class, $scope->loggedDocument(PaymentSchedule::class, (string) $logs['other']->loggable_id)[0]);
        $this->assertFalse($scope->canSeeDocument(...$scope->loggedDocument(PaymentSchedule::class, (string) $logs['other']->loggable_id)));
    }

    public function test_log_alokasi_disembunyikan_bila_pembayarannya_di_cabang_lain(): void {
        if (! Schema::hasColumn('payment_entries', 'branch_id')) {
            Schema::table('payment_entries', fn ($t) => $t->ulid('branch_id')->nullable());
        }
        SchemaColumnCache::forget('payment_entries');
        PaymentEntry::initPermissions();

        $order = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $logs  = [];
        foreach (['own' => $this->branchA, 'other' => $this->branchB] as $key => $branch) {
            $paymentId = (string) Str::ulid();
            DB::table('payment_entries')->insert(['id' => $paymentId, 'code' => "PE-{$key}", 'date' => '2026-12-01', 'payment_type' => 'receive', 'branch_id' => $branch->id, 'created_by_id' => $this->limited->id]);
            $id = (string) Str::ulid();
            DB::table('payment_allocations')->insert([
                'id'               => $id, 'payment_entry_id' => $paymentId, 'allocatable_type' => SalesOrder::class, 'allocatable_id' => $order->id, 'kind' => 'payment',
                'allocated_amount' => 1, 'payment_amount' => 1, 'base_at_invoice_rate' => 1, 'base_at_payment_rate' => 1, 'realized_fx' => 0, 'allocated_at' => '2026-12-01',
            ]);
            $logs[$key] = $this->makeLog(PaymentAllocation::class, $id);
        }

        $this->actAs($this->limited, $this->branchA->id);
        $visible = $this->visibleLogIds();
        $this->assertContains((string) $logs['own']->id, $visible);
        $this->assertNotContains((string) $logs['other']->id, $visible);

        $logPermission = [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $this->withSession(['permissions' => $logPermission, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($this->limited);
        $this->get(route('logs.show', $logs['other']))->assertNotFound();
        $this->assertTrue(app(CommandBranchScope::class)->canSeeAllocationPayment(PaymentAllocation::class, (string) $logs['own']->loggable_id));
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

    public function test_daftar_cepat_dasbor_menyaring_log_dokumen_cabang_lain(): void {
        $own    = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $other  = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $ownLog = $this->makeLog(SalesOrder::class, (string) $own->id);
        $othLog = $this->makeLog(SalesOrder::class, (string) $other->id);

        $logPermission = [Log::class => [0 => [['model' => Log::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]];
        $this->withSession(['permissions' => $logPermission, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->actingAs($this->limited);

        $ids = $this->postJson('/dashboard/quick-list', ['model' => Log::class, 'columns' => ['action'], 'limit' => 20])
            ->assertOk()->json('data.*.id');

        $this->assertContains((string) $ownLog->id, $ids);
        $this->assertNotContains((string) $othLog->id, $ids);
    }

    public function test_kartu_dan_grafik_dasbor_tidak_menghitung_log_dokumen_cabang_lain(): void {
        $own     = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $other   = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $card    = NumberCard::create(['label' => 'Log', 'model_class' => Log::class, 'function' => 'count', 'is_shared_all' => true]);
        $chart   = Chart::create(['chart_name' => 'Log', 'model_class' => Log::class, 'chart_source_type' => 'group_by', 'group_by_based_on' => 'action', 'group_by_type' => 'count', 'is_shared_all' => true]);
        $heatmap = Chart::create(['chart_name' => 'Log harian', 'model_class' => Log::class, 'chart_source_type' => 'count', 'timeseries' => true, 'based_on' => 'created_at', 'visual_type' => 'heatmap', 'is_shared_all' => true]);

        $permissions = [];
        foreach ([Log::class, NumberCard::class, Chart::class, SavedFilter::class] as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]];
        }
        $session = ['permissions' => $permissions, 'permissions_version' => '0|0|0|0'];
        $admin   = User::factory()->create();
        $admin->branches()->attach([$this->mainBranch->id, $this->branchA->id]);
        $admin->forceFill(['default_branch_id' => $this->mainBranch->id])->save();

        // Log otomatis dari penyiapan data dibuang supaya hitungannya pasti.
        Log::query()->toBase()->delete();
        $this->makeLog(SalesOrder::class, (string) $own->id);
        $this->makeLog(SalesOrder::class, (string) $other->id);

        // Cabang utama dulu: hasil cache-nya tidak boleh terbawa ke cabang A, baik admin yang sama maupun pengguna lain.
        foreach ([[$admin, $this->mainBranch, 2.0], [$admin, $this->branchA, 1.0], [$this->limited, $this->branchA, 1.0]] as [$user, $branch, $expected]) {
            BranchScopeCache::forget();
            $this->withSession([...$session, 'currentBranch' => $branch->id])->actingAs($user);
            $this->assertSame($expected, (float) $this->postJson(route('numberCards.getValue', $card))->assertOk()->json('value'));
            $this->assertSame([$expected], array_map('floatval', $this->postJson(route('charts.getData', $chart))->assertOk()->json('datasets.0.values')));
            $this->assertSame($expected, (float) array_sum($this->postJson(route('charts.getData', $heatmap))->assertOk()->json()));
            $this->assertCount((int) $expected, $this->postJson(route('filterTemplates.preview'), ['model' => Log::class])->assertOk()->json('data'));
        }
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

    public function test_log_kartu_stok_mengikuti_cabang_gudang(): void {
        $inOwn   = $this->ledger($this->branchB->id, $this->branchA->id);
        $inOther = $this->ledger($this->branchA->id, $this->branchB->id);
        $ownLog  = $this->makeLog(StockLedgerEntry::class, $inOwn);
        $othLog  = $this->makeLog(StockLedgerEntry::class, $inOther);

        $this->actAs($this->limited, $this->branchA->id);
        $visible = $this->visibleLogIds();

        $this->assertContains((string) $ownLog->id, $visible);
        $this->assertNotContains((string) $othLog->id, $visible);
        $scope = app(CommandBranchScope::class);
        $this->assertFalse($scope->canSeeDocument(...$scope->loggedDocument(StockLedgerEntry::class, $inOther)));
    }

    /** Baris kartu stok di gudang `$warehouseBranch` dari dokumen cabang `$documentBranch`. */
    private function ledger(string $documentBranch, string $warehouseBranch): string {
        $id      = (string) Str::ulid();
        $variant = $this->reportItemVariant();
        $this->reportInsertRow('stock_ledger_entries', [
            'id'                         => $id,
            'code'                       => 'SLE-' . $id,
            'referenceable_type'         => SalesOrder::class,
            'referenceable_id'           => SalesOrderFactory::new()->create(['branch_id' => $documentBranch])->id,
            'item_id'                    => $variant,
            'warehouse_id'               => $this->reportWarehouse($warehouseBranch),
            'item_unit_id'               => $this->reportItemUnit($variant),
            'quantity_change'            => 1,
            'quantity_after_transaction' => 1,
            'transaction_date'           => now(),
        ]);

        return $id;
    }

    public function test_pencarian_command_mengikuti_daftar_induk(): void {
        $other = SalesOrderFactory::new()->create(['branch_id' => $this->branchB->id]);
        $own   = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $seen  = [
            $this->indexed(StockLedgerEntry::class, $this->ledger($this->branchB->id, $this->branchA->id)),
            $this->indexed(Log::class, (string) $this->makeLog(SalesOrder::class, (string) $own->id)->id),
            $this->indexed(Todo::class, (string) Todo::factory()->create(['reference_type' => SalesOrder::class, 'reference_id' => $own->id])->id),
        ];
        $hidden = [
            $this->indexed(StockLedgerEntry::class, $this->ledger($this->branchA->id, $this->branchB->id)),
            $this->indexed(Log::class, (string) $this->makeLog(SalesOrder::class, (string) $other->id)->id),
            $this->indexed(Todo::class, (string) Todo::factory()->create(['reference_type' => SalesOrder::class, 'reference_id' => $other->id])->id),
        ];

        $this->actAs($this->limited, $this->branchA->id);
        $scope   = app(CommandBranchScope::class);
        $records = Command::query();
        $scope->constrainRecords($records);
        $found = $records->pluck('id')->all();

        foreach ($seen as $command) {
            $this->assertContains($command->id, $found);
            $this->assertTrue($scope->canSee($command));
        }
        foreach ($hidden as $command) {
            $this->assertNotContains($command->id, $found);
            $this->assertFalse($scope->canSee($command));
        }

        config()->set('command_search.enabled', true);
        $permissions = [SalesOrder::class => [0 => [['model' => SalesOrder::class, 'level' => 0, 'permissions' => ['read' => true]]]]];
        $documents   = app(CommandSearchIndexService::class)->search($permissions, 'ZQX', 50)['documents'];
        $this->assertEqualsCanonicalizing(
            array_map(fn (Command $command) => (string) $command->target_model_id, $seen),
            array_map('strval', array_column($documents, 'target_model_id')),
        );
    }

    /** Baris indeks command yang sumbernya data `$source` dan tujuannya sebuah SO cabang sendiri. */
    private function indexed(string $source, string $id): Command {
        return Command::create([
            'signature'         => "record:{$source}:{$id}",
            'type'              => 'record',
            'title'             => 'ZQX ' . $id,
            'target_model_type' => SalesOrder::class,
            'target_model_id'   => SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id])->id,
            'source_model_type' => $source,
            'source_model_id'   => $id,
        ]);
    }
}
