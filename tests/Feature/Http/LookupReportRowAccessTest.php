<?php

namespace Tests\Feature\Http;

use App\Models\Core\FormatingSeries;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Report\SalesReportRow;
use App\Models\Report\StockMutationRow;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Report\ReportCatalog;
use App\Services\Report\Sales\SalesFilter;
use App\Services\Report\Sales\SalesKpiBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026: model baris laporan tidak punya izin sendiri, sehingga lewat endpoint lookup umum
 * wajib mengikuti aturan halaman laporannya (`ReportAccess` pada modul sumber) dan pembatasan cabang yang sama.
 */
class LookupReportRowAccessTest extends TestCase {
    use InsertsReportData, RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, SalesOrder::class, SalesInvoice::class] as $model) {
            $model::initPermissions();
        }

        $this->user = User::factory()->create();
        $this->affiliateWithBranch($this->user);
        $this->withCookie('lang', 'en');
    }

    /**
     * @param  array<class-string, list<bool>>  $grants  model => satu entry izin per nilai flag only_creator
     */
    private function actingWith(array $grants, ?string $currentBranch = null): static {
        $permissions = [];
        foreach ($grants as $model => $flags) {
            foreach ($flags as $onlyCreator) {
                $permissions[$model][0][] = ['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => ['select' => true, 'read' => true]];
            }
        }

        return $this->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $currentBranch,
        ])->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function calls(string $rowModel): array {
        return [
            ['model.datatable', ['model' => $rowModel]],
            ['model.selectData', ['model' => $rowModel]],
            ['model', ['model' => $rowModel]],
            ['model', ['model' => $rowModel, 'cacheMode' => true]],
            ['model', ['model' => $rowModel, 'id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ']],
        ];
    }

    public function test_every_report_row_model_requires_the_source_module_permission(): void {
        foreach (app(ReportCatalog::class)->all() as $definition) {
            foreach ($this->calls($definition->rowModel) as [$route, $payload]) {
                $label = "{$definition->key} {$route}";
                $this->assertSame(403, $this->actingWith([])->postJson(route($route), $payload)->getStatusCode(), "{$label}: tanpa izin");
                // Izin pada model view laporan sendiri tidak diakui.
                $this->assertSame(403, $this->actingWith([$definition->rowModel => [false]])->postJson(route($route), $payload)->getStatusCode(), "{$label}: izin model baris");
                // Aturan ReportAccess: pengguna yang hanya only_creator ditolak.
                $this->assertSame(403, $this->actingWith([$definition->permissionModel => [true]])->postJson(route($route), $payload)->getStatusCode(), "{$label}: only_creator");
            }
        }
    }

    public function test_every_report_row_model_is_available_with_the_source_module_permission(): void {
        foreach (app(ReportCatalog::class)->all() as $definition) {
            foreach ($this->calls($definition->rowModel) as [$route, $payload]) {
                // Beberapa laporan berbagi model baris (buku besar dan laporan pihak memakai LedgerLineRow): endpoint
                // lookup memakai izin penjaga model baris itu (data setara buku besar), bukan izin modul laporannya.
                $this->actingWith([$definition->rowModel::lookupPermissionModel() => [true, false]])->postJson(route($route), $payload)->assertOk();
            }
        }
    }

    /**
     * Model baris laporan baru wajib terdaftar di katalog dan memakai penjaga lookup, supaya tidak bocor lagi.
     */
    public function test_report_row_guard_matches_the_report_catalog(): void {
        // Satu model baris bisa dipakai beberapa laporan dengan izin berbeda (LedgerLineRow: buku besar memakai
        // GeneralLedger, laporan pihak memakai Sales/Purchase Invoice); penjaga lookup harus memakai salah satunya.
        $catalog = collect(app(ReportCatalog::class)->all())
            ->groupBy('rowModel')
            ->map(fn ($definitions) => $definitions->pluck('permissionModel')->unique()->values()->all())
            ->all();
        $classes = collect(File::files(app_path('Models/Report')))
            ->map(fn ($file) => 'App\\Models\\Report\\' . $file->getFilenameWithoutExtension())
            ->all();

        $this->assertEqualsCanonicalizing(array_keys($catalog), $classes);
        foreach ($catalog as $rowModel => $permissionModels) {
            $this->assertTrue(method_exists($rowModel, 'lookupRequiresSelectPermission') && $rowModel::lookupRequiresSelectPermission(), $rowModel);
            $this->assertContains($rowModel::lookupPermissionModel(), $permissionModels, $rowModel);
            if (count($permissionModels) > 1) {
                // Data buku besar: izin lookup tidak boleh lebih longgar daripada izin `GeneralLedger`.
                $this->assertSame(GeneralLedger::class, $rowModel::lookupPermissionModel(), $rowModel);
            }
            $this->assertTrue($rowModel::lookupRejectsOnlyCreator(), $rowModel);
        }
    }

    public function test_permitted_user_receives_report_rows(): void {
        $this->reportSalesOrder([], [['quantity' => 2, 'price' => 500]]);

        $response = $this->actingWith([SalesOrder::class => [false]])
            ->postJson(route('model.datatable'), ['model' => SalesReportRow::class])
            ->assertOk();

        $this->assertSame(SalesReportRow::query()->count(), $response->json('data.total'));
    }

    public function test_stock_report_rows_follow_the_active_branch(): void {
        $own     = $this->reportBranch(false);
        $other   = $this->reportBranch(false);
        $ownRow  = $this->reportLedgerEntry(['warehouse_id' => $this->reportWarehouse($own)]);
        $foreign = $this->reportLedgerEntry(['warehouse_id' => $this->reportWarehouse($other)]);
        // Pengguna terafiliasi cabang utama: scope HasBranch dilewati, tetapi aturan listing (cabang aktif) tetap berlaku.
        $this->user->branches()->attach($this->reportBranch(true));

        $grant = [StockLedgerEntry::class => [false]];
        foreach (['model.datatable' => 'data.data', 'model.selectData' => 'data.data', 'model' => 'data'] as $route => $path) {
            $response = $this->actingWith($grant, $own)->postJson(route($route), ['model' => StockMutationRow::class])->assertOk();
            $this->assertSame([$ownRow], array_column($response->json($path), 'id'), $route);
        }

        $this->assertNull($this->actingWith($grant, $own)
            ->postJson(route('model'), ['model' => StockMutationRow::class, 'id' => $foreign])
            ->assertOk()->json('id'));
    }

    /** Laporan penjualan: pengguna cabang terbatas hanya melihat dokumen cabang aktifnya (tabel, lookup, KPI). */
    public function test_report_rows_follow_the_document_branch(): void {
        $own     = $this->reportBranch(false);
        $other   = $this->reportBranch(false);
        $ownRow  = $this->reportSalesOrder(['branch_id' => $own], [['quantity' => 1, 'price' => 100]]);
        $foreign = $this->reportSalesOrder(['branch_id' => $other], [['quantity' => 1, 'price' => 900]]);
        $this->user->branches()->sync([$own]);
        BranchScopeCache::forget();

        $grant = [SalesOrder::class => [false]];
        foreach (['model.datatable' => 'data.data', 'model.selectData' => 'data.data', 'model' => 'data'] as $route => $path) {
            $response = $this->actingWith($grant, $own)->postJson(route($route), ['model' => SalesReportRow::class])->assertOk();
            $this->assertSame([$ownRow], array_column($response->json($path), 'id'), $route);
        }
        $this->assertNull($this->actingWith($grant, $own)
            ->postJson(route('model'), ['model' => SalesReportRow::class, 'id' => $foreign])
            ->assertOk()->json('id'));
        $this->assertSame(1, app(SalesKpiBuilder::class)->build(SalesFilter::fromValues([]))->rowCount);
    }
}
