<?php

namespace Tests\Feature\Report;

use App\Models\Asset\AssetService;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Report\LedgerLineRow;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\DataTableColumnSelector;
use App\Services\Core\FilterColumnResolver;
use App\Services\Report\ReportCatalog;
use App\Services\Report\ReportDefinition;
use Database\Factories\Asset\AssetServiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/**
 * Tampilan seragam semua laporan di katalog: setiap kolom yang dinyatakan tampil benar-benar ada, setiap judul dan
 * label punya terjemahan id dan en, dan urutan bawaan tidak menunjuk kolom yang tidak ada (T-SERVICE-10, T-WIDE-7/8).
 */
class ReportCatalogDisplayTest extends TestCase {
    use InsertsReportData;
    use RefreshDatabase;

    private const ROUTES = [
        'stock_balance'         => ['reports.stockBalance', StockLedgerEntry::class],
        'stock_mutation'        => ['reports.stockMutation', StockLedgerEntry::class],
        'sales'                 => ['reports.sales', SalesOrder::class],
        'purchase'              => ['reports.purchase', PurchaseOrder::class],
        'sales_invoice'         => ['reports.salesInvoice', SalesInvoice::class],
        'purchase_invoice'      => ['reports.purchaseInvoice', PurchaseInvoice::class],
        'work_order_monitoring' => ['reports.workOrder', AssetService::class],
        'sparepart_usage'       => ['reports.sparepartUsage', AssetService::class],
        'team_activity'         => ['reports.teamActivity', AssetService::class],
    ];

    /** @return list<ReportDefinition> laporan tabel (yang lain dibaca dari buku besar) */
    private function tableReports(): array {
        return array_values(array_filter(app(ReportCatalog::class)->all(), fn ($d) => $d->rowModel !== LedgerLineRow::class));
    }

    private function assertTranslated(string $key, string $context): void {
        foreach (['id', 'en'] as $locale) {
            $this->assertTrue(Lang::has($key, $locale, false), "{$context}: kunci {$key} tidak ada di lang/{$locale}");
        }
    }

    /** Tanpa kolom sumbernya, label status jatuh ke nilai cadangan ("Belum ada invoice", "Belum dikirim") di semua baris. */
    #[Test]
    public function kolom_sumber_label_ikut_diambil_dari_database(): void {
        $checked = 0;
        foreach ($this->tableReports() as $definition) {
            $model   = new $definition->rowModel;
            $columns = $definition->rowModel::getColumns(1);
            foreach ($columns as $column) {
                if (! ($column['forceAppend'] ?? false)) {
                    continue;
                }
                $select = (new DataTableColumnSelector(new FilterColumnResolver($columns)))
                    ->resolveForSafe($columns, $model, [$column['name'] => true], [], null)['select'];
                foreach ($column['dependsOn'] as $source) {
                    $this->assertContains("{$model->getTable()}.{$source}", $select, "{$definition->key}: {$column['name']} butuh {$source}");
                    $checked++;
                }
            }
        }
        $this->assertGreaterThanOrEqual(8, $checked);
    }

    #[Test]
    public function setiap_kolom_tampil_ada_dan_punya_terjemahan_id_dan_en(): void {
        $this->assertSame(array_keys(self::ROUTES), array_map(fn ($d) => $d->key, $this->tableReports()));

        foreach ($this->tableReports() as $definition) {
            $model   = new $definition->rowModel;
            $columns = collect($definition->rowModel::getColumns(1))->keyBy('name');
            $config  = (new ReflectionProperty($model, 'configColumns'))->getValue($model);

            $this->assertTranslated("{$model->translateKey}.title", $definition->key);
            foreach ($config as $name => $column) {
                if ($column['show'] ?? false) {
                    $this->assertTrue($columns->has($name), "{$definition->key}: kolom tampil {$name} hilang dari getColumns");
                }
            }
            foreach ($columns as $name => $column) {
                // Sama dengan yang dilewati DataTable2 (hidden, ignore, meta append).
                if (($column['hidden'] ?? false) || ($column['ignore'] ?? false) || in_array($name, ['canDelete', 'keyModel', 'route', 'thisModel'], true)) {
                    continue;
                }
                $this->assertTranslated($column['titleTrans'], "{$definition->key}.{$name}");
            }
            $this->assertTrue($columns->has($definition->rowModel::getDefaultSortColumn()), "{$definition->key}: urutan bawaan");
        }
    }

