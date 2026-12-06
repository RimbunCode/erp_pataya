<?php

namespace Tests\Feature\Core;

use App\Enums\DeskType;
use App\Models\Core\Chart;
use App\Models\Core\Dashboard;
use App\Models\Core\Desk;
use App\Models\Core\NumberCard;
use App\Models\DashboardWidget;
use App\Models\Model as AppModel;
use App\Models\User\User;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DeskSourceAccessRecord extends AppModel {
    use DataTable, HasUlids;

    protected $table   = 'desk_source_access_records';
    protected $guarded = ['id'];
}

/**
 * Kartu dan chart yang model sumbernya tidak boleh dibaca pengguna tidak tampil di dasbor, tidak ikut terhapus dan
 * tidak berpindah tempat saat pengguna itu menyimpan dasbor, dan tidak bisa ditambahkan olehnya (SEC-18).
 *
 * Tata letak uji: tiap widget diberi `config.k` sebagai label. Widget tersembunyi (H*) menunjuk model sumber yang
 * tidak boleh dibaca pengguna terbatas.
 *
 *   tingkat atas: S1[V1, H1, V2, H2], H0, T1, S2[H4, V3], H3, OP
 */
class DeskDashboardSourceAccessTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    private Desk $desk;

    private Dashboard $dashboard;

    private NumberCard $hiddenCard;

    private Chart $hiddenChart;

    /** @var array<string, DashboardWidget> */
    private array $w = [];

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        if (! Schema::hasTable('desk_source_access_records')) {
            Schema::create('desk_source_access_records', function ($t) {
                $t->ulid('id')->primary();
                $t->timestamps();
            });
        }

        $this->user      = User::factory()->create();
        $this->desk      = Desk::factory()->create(['type' => DeskType::Custom, 'owner_id' => $this->user->id]);
        $this->dashboard = $this->desk->resolveDashboard();

        $this->hiddenCard  = NumberCard::create(['label' => 'Hidden card', 'model_class' => DeskSourceAccessRecord::class, 'function' => 'count', 'is_shared_all' => true]);
        $this->hiddenChart = Chart::create(['chart_name' => 'Hidden chart', 'model_class' => DeskSourceAccessRecord::class, 'chart_source_type' => 'count', 'is_shared_all' => true]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function widget(string $key, string $type, int $order, ?string $parent = null, array $attributes = []): void {
        $this->w[$key] = DashboardWidget::create([
            'dashboard_id' => $this->dashboard->id,
            'type'         => $type,
            'config'       => ['k' => $key],
            'width'        => 3,
            'order'        => $order,
            'parent_id'    => $parent === null ? null : $this->w[$parent]->id,
            'is_visible'   => true,
            ...$attributes,
        ]);
    }

    private function layout(): void {
        $open = NumberCard::create(['label' => 'Custom card', 'source_type' => 'custom', 'is_shared_all' => true]);
        $card = ['number_card_id' => $this->hiddenCard->id];
        $chrt = ['chart_id' => $this->hiddenChart->id];

        $this->widget('S1', 'section', 0);
        $this->widget('H0', 'card', 1, null, $card);
        $this->widget('T1', 'text', 2);
        $this->widget('S2', 'section', 3);
        $this->widget('H3', 'chart', 4, null, $chrt);
        $this->widget('OP', 'card', 5, null, ['number_card_id' => $open->id]);

        $this->widget('V1', 'spacer', 0, 'S1');
        $this->widget('H1', 'card', 1, 'S1', $card);
        $this->widget('V2', 'spacer', 2, 'S1');
        $this->widget('H2', 'chart', 3, 'S1', $chrt);

        $this->widget('H4', 'card', 0, 'S2', $card);
        $this->widget('V3', 'spacer', 1, 'S2');
    }

    /** @return array<string, mixed> */
    private function permissions(bool $canRead): array {
        return $canRead ? [DeskSourceAccessRecord::class => [0 => [[
            'model' => DeskSourceAccessRecord::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true],
        ]]]] : [];
    }

    private function actingWith(bool $canRead): static {
        return $this->withCookie('active_desk', $this->desk->id)
            ->withCookie('lang', 'en')
            ->withHeader('Accept', 'application/json')
            ->withSession(['permissions' => $this->permissions($canRead), 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->actingAs($this->user);
    }

    /**
     * Baris payload seperti yang dikirim halaman dasbor: `ref` widget lama adalah id-nya.
     *
     * @return array<string, mixed>
     */
    private function row(string $key, ?string $parent = null): array {
        $widget = $this->w[$key];

        return [
            'ref'        => $widget->id,
            'parent_ref' => $parent === null ? null : $this->w[$parent]->id,
            'type'       => $widget->type,
            'config'     => $widget->config,
            'width'      => 3,
            'numberCard' => $widget->number_card_id === null ? null : ['id' => $widget->number_card_id],
            'chart'      => $widget->chart_id === null ? null : ['id' => $widget->chart_id],
        ];
    }

    /**
     * Payload pengguna terbatas, apa adanya seperti tampilan dasbornya.
     *
     * @return list<array<string, mixed>>
     */
    private function visibleRows(): array {
        return array_map(fn (array $args) => $this->row(...$args), [
            ['S1'], ['V1', 'S1'], ['V2', 'S1'], ['T1'], ['S2'], ['V3', 'S2'], ['OP'],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function save(array $rows, bool $canRead = false): TestResponse {
        return $this->actingWith($canRead)->post(route('dashboard.widgets.update'), ['widgets' => $rows]);
    }

    /**
     * Tata letak dari database sebagai teks, mis. `S1[V1,H1],H0`.
     *
     * @return list<string>
     */
    private function tree(?string $parentId = null): array {
        return DashboardWidget::query()
            ->where('dashboard_id', $this->dashboard->id)
            ->where('parent_id', $parentId)
            ->orderBy('order')
            ->get()
            ->map(function (DashboardWidget $widget) {
                $children = $this->tree($widget->id);

                return $widget->config['k'] . ($children === [] ? '' : '[' . implode(',', $children) . ']');
            })
            ->all();
    }

    private function treeText(): string {
        return implode(',', $this->tree());
    }

    /**
     * @param  list<array<string, mixed>>  $widgets
     */
    private function propsTree(array $widgets): string {
        return implode(',', array_map(function (array $widget) {
            $children = $this->propsTree($widget['children'] ?? []);

            return $widget['config']['k'] . ($children === '' ? '' : '[' . $children . ']');
        }, $widgets));
    }

    /** @return array<string, mixed> */
    private function homeProps(bool $canRead): array {
        $props = [];
        $this->actingWith($canRead)->get(route('dashboard'))->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    // ---- Tampilan dasbor -----------------------------------------------------------------------------

    public function test_dashboard_page_omits_hidden_cards_and_charts_at_every_level(): void {
        $this->layout();
        // Kartu tersembunyi sampai tingkat ketiga (cucu) tetap tidak boleh keluar.
        $this->widget('LC', 'link_card', 2, 'S2');
        $this->widget('H5', 'card', 0, 'LC', ['number_card_id' => $this->hiddenCard->id]);
        $this->widget('V4', 'spacer', 1, 'LC');

        $limited = $this->propsTree($this->homeProps(false)['dashboard']['widgets']);
        $full    = $this->propsTree($this->homeProps(true)['dashboard']['widgets']);

        $this->assertSame('S1[V1,V2],T1,S2[V3,LC[V4]],OP', $limited);
        $this->assertSame('S1[V1,H1,V2,H2],H0,T1,S2[H4,V3,LC[H5,V4]],H3,OP', $full);
    }

    // ---- Menyimpan dasbor: widget tersembunyi -------------------------------------------------------

    public function test_saving_unchanged_dashboard_keeps_hidden_widgets_in_place_for_every_user(): void {
        $this->layout();
        $before    = $this->treeText();
        $hiddenIds = collect(['H0', 'H1', 'H2', 'H3', 'H4'])->map(fn (string $key) => $this->w[$key]->id)->all();

        $this->save($this->visibleRows())->assertNoContent();

        $this->assertSame('S1[V1,H1,V2,H2],H0,T1,S2[H4,V3],H3,OP', $before);
        $this->assertSame($before, $this->treeText());
        // Widget tersembunyi tidak dibuat ulang dan tidak pernah yatim.
        $this->assertSame(5, DashboardWidget::query()->whereIn('id', $hiddenIds)->count());
        $this->assertSame([], DashboardWidget::query()->whereIn('id', $hiddenIds)->whereNotNull('parent_id')->whereDoesntHave('parent')->pluck('id')->all());
        // Pengguna yang boleh melihat semuanya mendapat urutan yang sama.
        $this->assertSame($before, $this->propsTree($this->homeProps(true)['dashboard']['widgets']));
        // Tidak ada dua widget bersaudara dengan urutan sama.
        foreach (DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->get()->groupBy(fn ($widget) => $widget->parent_id ?? '') as $siblings) {
            $this->assertSame($siblings->count(), $siblings->pluck('order')->unique()->count());
        }
    }

    public function test_saving_repeatedly_does_not_change_the_layout(): void {
        $this->layout();
        $before = $this->treeText();

        $this->save($this->visibleRows())->assertNoContent();
        // Putaran kedua memakai id baru hasil pembuatan ulang, seperti halaman yang dimuat ulang.
        foreach (DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->get() as $widget) {
            $this->w[$widget->config['k']] = $widget;
        }
        $this->save($this->visibleRows())->assertNoContent();

        $this->assertSame($before, $this->treeText());
    }

    public function test_saving_twice_without_reloading_the_page_keeps_the_layout(): void {
        $this->layout();
        $before = $this->treeText();
        // Halaman tidak dimuat ulang setelah menyimpan: payload kedua sama persis dengan yang pertama (ref lama).
        $rows = $this->visibleRows();

        $this->save($rows)->assertNoContent();
        $this->assertSame($before, $this->treeText());

        $this->save($rows)->assertNoContent();
        $this->assertSame($before, $this->treeText());
        $this->assertSame($before, $this->propsTree($this->homeProps(true)['dashboard']['widgets']));
    }

    public function test_saving_twice_without_reloading_still_places_hidden_widgets_after_a_reorder(): void {
        $this->layout();
        $first = $this->visibleRows();
        $this->save($first)->assertNoContent();

        // Simpan kedua memakai ref lama sambil mengubah urutan.
        $second = [
            $this->row('S1'), $this->row('V2', 'S1'), $this->row('V1', 'S1'),
            $this->row('T1'), $this->row('S2'), $this->row('V3', 'S2'), $this->row('OP'),
        ];
        $this->save($second)->assertNoContent();

        $this->assertSame('S1[V2,H2,V1,H1],H0,T1,S2[H4,V3],H3,OP', $this->treeText());
    }

    public function test_rejected_save_does_not_create_an_empty_dashboard(): void {
        $this->desk = Desk::factory()->create(['type' => DeskType::Custom, 'owner_id' => $this->user->id]);
        $this->assertNull($this->desk->dashboard_id);
        $dashboards = Dashboard::query()->count();

        $row = ['type' => 'card', 'config' => null, 'width' => 3, 'numberCard' => ['id' => $this->hiddenCard->id]];
        $this->save([$row])->assertUnprocessable();

        $this->assertNull($this->desk->fresh()->dashboard_id);
        $this->assertSame($dashboards, Dashboard::query()->count());
    }

    public function test_hidden_widgets_follow_their_section_when_user_reorders_visible_widgets(): void {
        $this->layout();
        $rows = [
            $this->row('S1'), $this->row('V2', 'S1'), $this->row('V1', 'S1'),
            $this->row('T1'), $this->row('S2'), $this->row('V3', 'S2'), $this->row('OP'),
        ];

        $this->save($rows)->assertNoContent();

        $this->assertSame('S1[V2,H2,V1,H1],H0,T1,S2[H4,V3],H3,OP', $this->treeText());
    }

    public function test_hidden_widget_stays_first_when_visible_widgets_before_it_are_removed(): void {
        $this->layout();
        $rows = [
            $this->row('S1'), $this->row('V2', 'S1'),
            $this->row('T1'), $this->row('S2'), $this->row('V3', 'S2'), $this->row('OP'),
        ];

        $this->save($rows)->assertNoContent();

        $this->assertSame('S1[H1,V2,H2],H0,T1,S2[H4,V3],H3,OP', $this->treeText());
    }

    public function test_hidden_widgets_move_to_top_level_when_user_removes_their_section(): void {
        $this->layout();
        $rows = [$this->row('T1'), $this->row('S2'), $this->row('V3', 'S2'), $this->row('OP')];

        $this->save($rows)->assertNoContent();

        $this->assertSame('H0,T1,S2[H4,V3],H3,OP,H1,H2', $this->treeText());
        $this->assertNull($this->w['H1']->fresh()->parent_id);
        $this->assertNull($this->w['H2']->fresh()->parent_id);
    }

    public function test_hidden_widgets_do_not_follow_a_row_that_only_reuses_the_old_section_ref(): void {
        $this->layout();
        $reused         = $this->row('S1');
        $reused['type'] = 'text';

        $this->save([$reused, $this->row('T1'), $this->row('S2'), $this->row('V3', 'S2'), $this->row('OP')])->assertNoContent();

        $this->assertSame('S1,H0,T1,S2[H4,V3],H3,OP,H1,H2', $this->treeText());
    }

    public function test_user_with_full_access_replaces_everything_as_before(): void {
        $this->layout();

        $this->save([$this->row('S1'), $this->row('H1', 'S1')], canRead: true)->assertNoContent();

        $this->assertSame('S1[H1]', $this->treeText());
        $this->assertSame(1, DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->where('type', 'card')->count());
    }

    // ---- Menyimpan dasbor: baris baru atas sumber yang tidak boleh dipakai ---------------------------

    public function test_new_card_or_chart_row_on_unusable_source_is_rejected(): void {
        $this->layout();
        $before = $this->treeText();
        $count  = DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->count();

        $card = [...$this->visibleRows(), ['type' => 'card', 'config' => null, 'width' => 3, 'numberCard' => ['id' => $this->hiddenCard->id]]];
        $this->save($card)->assertUnprocessable()->assertJsonValidationErrors(['widgets.7.numberCard.id']);

        $chart = [...$this->visibleRows(), ['type' => 'chart', 'config' => null, 'width' => 3, 'chart' => ['id' => $this->hiddenChart->id]]];
        $this->save($chart)->assertUnprocessable()->assertJsonValidationErrors(['widgets.7.chart.id']);

        $this->assertSame($before, $this->treeText());
        $this->assertSame($count, DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->count());
    }

    public function test_row_reusing_a_hidden_widget_ref_for_another_source_is_rejected(): void {
        $this->layout();
        $other = NumberCard::create(['label' => 'Other hidden', 'model_class' => DeskSourceAccessRecord::class, 'function' => 'count', 'is_shared_all' => true]);

        $row               = $this->row('H0');
        $row['numberCard'] = ['id' => $other->id];

        $this->save([...$this->visibleRows(), $row])->assertUnprocessable();
    }

    public function test_existing_hidden_widget_row_is_not_duplicated_when_sent_back(): void {
        $this->layout();
        $before = $this->treeText();
        $cards  = DashboardWidget::query()->where('number_card_id', $this->hiddenCard->id)->count();

        $this->save([...$this->visibleRows(), $this->row('H0')])->assertNoContent();

        $this->assertSame($before, $this->treeText());
        $this->assertSame($cards, DashboardWidget::query()->where('number_card_id', $this->hiddenCard->id)->count());
    }

    public function test_user_with_access_can_add_card_on_the_source(): void {
        $this->layout();

        $row = ['type' => 'card', 'config' => ['k' => 'NEW'], 'width' => 3, 'numberCard' => ['id' => $this->hiddenCard->id]];
        $this->save([$this->row('S1'), $row], canRead: true)->assertNoContent();

        $this->assertSame('S1,NEW', $this->treeText());
    }
}
