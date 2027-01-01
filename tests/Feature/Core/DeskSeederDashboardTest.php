<?php

namespace Tests\Feature\Core;

use App\Enums\Domain;
use App\Models\Asset\Asset;
use App\Models\Core\Chart;
use App\Models\Core\Desk;
use App\Models\Core\NumberCard;
use App\Models\DashboardWidget;
use App\Models\Helpdesk\Ticket;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Sales\SalesOrder;
use App\Services\Core\FilterEvaluator;
use Database\Factories\Sales\SalesOrderFactory;
use Database\Seeders\DeskSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Spec desk-dashboard-content-seeder — konten Dashboard 9 Desk system.
 */
class DeskSeederDashboardTest extends TestCase {
    use RefreshDatabase;

    public function test_seeder_fills_dashboard_for_every_system_desk(): void {
        (new DeskSeeder)->run();

        $this->assertSame(9, Desk::whereNotNull('dashboard_id')->count());

        foreach (Desk::whereNotNull('dashboard_id')->get() as $desk) {
            $this->assertGreaterThan(
                0,
                DashboardWidget::where('dashboard_id', $desk->dashboard_id)->count(),
                "Desk domain={$desk->domain->value} tidak punya widget dashboard.",
            );
        }
    }

    public function test_every_desk_has_card_chart_quick_list_and_link_card(): void {
        (new DeskSeeder)->run();

        foreach (Desk::whereNotNull('dashboard_id')->get() as $desk) {
            $types = DashboardWidget::where('dashboard_id', $desk->dashboard_id)->pluck('type')->all();

            $this->assertContains('card', $types, "Desk {$desk->domain->value} tidak punya card.");
            $this->assertContains('chart', $types, "Desk {$desk->domain->value} tidak punya chart.");
            $this->assertContains('quick_list', $types, "Desk {$desk->domain->value} tidak punya quick_list.");
            $this->assertContains('link_card', $types, "Desk {$desk->domain->value} tidak punya link_card.");
            $this->assertContains('link_card_item', $types, "Desk {$desk->domain->value} tidak punya link_card_item.");
            $this->assertNotContains('shortcut', $types, "Desk {$desk->domain->value} seharusnya tidak punya shortcut.");
        }
    }

    public function test_seeder_is_idempotent_when_run_twice(): void {
        (new DeskSeeder)->run();
        $firstCount = DashboardWidget::count();

        (new DeskSeeder)->run();

        $this->assertSame($firstCount, DashboardWidget::count());
    }

    public function test_seeder_does_not_overwrite_dashboard_with_existing_manual_widget(): void {
        (new DeskSeeder)->run();

        $salesDesk = Desk::where('domain', Domain::Sales->value)->firstOrFail();
        DashboardWidget::where('dashboard_id', $salesDesk->dashboard_id)->delete();
        DashboardWidget::create([
            'dashboard_id' => $salesDesk->dashboard_id,
            'type'         => 'text',
            'config'       => ['json' => null, 'html' => '<p>Edit manual user</p>'],
            'order'        => 0,
            'width'        => 12,
            'is_visible'   => true,
        ]);

        (new DeskSeeder)->run();

        $this->assertSame(
            1,
            DashboardWidget::where('dashboard_id', $salesDesk->dashboard_id)->count(),
            'Seeder seharusnya skip desk yang sudah punya widget (hasil edit manual), bukan menimpa.',
        );
    }

    public function test_group_by_charts_have_required_fields(): void {
        (new DeskSeeder)->run();

        $groupByCharts = Chart::where('chart_source_type', 'group_by')->get();
        $this->assertGreaterThan(0, $groupByCharts->count());
        foreach ($groupByCharts as $chart) {
            $this->assertNotEmpty($chart->group_by_based_on, "Chart '{$chart->chart_name}' group_by tanpa group_by_based_on.");
            $this->assertNotEmpty($chart->group_by_type, "Chart '{$chart->chart_name}' group_by tanpa group_by_type.");
        }
    }