    #[Test]
    public function setiap_laporan_di_katalog_punya_judul_id_dan_en(): void {
        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (app(ReportCatalog::class)->all() as $key => $definition) {
                foreach ([$definition->title, ...array_values($definition->columns), ...array_values($definition->kpiLabels)] as $label) {
                    $this->assertStringStartsNotWith('report.', $label, "{$key} ({$locale})");
                }
            }
        }
    }

    #[Test]
    public function urutan_bawaan_yang_dikirim_ke_tabel_bukan_created_at(): void {
        $this->prepare();

        foreach (self::ROUTES as $key => [$route, $permission]) {
            $expected = '-' . app(ReportCatalog::class)->find($key)->rowModel::getDefaultSortColumn();

            $this->withModelAccess($permission)->get(route($route))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultSort', $expected));
        }
    }

    #[Test]
    public function jenis_servis_dan_status_aktivitas_tampil_diterjemahkan(): void {
        $this->prepare();
        $service = AssetServiceFactory::new()->inProgress()->create(['type' => 'repair']);
        $this->reportInsertRow('asset_service_activities', [
            'id'               => (string) Str::ulid(),
            'asset_service_id' => $service->id,
            'action_date'      => '2026-10-05 09:00:00',
            'description'      => 'Pengecekan',
            'status'           => 'completed',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $this->withModelAccess(AssetService::class)->get(route('reports.workOrder'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('data.data.0.service_type', 'Perbaikan')
                ->where('data.data.0.progress_label', 'Berjalan')
                ->where('filterFields', fn ($fields) => collect($fields)->firstWhere('key', 'service_type')['options'][0]['label'] === 'Perbaikan'));

        $this->withModelAccess(AssetService::class)->get(route('reports.teamActivity'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('data.data.0.activity_status', 'Selesai')
                ->where('data.data.0.pic_label', 'Tanpa PIC')
                ->where('filterFields', fn ($fields) => collect($fields)->firstWhere('key', 'activity_status')['options'][0]['label'] === 'Selesai'));
    }

    #[Test]
    public function tanggal_yang_tidak_terbaca_ditolak_dan_tidak_tersimpan(): void {
        $this->prepare();

        $this->withModelAccess(SalesOrder::class)->get(route('reports.sales', ['date_from' => 'bukan-tanggal']))
            ->assertSessionHasErrors('date_from')
            ->assertSessionMissing('report_filters.sales');
    }

    #[Test]
    public function tanggal_satu_laporan_tidak_terbawa_ke_laporan_lain(): void {
        $this->prepare();
        $this->withModelAccess(SalesOrder::class)->get(route('reports.sales', ['date_from' => '2026-10-01']))->assertOk();

        $this->withModelAccess(PurchaseOrder::class)->get(route('reports.purchase'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filterValues.date_from', null));
    }

    private function prepare(): void {
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, AssetService::class, SalesOrder::class, PurchaseOrder::class, SalesInvoice::class, PurchaseInvoice::class, StockLedgerEntry::class, GeneralLedger::class] as $model) {
            $model::initPermissions();
        }
        $this->withoutVite();
        // Laporan mengikuti cabang dokumen; skenario umum memakai pengguna cabang utama.
        $user = User::factory()->create();
        $this->affiliateWithBranch($user);
        $this->actingAs($user);
        $this->withCookie('lang', 'id');
    }
}
