<?php

namespace Tests\Feature\Core;

use App\Models\Core\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Migrasi widget bawaan: tanggal beku menjadi relatif, filter ubahan pengguna tidak disentuh. */
class DefaultDashboardWidgetFixTest extends TestCase {
    use RefreshDatabase;

    #[Test]
    public function hanya_kartu_bawaan_yang_menjadi_relatif(): void {
        $seeded = $this->card('Total SO Bulan Ini', ['operator' => 'between', 'startDate' => '2026-02-01', 'endDate' => '2026-02-28']);
        $today  = $this->card('Aktivitas Hari Ini', ['operator' => 'is', 'startDate' => '2026-02-10']);
        $edited = $this->card('Total PO Bulan Ini', ['operator' => 'between', 'startDate' => '2026-02-01', 'endDate' => '2026-02-15']);

        (require database_path('migrations/2026_12_24_100002_fix_default_dashboard_widgets.php'))->up();

        $this->assertSame('this_month', $this->relative($seeded));
        $this->assertSame('today', $this->relative($today));
        $this->assertNull($this->relative($edited));
        // Persentase yang tampil tetap ada (pembanding harian), kini dengan interval sehingga form bisa disimpan.
        $stats = DB::table('number_cards')->where('id', $edited)->first(['show_percentage_stats', 'stats_time_interval']);
        $this->assertSame([true, 'daily'], [(bool) $stats->show_percentage_stats, $stats->stats_time_interval]);
    }

    #[Test]
    public function daftar_cepat_bawaan_diperbaiki_dan_kolom_pilihan_pengguna_tetap(): void {
        $filter  = ['root' => ['k' => 'and', 'c' => ['f0' => ['k' => 'required_date', 'o' => '<', 'v' => now()->toDateString()]]]];
        $fixed   = ['root' => ['k' => 'and', 'c' => ['f0' => ['k' => 'required_date', 'o' => '<', 'v' => '2026-02-10']]]];
        $log     = $this->quickList(['label' => 'Log Terbaru', 'model_class' => 'App\Models\Core\Log', 'columns' => ['event', 'created_at']]);
        $custom  = $this->quickList(['label' => 'Log Terbaru', 'model_class' => 'App\Models\Core\Log', 'columns' => ['type']]);
        $overdue = $this->quickList(['label' => 'PO Sudah Lewat Tanggal Dibutuhkan', 'columns' => ['code'], 'filters' => $filter]);
        $edited  = $this->quickList(['label' => 'PO Sudah Lewat Tanggal Dibutuhkan', 'columns' => ['code'], 'filters' => $fixed]);

        (require database_path('migrations/2026_12_24_100002_fix_default_dashboard_widgets.php'))->up();

        $config = fn (string $id): array => json_decode((string) DB::table('dashboard_widgets')->where('id', $id)->value('config'), true);
        $this->assertSame(['action', 'user', 'created_at'], $config($log)['columns']);
        $this->assertSame(['type'], $config($custom)['columns']);
        $period = $config($overdue)['filters']['root']['c']['f0'];
        $this->assertSame(['in_period', 'before', 'today'], [$period['o'], $period['v']['operator'], $period['v']['relative']]);
        $this->assertSame('2026-02-10', $config($edited)['filters']['root']['c']['f0']['v'], 'tanggal pilihan pengguna tetap');
    }

    /** @param  array<string, mixed>  $config */
    private function quickList(array $config): string {
        $dashboard = Dashboard::query()->value('id') ?? Dashboard::create(['title' => 'Uji', 'created_by_id' => User::factory()->create()->id])->id;

        return (string) DashboardWidget::create(['dashboard_id' => $dashboard, 'type' => 'quick_list', 'config' => $config, 'order' => 0, 'width' => 6, 'is_visible' => true])->id;
    }

    /** @param  array<string, string>  $period */
    private function card(string $label, array $period): string {
        $id = (string) Str::ulid();
        DB::table('number_cards')->insert([
            'id'          => $id,
            'label'       => $label,
            'source_type' => 'document_type',
            'function'    => 'count',
            'filters'     => json_encode(['root' => ['k' => 'and', 'c' => ['f0' => ['k' => 'date', 'o' => 'in_period', 'v' => ['period' => 'day', ...$period]]]]]),
        ]);

        return $id;
    }

    private function relative(string $id): ?string {
        return json_decode((string) DB::table('number_cards')->where('id', $id)->value('filters'), true)['root']['c']['f0']['v']['relative'] ?? null;
    }
}
