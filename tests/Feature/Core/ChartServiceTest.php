<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Models\Core\Chart;
use App\Models\Core\CoreSetting;
use App\Models\Core\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Model as AppModel;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\ChartService;
use App\Services\Core\PermissionChecker;
use App\Services\Core\Setting\SettingsService;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChartTestRecord extends AppModel {
    use DataTable, HasUlids;

    protected $table   = 'chart_test_records';
    protected $guarded = ['id'];
}

class ChartServiceTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasTable('chart_test_records')) {
            Schema::create('chart_test_records', function ($t) {
                $t->ulid('id')->primary();
                $t->decimal('amount', 15, 2)->default(0);
                $t->string('category')->nullable();
                $t->timestamps();
            });
        }
    }

    private function service(): ChartService {
        return app(ChartService::class);
    }

    private function noopChecker(): PermissionChecker {
        return new PermissionChecker([]);
    }

    /**
     * Requirement 5.1/5.4: agregat per NILAI DISTINCT (bukan per waktu),
     * dan jalur ini tidak pernah memanggil logic time-series.
     */
    public function test_group_by_aggregates_by_distinct_field_not_time(): void {
        ChartTestRecord::create(['amount' => 10, 'category' => 'A']);
        ChartTestRecord::create(['amount' => 20, 'category' => 'A']);
        ChartTestRecord::create(['amount' => 5, 'category' => 'B']);

        $chart = Chart::create([
            'chart_name'        => 'By Category', 'model_class' => ChartTestRecord::class,
            'chart_source_type' => 'group_by', 'group_by_based_on' => 'category',
            'group_by_type'     => 'sum', 'aggregate_function_based_on' => 'amount',
        ]);

        $result = $this->service()->getData($chart, [], $this->noopChecker());

        $this->assertSame(['A', 'B'], $result['labels']);
        $this->assertSame([30.0, 5.0], $result['datasets'][0]['values']);
    }

    public function test_group_by_count_type(): void {
        ChartTestRecord::create(['category' => 'A']);
        ChartTestRecord::create(['category' => 'A']);
        ChartTestRecord::create(['category' => 'B']);

        $chart = Chart::create([
            'chart_name'        => 'Count By Category', 'model_class' => ChartTestRecord::class,
            'chart_source_type' => 'group_by', 'group_by_based_on' => 'category', 'group_by_type' => 'count',
        ]);

        $result = $this->service()->getData($chart, [], $this->noopChecker());

        $this->assertSame(['A', 'B'], $result['labels']);
        $this->assertSame([2.0, 1.0], $result['datasets'][0]['values']);
    }

    /** Requirement 5.2: limit number_of_groups, urut desc. */
    public function test_group_by_respects_number_of_groups_limit(): void {
        foreach (['A', 'B', 'C'] as $cat) {
            ChartTestRecord::create(['category' => $cat]);
        }

        $chart = Chart::create([
            'chart_name'        => 'Limited', 'model_class' => ChartTestRecord::class,
            'chart_source_type' => 'group_by', 'group_by_based_on' => 'category',
            'group_by_type'     => 'count', 'number_of_groups' => 2,
        ]);

        $result = $this->service()->getData($chart, [], $this->noopChecker());

        $this->assertCount(2, $result['labels']);
    }

    /**
     * Requirement 5.3: label relasi HANYA resolve kalau user punya Select
     * ke model relasinya. `DashboardWidget.dashboard_id` -> `Dashboard`
     * (templateLink ':title', cocok heuristik regex resolver).
     */
    public function test_group_by_relation_label_resolved_only_with_permission(): void {
        $dashboardA = Dashboard::create(['title' => 'Dashboard A']);
        $dashboardB = Dashboard::create(['title' => 'Dashboard B']);
        DashboardWidget::create(['type' => 'text', 'width' => 'full', 'order' => 0, 'is_visible' => true, 'dashboard_id' => $dashboardA->id]);
        DashboardWidget::create(['type' => 'text', 'width' => 'full', 'order' => 1, 'is_visible' => true, 'dashboard_id' => $dashboardA->id]);
        DashboardWidget::create(['type' => 'text', 'width' => 'full', 'order' => 2, 'is_visible' => true, 'dashboard_id' => $dashboardB->id]);

        $chart = Chart::create([
            'chart_name'        => 'By Dashboard', 'model_class' => DashboardWidget::class,
            'chart_source_type' => 'group_by', 'group_by_based_on' => 'dashboard', 'group_by_type' => 'count',
        ]);

        $withPermission = new PermissionChecker([
            Dashboard::class => [0 => [['model' => Dashboard::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]],
        ]);
        $resultWithPermission = $this->service()->getData($chart, [], $withPermission);
        $this->assertContains('Dashboard A', $resultWithPermission['labels']);
        $this->assertContains('Dashboard B', $resultWithPermission['labels']);

        $resultWithoutPermission = $this->service()->getData($chart, [], $this->noopChecker());
        $this->assertNotContains('Dashboard A', $resultWithoutPermission['labels']);
        $this->assertContains($dashboardA->id, $resultWithoutPermission['labels']);
    }

    /**
     * Spec desk-dashboard-content-seeder — kolom `formStatus(es)` (JSON-array
     * cast enum FormStatus, mis. `status`) TIDAK boleh tampil sebagai JSON
     * mentah (`["draft"]`) di label chart group_by — harus diterjemahkan
     * lewat `valueTrans` kolom (sama seperti FormStatus::label()).
     */
    public function test_group_by_formstatuses_column_shows_translated_label_not_raw_json(): void {
        // Kolom `status` (Submitable) di-add DINAMIS oleh initPermissions(),
        // bukan migration statis — belum ada di DB test fresh tanpa ini.
        SalesOrder::initPermissions();
        $customer = Customer::query()->create(['name' => 'C', 'is_disabled' => false]);
        $user     = User::factory()->create();

        SalesOrder::create([
            'code'          => 'SO-STATUS-1', 'date' => now(), 'customer_id' => $customer->id,
            'created_by_id' => $user->id, 'status' => [FormStatus::DRAFT],
        ]);
        SalesOrder::create([
            'code'          => 'SO-STATUS-2', 'date' => now(), 'customer_id' => $customer->id,
            'created_by_id' => $user->id, 'status' => [FormStatus::APPROVED],
        ]);

        $chart = Chart::create([
            'chart_name'        => 'SO by Status', 'model_class' => SalesOrder::class,
            'chart_source_type' => 'group_by', 'group_by_based_on' => 'status', 'group_by_type' => 'count',
        ]);

        $result = $this->service()->getData($chart, [], $this->noopChecker());

        $this->assertContains(__('status.draft'), $result['labels']);
        $this->assertContains(__('status.approved'), $result['labels']);
        foreach ($result['labels'] as $label) {
            $this->assertStringNotContainsString('[', $label, 'Label chart tidak boleh mengandung JSON mentah.');
        }
    }

    /** Requirement 6.1: count per hari dalam heatmap_year. */
    public function test_heatmap_counts_per_day(): void {
        $r1             = ChartTestRecord::create(['amount' => 1]);
        $r1->created_at = '2026-03-01 10:00:00';
        $r1->save();
        $r2             = ChartTestRecord::create(['amount' => 1]);
        $r2->created_at = '2026-03-01 15:00:00';
        $r2->save();
        $r3             = ChartTestRecord::create(['amount' => 1]);
        $r3->created_at = '2025-03-01 10:00:00'; // tahun beda, tidak boleh ikut
        $r3->save();

        $chart = Chart::create([
            'chart_name'        => 'Heatmap', 'model_class' => ChartTestRecord::class,
            'chart_source_type' => 'count', 'visual_type' => 'heatmap', 'heatmap_year' => 2026,
        ]);

        $result = $this->service()->getData($chart, [], $this->noopChecker());
        $dayKey = strtotime('2026-03-01');

        $this->assertSame(2, $result[$dayKey]);
        $this->assertCount(1, $result);
    }

    /** Requirement 3.2/5.4: jalur group_by tidak pernah "count by time". */
    public function test_group_by_does_not_fall_back_to_time_bucketing(): void {
        ChartTestRecord::create(['category' => 'A']);

        $chart = Chart::create([
            'chart_name'        => 'Regression', 'model_class' => ChartTestRecord::class,
            'chart_source_type' => 'group_by', 'group_by_based_on' => 'category', 'group_by_type' => 'count',
            'timeseries'        => true, 'based_on' => 'created_at', 'time_interval' => 'monthly',
        ]);

        $result = $this->service()->getData($chart, [], $this->noopChecker());

        // Hasil group_by TIDAK punya struktur 'period' (ciri jalur time-series).
        $this->assertArrayHasKey('labels', $result);
        $this->assertArrayNotHasKey('period', $result);
    }

    /** Hari, bulan, dan tahun grafik mengikuti zona perusahaan (27 Desember 2026). */
    public function test_heatmap_and_time_series_bucket_by_the_company_timezone(): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'Asia/Jakarta']);
        // 31 Desember 2025 18:00 UTC = 1 Januari 2026 01:00 WIB.
        $record             = ChartTestRecord::create(['amount' => 10]);
        $record->created_at = '2025-12-31 18:00:00';
        $record->save();
        $base = ['model_class' => ChartTestRecord::class, 'based_on' => 'created_at'];

        $heatmap = $this->service()->getData(Chart::create($base + ['chart_name' => 'TzH', 'chart_source_type' => 'count', 'visual_type' => 'heatmap', 'heatmap_year' => 2026]), [], $this->noopChecker());
        $this->assertSame([strtotime('2026-01-01') => 1], $heatmap);

        $series = $this->service()->getData(Chart::create($base + ['chart_name' => 'TzS', 'chart_source_type' => 'average', 'value_based_on' => 'amount', 'visual_type' => 'table', 'time_interval' => 'month']), [], $this->noopChecker(), ['locale' => 'en']);
        $this->assertSame([['period' => 'Jan 2026', 'average' => 10.0]], array_values($series));
    }

    /** Grafik deret waktu memakai `timespan`-nya, berakhir hari ini (31 Desember 2026). */
    public function test_time_series_is_limited_to_the_chart_timespan(): void {
        $this->travelTo('2026-06-20 05:00:00');
        foreach (['2026-06-10 05:00:00' => 10, '2026-03-10 05:00:00' => 99] as $date => $amount) {
            $record             = ChartTestRecord::create(['amount' => $amount]);
            $record->created_at = $date;
            $record->save();
        }

        $chart = Chart::create([
            'chart_name'     => 'Span', 'model_class' => ChartTestRecord::class, 'chart_source_type' => 'average',
            'value_based_on' => 'amount', 'based_on' => 'created_at', 'visual_type' => 'table', 'time_interval' => 'month',
            'timespan'       => 'last_month',
        ]);
        $series = $this->service()->getData($chart, [], $this->noopChecker(), ['locale' => 'en']);

        $this->assertNotContains(99.0, array_column(array_values($series), 'average'));
        $this->assertContains(10.0, array_column(array_values($series), 'average'));
    }
}
