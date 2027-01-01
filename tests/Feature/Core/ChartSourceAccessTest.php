<?php

namespace Tests\Feature\Core;

use App\Http\Controllers\Core\ChartController;
use App\Models\Core\Chart;
use App\Models\Core\Log;
use App\Models\Core\Tag;
use App\Models\Core\Todo;
use App\Models\Finances\GeneralLedger;
use App\Models\Model as AppModel;
use App\Models\User\Permission as PermissionModel;
use App\Models\User\User;
use App\Services\Core\CustomChartSource\CustomChartSourceRegistry;
use App\Traits\DataTable;
use App\Traits\GuardsGenericLookup;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChartAccessRecord extends AppModel {
    use DataTable, HasUlids;

    protected $table               = 'chart_access_records';
    protected $guarded             = ['id'];
    protected $hidden              = ['secret'];
    protected $casts               = ['quantity' => 'integer'];
    protected array $configColumns = ['parent' => [], 'guardedItems' => []];

    public function parent(): BelongsTo {
        return $this->belongsTo(ChartAccessParent::class, 'parent_id');
    }

    public function guardedItems(): HasMany {
        return $this->hasMany(ChartAccessGuardedRecord::class, 'record_id');
    }
}

class ChartAccessParent extends AppModel {
    use DataTable, HasUlids;

    protected $table   = 'chart_access_parents';
    protected $guarded = ['id'];

    public static function templateLink() {
        return ':name';
    }
}

class ChartAccessGuardedRecord extends AppModel {
    use DataTable, GuardsGenericLookup, HasUlids;

    protected $table   = 'chart_access_guarded_records';
    protected $guarded = ['id'];
    protected $casts   = ['quantity' => 'integer'];
}

/**
 * Pengerasan izin dan validasi input Chart (SEC-18), pola sama dengan NumberCardSourceAccessTest.
 */
class ChartSourceAccessTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasTable('chart_access_records')) {
            Schema::create('chart_access_records', function ($t) {
                $t->ulid('id')->primary();
                $t->string('category')->nullable();
                $t->decimal('amount', 15, 2)->default(0);
                $t->string('secret')->nullable();
                $t->integer('quantity')->default(0);
                $t->string('parent_id')->nullable();
                $t->string('created_by_id')->nullable();
                $t->timestamps();
            });
            Schema::create('chart_access_parents', function ($t) {
                $t->ulid('id')->primary();
                $t->string('name');
                $t->timestamps();
            });
            Schema::create('chart_access_guarded_records', function ($t) {
                $t->ulid('id')->primary();
                $t->string('category')->nullable();
                $t->string('record_id')->nullable();
                $t->integer('quantity')->default(0);
                $t->timestamps();
            });
        }

        $this->user = User::factory()->create();
    }

    /**
     * @param  list<class-string>  $selectOn
     * @param  list<class-string>  $onlyCreatorOn
     */
    private function actingWith(array $selectOn = [], array $onlyCreatorOn = [], ?User $user = null): static {
        $permissions = [
            Chart::class => [0 => [[
                'model'       => Chart::class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'create' => true, 'write' => true, 'delete' => true, 'read' => true],
            ]]],
        ];
        foreach ([...$selectOn, ...$onlyCreatorOn] as $class) {
            $permissions[$class] = [0 => [[
                'model'       => $class, 'level' => 0, 'only_creator' => \in_array($class, $onlyCreatorOn, true),
                'permissions' => ['select' => true, 'read' => true],
            ]]];
        }

        return $this
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->withHeader('Accept', 'application/json')
            ->actingAs($user ?? $this->user);
    }

    private function permissionRow(string $class): PermissionModel {
        return PermissionModel::firstOrCreate(['model' => $class], ['module' => 'Core', 'name' => class_basename($class)]);
    }

    /** @return array<string,mixed> */
    private function payload(string $class, array $extra = []): array {
        return [
            'chart_name'        => 'Chart', 'chart_source_type' => 'group_by', 'visual_type' => 'bar',
            'group_by_based_on' => 'category', 'group_by_type' => 'count',
            'model'             => ['id' => $this->permissionRow($class)->id, 'model' => $class],
            ...$extra,
        ];
    }

    private function chart(string $class, array $attributes = []): Chart {
        return Chart::create([
            'chart_name'        => 'Chart', 'model_class' => $class, 'chart_source_type' => 'group_by',
            'group_by_based_on' => 'category', 'group_by_type' => 'count', 'visual_type' => 'bar', ...$attributes,
        ]);
    }

    /** @return list<string> */
    private function recordQueries(callable $run): array {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $run();

        return $queries;
    }

    // ---- Simpan chart --------------------------------------------------------------------------

    public function test_store_rejected_when_user_cannot_read_source_model(): void {
        $this->actingWith([])->post(route('charts.store'), $this->payload(ChartAccessRecord::class))->assertForbidden();
        $this->actingWith([ChartAccessRecord::class])
            ->post(route('charts.store'), $this->payload(ChartAccessGuardedRecord::class, ['is_shared_all' => true]))
            ->assertForbidden();
        $this->actingWith([ChartAccessRecord::class])
            ->post(route('charts.store'), $this->payload(GeneralLedger::class, ['is_shared_all' => true]))
            ->assertForbidden();

        $this->assertDatabaseCount('charts', 0);
    }

    public function test_store_rejected_for_guarded_model_with_only_creator_permission(): void {
        $this->actingWith([], [ChartAccessGuardedRecord::class])
            ->post(route('charts.store'), $this->payload(ChartAccessGuardedRecord::class, ['is_shared_all' => true]))
            ->assertForbidden();
        $this->actingWith([ChartAccessGuardedRecord::class])
            ->post(route('charts.store'), $this->payload(ChartAccessGuardedRecord::class))
            ->assertRedirect();
    }

    public function test_store_rejected_when_class_does_not_match_permission_row(): void {
        $payload                   = $this->payload(ChartAccessRecord::class);
        $payload['model']['model'] = GeneralLedger::class;

        $this->actingWith([ChartAccessRecord::class, GeneralLedger::class])
            ->post(route('charts.store'), $payload)
            ->assertJsonValidationErrors(['model.model']);
    }

    public function test_store_keeps_class_name_from_permission_row(): void {
        $payload                   = $this->payload(ChartAccessRecord::class);
        $payload['model']['model'] = strtolower(ChartAccessRecord::class);

        $this->actingWith([ChartAccessRecord::class])->post(route('charts.store'), $payload)->assertRedirect();

        $this->assertDatabaseHas('charts', ['model_class' => ChartAccessRecord::class]);
    }

    public function test_store_rejects_columns_outside_model_columns(): void {
        $acting = fn () => $this->actingWith([ChartAccessRecord::class]);

        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, ['group_by_based_on' => 'category_not_a_column_marker']))
            ->assertJsonValidationErrors(['group_by_based_on']);
        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, ['group_by_type' => 'sum', 'aggregate_function_based_on' => 'secret']))
            ->assertJsonValidationErrors(['aggregate_function_based_on']);
        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, [
            'chart_source_type' => 'sum', 'based_on' => 'created_at_not_a_column_marker', 'value_based_on' => 'amount',
        ]))->assertJsonValidationErrors(['based_on']);
        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, [
            'chart_source_type' => 'sum', 'based_on' => 'created_at', 'value_based_on' => 'amount_not_a_column_marker',
        ]))->assertJsonValidationErrors(['value_based_on']);

        $this->assertDatabaseCount('charts', 0);
    }

    public function test_store_accepts_model_columns(): void {
        $this->actingWith([ChartAccessRecord::class])->post(route('charts.store'), $this->payload(ChartAccessRecord::class, [
            'chart_source_type' => 'sum', 'based_on' => 'created_at', 'value_based_on' => 'amount', 'time_interval' => 'monthly',
        ]))->assertRedirect();

        $this->assertDatabaseHas('charts', ['based_on' => 'created_at', 'value_based_on' => 'amount']);
    }

    public function test_update_and_show_rejected_when_current_source_model_is_not_readable(): void {
        $chart = $this->chart(ChartAccessGuardedRecord::class, ['is_shared_all' => true]);

        $this->actingWith([ChartAccessRecord::class])
            ->put(route('charts.update', $chart), $this->payload(ChartAccessRecord::class))
            ->assertForbidden();
        $this->actingWith([ChartAccessRecord::class])->get(route('charts.show', $chart))->assertForbidden();
    }

    // ---- Data chart ----------------------------------------------------------------------------

    public function test_data_rejected_for_shared_chart_without_permission_on_source_model(): void {
        ChartAccessGuardedRecord::create(['category' => 'A']);
        ChartAccessRecord::create(['category' => 'A']);
        $guarded = $this->chart(ChartAccessGuardedRecord::class, ['is_shared_all' => true]);
        $plain   = $this->chart(ChartAccessRecord::class, ['is_shared_all' => true]);
        $ledger  = $this->chart(GeneralLedger::class, ['is_shared_all' => true, 'group_by_based_on' => 'status']);

        $this->actingWith([])->post(route('charts.getData', $guarded))->assertForbidden();
        $this->actingWith([])->post(route('charts.getData', $plain))->assertForbidden();
        $this->actingWith([])->post(route('charts.getData', $ledger))->assertForbidden();
        $this->actingWith([ChartAccessGuardedRecord::class])->post(route('charts.getData', $guarded))->assertOk();
        $this->actingWith([GeneralLedger::class])->post(route('charts.getData', $ledger))->assertOk();
    }

    /** GAPA-2: izin baca model sumber cukup; izin atas entitas Chart tidak diperlukan. */
    public function test_data_needs_the_source_model_permission_and_visibility(): void {
        $chart = $this->chart(ChartAccessRecord::class);

        $this
            ->withSession(['permissions' => [ChartAccessRecord::class => [0 => [[
                'model'       => ChartAccessRecord::class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'read' => true],
            ]]]], 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->actingAs($this->user);

        $this->postJson(route('charts.getData', $chart))->assertForbidden();

        $chart->update(['is_shared_all' => true]);
        $this->postJson(route('charts.getData', $chart))->assertOk();
    }

    public function test_data_validates_config_input(): void {
        $chart = $this->chart(ChartAccessRecord::class);

        $post = fn (array $config) => $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart), ['config' => $config]);

        $post(['heatmap_year' => 'abc'])->assertJsonValidationErrors(['config.heatmap_year']);
        $post(['dateRange' => ['from' => 'x', 'to' => '2026-01-01']])->assertJsonValidationErrors(['config.dateRange.from']);
        $post(['locale' => 'id!'])->assertJsonValidationErrors(['config.locale']);
        $post(['heatmap_year' => 2026])->assertOk();
        $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart), ['filters' => 'x'])->assertJsonValidationErrors(['filters']);
    }

    public function test_data_ignores_filter_on_hidden_columns(): void {
        ChartAccessRecord::create(['category' => 'A', 'secret' => 'a']);
        ChartAccessRecord::create(['category' => 'B', 'secret' => 'b']);
        $chart  = $this->chart(ChartAccessRecord::class);
        $filter = ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'secret', 'o' => '=', 'v' => 'a']]]]];

        $response = $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart), $filter);

        $this->assertEqualsCanonicalizing(['A', 'B'], $response->json('labels'));
    }

    public function test_stored_columns_outside_model_never_reach_sql(): void {
        ChartAccessRecord::create(['category' => 'A', 'amount' => 3]);
        $payload = 'category_not_a_column_marker';
        $charts  = [
            $this->chart(ChartAccessRecord::class, ['group_by_based_on' => $payload]),
            $this->chart(ChartAccessRecord::class, ['group_by_type' => 'sum', 'aggregate_function_based_on' => $payload]),
            $this->chart(ChartAccessRecord::class, ['chart_source_type' => 'count', 'based_on' => $payload, 'time_interval' => 'monthly']),
            $this->chart(ChartAccessRecord::class, ['chart_source_type' => 'sum', 'based_on' => 'created_at', 'value_based_on' => $payload, 'time_interval' => 'monthly']),
            $this->chart(ChartAccessRecord::class, ['chart_source_type' => 'count', 'visual_type' => 'heatmap', 'based_on' => $payload]),
        ];

        $queries = $this->recordQueries(function () use ($charts) {
            foreach ($charts as $chart) {
                $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart))->assertOk();
            }
        });

        $this->assertEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, '_not_a_column_marker')));
    }

    public function test_valid_group_by_columns_are_quoted(): void {
        ChartAccessRecord::create(['category' => 'A', 'amount' => 3]);
        $chart = $this->chart(ChartAccessRecord::class, ['group_by_type' => 'sum', 'aggregate_function_based_on' => 'amount']);

        $queries = $this->recordQueries(function () use ($chart) {
            $response = $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart));
            $this->assertEquals([3], $response->json('datasets.0.values'));
        });

        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, 'SUM("amount")') && str_contains($sql, '"category" as group_key')));
    }

    // ---- Filter relasi, izin hanya data sendiri, label relasi, kolom ---------------------------

    public function test_filter_through_relation_to_unreadable_model_is_rejected_on_data_and_store(): void {
        $record = ChartAccessRecord::create(['category' => 'A']);
        ChartAccessGuardedRecord::create(['record_id' => $record->id, 'quantity' => 5]);
        $chart  = $this->chart(ChartAccessRecord::class);
        $filter = ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'guarded_items.quantity', 'o' => '=', 'v' => 5]]]]];

        $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart), $filter)->assertForbidden();
        $this->actingWith([ChartAccessRecord::class])
            ->post(route('charts.store'), $this->payload(ChartAccessRecord::class, $filter))
            ->assertJsonValidationErrors(['filters']);
        $allowed = $this->actingWith([ChartAccessRecord::class, ChartAccessGuardedRecord::class])->post(route('charts.getData', $chart), $filter);

        $this->assertSame(['A'], $allowed->json('labels'));
    }

    public function test_cache_is_separated_per_user_when_filter_reaches_another_model(): void {
        $first = ChartAccessRecord::create(['category' => 'A']);
        ChartAccessRecord::create(['category' => 'B']);
        ChartAccessGuardedRecord::create(['record_id' => $first->id, 'quantity' => 5]);
        $chart  = $this->chart(ChartAccessRecord::class);
        $other  = User::factory()->create();
        $filter = ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'guarded_items.quantity', 'o' => '=', 'v' => 5]]]]];

        $allowed = $this->actingWith([ChartAccessRecord::class, ChartAccessGuardedRecord::class])->post(route('charts.getData', $chart), $filter);
        $denied  = $this->actingWith([ChartAccessRecord::class], [], $other)->post(route('charts.getData', $chart), $filter);

        $this->assertSame(['A'], $allowed->json('labels'));
        $denied->assertForbidden();
    }

    public function test_only_creator_permission_counts_only_own_records_and_cache_is_per_user(): void {
        $other = User::factory()->create();
        ChartAccessRecord::create(['category' => 'A', 'created_by_id' => $this->user->id]);
        ChartAccessRecord::create(['category' => 'A', 'created_by_id' => $this->user->id]);
        ChartAccessRecord::create(['category' => 'B', 'created_by_id' => $other->id]);
        $chart = $this->chart(ChartAccessRecord::class, ['is_shared_all' => true]);

        $own    = $this->actingWith([], [ChartAccessRecord::class])->post(route('charts.getData', $chart));
        $theirs = $this->actingWith([], [ChartAccessRecord::class], $other)->post(route('charts.getData', $chart));

        $this->assertSame(['A'], $own->json('labels'));
        $this->assertSame(['B'], $theirs->json('labels'));
    }

    public function test_only_creator_permission_is_rejected_for_model_without_creator_column(): void {
        $chart = $this->chart(ChartAccessParent::class, ['group_by_based_on' => 'name', 'is_shared_all' => true]);

        $this->actingWith([], [ChartAccessParent::class])->post(route('charts.getData', $chart))->assertForbidden();
    }

    public function test_relation_labels_follow_full_read_permission_on_related_model(): void {
        $parent = ChartAccessParent::create(['name' => 'Induk Satu']);
        ChartAccessRecord::create(['category' => 'A', 'parent_id' => $parent->id]);
        $chart = $this->chart(ChartAccessRecord::class, ['group_by_based_on' => 'parent']);

        $withLabels = $this->actingWith([ChartAccessRecord::class, ChartAccessParent::class])->post(route('charts.getData', $chart));
        $rawIds     = $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart));
        $onlyOwn    = $this->actingWith([ChartAccessRecord::class], [ChartAccessParent::class])->post(route('charts.getData', $chart));

        $this->assertSame(['Induk Satu'], $withLabels->json('labels'));
        $this->assertSame([$parent->id], $rawIds->json('labels'));
        $this->assertSame([$parent->id], $onlyOwn->json('labels'));
    }

    public function test_hidden_columns_are_rejected_for_every_stored_column_field(): void {
        $acting = fn () => $this->actingWith([ChartAccessRecord::class]);

        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, ['group_by_based_on' => 'secret']))
            ->assertJsonValidationErrors(['group_by_based_on']);
        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, ['chart_source_type' => 'count', 'based_on' => 'secret']))
            ->assertJsonValidationErrors(['based_on']);
        $acting()->post(route('charts.store'), $this->payload(ChartAccessRecord::class, [
            'chart_source_type' => 'average', 'based_on' => 'created_at', 'value_based_on' => 'secret',
        ]))->assertJsonValidationErrors(['value_based_on']);
        $this->assertDatabaseCount('charts', 0);
    }

    public function test_heatmap_accepts_table_qualified_date_column(): void {
        $this->travelTo(now()->setDate(now()->year, 6, 15)->setTime(5, 0));
        ChartAccessRecord::create(['category' => 'A']);
        $chart = $this->chart(ChartAccessRecord::class, [
            'chart_source_type' => 'count', 'visual_type' => 'heatmap', 'based_on' => 'chart_access_records.created_at', 'group_by_based_on' => null,
        ]);

        $response = $this->actingWith([ChartAccessRecord::class])->post(route('charts.getData', $chart), ['config' => ['heatmap_year' => (int) now()->format('Y')]]);

        $response->assertOk();
        $this->assertSame(1, array_sum($response->json()));
    }

    public function test_unused_columns_are_cleared_on_save_and_switch_to_custom_clears_model_settings(): void {
        $this->actingWith([ChartAccessRecord::class])->post(route('charts.store'), $this->payload(ChartAccessRecord::class, [
            'based_on' => 'created_at', 'value_based_on' => 'amount', 'time_interval' => 'monthly',
        ]))->assertRedirect();

        $chart = Chart::query()->firstOrFail();
        $this->assertNull($chart->based_on);
        $this->assertNull($chart->value_based_on);
        $this->assertSame('category', $chart->group_by_based_on);

        app()->instance(CustomChartSourceRegistry::class, new class extends CustomChartSourceRegistry
        {
            public function isRegistered(string $key): bool {
                return $key === 'x';
            }
        });
        $this->actingWith([ChartAccessRecord::class])
            ->put(route('charts.update', $chart), ['chart_name' => 'Custom', 'chart_source_type' => 'custom', 'visual_type' => 'bar', 'method' => 'x'])
            ->assertRedirect();

        $fresh = $chart->fresh();
        $this->assertNull($fresh->model_class);
        $this->assertNull($fresh->model_id);
        $this->assertNull($fresh->group_by_based_on);
        $this->assertNull($fresh->filters);
    }

    // ---- Route per-record bawaan (hapus, komentar, tag, berkas, penerima tugas) -----------------

    public function test_legacy_record_routes_rejected_when_source_model_is_not_readable(): void {
        $chart  = $this->chart(ChartAccessGuardedRecord::class, ['is_shared_all' => true]);
        $acting = fn () => $this->actingWith([ChartAccessRecord::class]);

        $acting()->post(route('charts.addComment', $chart), ['comment' => 'catatan'])->assertForbidden();
        $acting()->post(route('charts.addTag', $chart), ['name' => 'tagx', 'isNew' => true])->assertForbidden();
        $acting()->delete(route('charts.destroy', $chart))->assertForbidden();
        $acting()->delete(route('charts.destroyMany'), ['ids' => [$chart->id]])->assertForbidden();

        $this->assertNotNull(Chart::find($chart->id));
        $this->assertSame(0, DB::table('logs')->where('loggable_id', $chart->id)->where('type', 'comment')->count());
    }

    public function test_legacy_record_routes_still_work_when_source_model_is_readable(): void {
        $chart = $this->chart(ChartAccessRecord::class);

        $this->actingWith([ChartAccessRecord::class])->post(route('charts.addComment', $chart), ['comment' => 'catatan'])->assertRedirect();
        $this->actingWith([ChartAccessRecord::class])->delete(route('charts.destroy', $chart))->assertRedirect();
        $this->assertNull(Chart::find($chart->id));
    }

    public function test_every_record_route_is_guarded_or_checks_source_itself(): void {
        $actions = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), '{chart}'))
            ->map(fn ($route) => $route->getActionMethod())
            ->unique()
            ->diff(['show', 'update', 'getValue', 'getData'])
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(array_values(array_diff(ChartController::WIDGET_RECORD_ACTIONS, ['destroyMany'])), $actions);
    }

    public function test_remaining_legacy_record_routes_rejected_when_source_model_is_not_readable(): void {
        $record = $this->chart(ChartAccessGuardedRecord::class, ['is_shared_all' => true]);
        $log    = Log::create(['user_id' => $this->user->id, 'loggable_id' => $record->id, 'loggable_type' => $record::class, 'type' => 'comment', 'activity' => 'catatan']);
        $tag    = Tag::create(['name' => 'tagx']);
        $fileId = (string) Str::ulid();
        DB::table('files')->insert(['id' => $fileId, 'name' => 'f', 'mime_type' => 'text/plain', 'created_at' => now(), 'updated_at' => now()]);
        $todo   = Todo::factory()->create(['reference_id' => $record->id, 'reference_type' => $record::class]);
        $acting = fn () => $this->actingWith([ChartAccessRecord::class]);

        $acting()->put(route('charts.editComment', [$record, $log]), ['comment' => 'ubahan'])->assertForbidden();
        $acting()->delete(route('charts.removeComment', [$record, $log]))->assertForbidden();
        $acting()->delete(route('charts.removeTag', [$record, $tag]))->assertForbidden();
        $acting()->post(route('charts.addFile', $record), ['filesId' => [$fileId]])->assertForbidden();
        $acting()->delete(route('charts.removeFile', [$record, $fileId]))->assertForbidden();
        $acting()->post(route('charts.addAssignee', $record), [])->assertForbidden();
        $acting()->delete(route('charts.removeAssignee', [$record, $todo]))->assertForbidden();

        $this->assertNotNull($log->fresh());
        $this->assertNotNull($todo->fresh());
    }
}