    public function test_month_cards_skip_draft_and_canceled_documents(): void {
        SalesOrder::initPermissions();
        (new DeskSeeder)->run();
        $card = NumberCard::where('label', 'Total SO Bulan Ini')->sole();
        foreach ([['draft'], ['canceled'], ['need_approval'], ['rejected'], ['to_deliver', 'to_bill'], null] as $status) {
            $order = SalesOrderFactory::new()->create(['date' => now()]);
            DB::table('sales_orders')->where('id', $order->id)->update(['status' => $status === null ? null : json_encode($status)]);
        }
        $query = SalesOrder::query();
        (new FilterEvaluator(collect(SalesOrder::getColumns(1))->keyBy('name')->all()))->apply($query, $card->filters);
        $this->assertSame(2, $query->count());

        // Database yang sudah di-seed: kartu lama hanya berkondisi bulan.
        $filters = $card->filters;
        unset($filters['root']['c']['f1']);
        $card->update(['filters' => $filters]);
        $migration = require database_path('migrations/2026_12_27_100030_exclude_draft_and_canceled_from_month_cards.php');
        $migration->up();
        $migration->up();
        $this->assertSame(['f0', 'f1'], array_keys($card->fresh()->filters['root']['c']));
    }

    public function test_every_seeded_month_card_constrains_status(): void {
        (new DeskSeeder)->run();

        foreach (['Total SO', 'Total PO', 'Value Adjustment', 'Work Order', 'Sales Invoice', 'Purchase Invoice'] as $label) {
            $card = NumberCard::where('label', "{$label} Bulan Ini")->sole();
            $card->model_class::initPermissions();
            $query = $card->model_class::query();
            (new FilterEvaluator(collect($card->model_class::getColumns(1))->keyBy('name')->all()))->apply($query, $card->filters);

            $this->assertContains('canceled', $query->getBindings(), $label);
            $this->assertContains('rejected', $query->getBindings(), $label);
            $this->assertStringContainsString('status', $query->toSql(), $label);
        }
    }

    /** Operator yang tidak dikenal dibuang diam-diam, jadi setiap filter bawaan wajib benar-benar membentuk kondisi. */
    public function test_seeded_status_filters_constrain_the_query(): void {
        // Kolom `status` model Submitable ditambahkan saat runtime, bukan oleh migrasi.
        foreach ([PurchaseRequest::class, Asset::class, Ticket::class] as $model) {
            $model::initPermissions();
        }
        (new DeskSeeder)->run();

        foreach (['PR Menunggu Approval' => 'need_approval', 'Total Asset Aktif' => 'active', 'Ticket Open' => 'in_progress'] as $label => $status) {
            $card  = NumberCard::where('label', $label)->sole();
            $query = $card->model_class::query();
            (new FilterEvaluator(collect($card->model_class::getColumns(1))->keyBy('name')->all()))->apply($query, $card->filters);

            $this->assertContains($status, $query->getBindings(), $label);
        }

        $card  = NumberCard::where('label', 'Total Depresiasi Terakumulasi')->sole();
        $query = $card->model_class::query();
        (new FilterEvaluator(collect($card->model_class::getColumns(1))->keyBy('name')->all()))->apply($query, $card->filters);
        $this->assertStringContainsString('schedule_date', $query->toSql());

        // Database yang sudah di-seed: operator lama diganti, kartu penyusutan tanpa filter dibatasi.
        $card->update(['filters' => null]);
        $asset = NumberCard::where('label', 'Total Asset Aktif')->sole();
        $asset->update(['filters' => ['root' => ['k' => 'and', 'c' => ['f0' => ['k' => 'status', 'o' => 'like', 'v' => 'active']]]]]);
        $migration = require database_path('migrations/2026_12_31_200004_fix_ignored_filters_on_default_dashboard_widgets.php');
        $migration->up();
        $migration->up();
        $this->assertSame('has', $asset->fresh()->filters['root']['c']['f0']['o']);
        $this->assertSame('schedule_date', $card->fresh()->filters['root']['c']['f0']['k']);
    }

    public function test_cards_with_non_count_function_have_aggregate_column(): void {
        (new DeskSeeder)->run();

        $cards = NumberCard::where('function', '!=', 'count')->get();
        $this->assertGreaterThan(0, $cards->count());
        foreach ($cards as $card) {
            $this->assertNotEmpty($card->aggregate_function_based_on, "NumberCard '{$card->label}' function!=count tanpa aggregate_function_based_on.");
        }
    }

    // Test model_id -> Permission resolution SENGAJA tidak diuji di sini:
    // PermissionSeeder::run() standalone butuh >1GB memory (isu pre-existing
    // di luar scope spec ini, lihat memory project_pretest_bugs_dev_rahmad_5).
    // Resolusi model_id tetap tervalidasi tidak langsung lewat
    // `php artisan db:seed` penuh (Task 8 tasks.md — DatabaseSeeder jalankan
    // PermissionSeeder SEBELUM DeskSeeder, urutan sudah benar).
}
