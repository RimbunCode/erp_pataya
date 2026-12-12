<?php

namespace Tests\Feature\Core;

use App\Http\Controllers\Core\NumberCardController;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\Core\Tag;
use App\Models\Core\Todo;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\SalesInvoice;
use App\Models\Model as AppModel;
use App\Models\User\Permission as PermissionModel;
use App\Models\User\User;
use App\Services\Core\CustomChartSource\CustomChartSourceRegistry;
use App\Services\Core\WidgetSource\FilterAccess;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use App\Traits\DataTable;
use App\Traits\GuardsGenericLookup;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WidgetAccessRecord extends AppModel {
    use DataTable, HasUlids;

    protected $table               = 'widget_access_records';
    protected $guarded             = ['id'];
    protected $hidden              = ['secret'];
    protected $casts               = ['quantity' => 'integer'];
    protected array $configColumns = ['guardedItems' => [], 'notes' => []];

    public function guardedItems(): HasMany {
        return $this->hasMany(WidgetAccessGuardedRecord::class, 'record_id');
    }

    public function notes(): HasMany {
        return $this->hasMany(WidgetAccessNoteRecord::class, 'record_id');
    }
}

/** Model biasa tanpa kolom pembuat. */
class WidgetAccessNoteRecord extends AppModel {
    use DataTable, HasUlids;

    protected $table   = 'widget_access_notes';
    protected $guarded = ['id'];
    protected $casts   = ['quantity' => 'integer'];
}

class WidgetAccessGuardedRecord extends AppModel {
    use DataTable, GuardsGenericLookup, HasUlids;

    protected $table   = 'widget_access_guarded_records';
    protected $guarded = ['id'];
    protected $casts   = ['quantity' => 'integer'];
}

/**
 * Pengerasan izin dan validasi input Number Card (SEC-18): model sumber, kolom tersimpan, filter, kunci cache.
 */
class NumberCardSourceAccessTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasTable('widget_access_records')) {
            Schema::create('widget_access_records', function ($t) {
                $t->ulid('id')->primary();
                $t->decimal('amount', 15, 2)->default(0);
                $t->integer('quantity')->default(0);
                $t->string('secret')->nullable();
                $t->string('created_by_id')->nullable();
                $t->timestamps();
            });
            Schema::create('widget_access_notes', function ($t) {
                $t->ulid('id')->primary();
                $t->string('record_id')->nullable();
                $t->integer('quantity')->default(0);
                $t->timestamps();
            });
            Schema::create('widget_access_guarded_records', function ($t) {
                $t->ulid('id')->primary();
                $t->string('record_id')->nullable();
                $t->decimal('amount', 15, 2)->default(0);
                $t->integer('quantity')->default(0);
                $t->timestamps();
            });
        }

        $this->user = User::factory()->create();
    }

    /**
     * @param  list<class-string>  $selectOn
     * @param  list<class-string>  $onlyCreatorOn
     * @return array<string,mixed>
     */
    private function permissions(array $selectOn, array $onlyCreatorOn = []): array {
        $permissions = [
            NumberCard::class => [0 => [[
                'model'       => NumberCard::class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'create' => true, 'write' => true, 'delete' => true, 'read' => true],
            ]]],
        ];
        foreach ([...$selectOn, ...$onlyCreatorOn] as $class) {
            $permissions[$class] = [0 => [[
                'model'       => $class, 'level' => 0, 'only_creator' => \in_array($class, $onlyCreatorOn, true),
                'permissions' => ['select' => true, 'read' => true],
            ]]];
        }

        return $permissions;
    }

    /**
     * @param  list<class-string>  $selectOn
     * @param  list<class-string>  $onlyCreatorOn
     */
    private function actingWith(array $selectOn = [], array $onlyCreatorOn = [], ?User $user = null): static {
        return $this
            ->withSession(['permissions' => $this->permissions($selectOn, $onlyCreatorOn), 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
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
            'label' => 'Card', 'source_type' => 'document_type', 'function' => 'count',
            'model' => ['id' => $this->permissionRow($class)->id, 'model' => $class],
            ...$extra,
        ];
    }

    private function card(string $class, array $attributes = []): NumberCard {
        return NumberCard::create(['label' => 'Card', 'model_class' => $class, 'function' => 'count', 'source_type' => 'document_type', ...$attributes]);
    }

    // ---- Simpan kartu: model sumber ------------------------------------------------------------

    public function test_store_rejected_when_user_cannot_read_source_model(): void {
        $this->actingWith([])->post(route('numberCards.store'), $this->payload(WidgetAccessRecord::class))->assertForbidden();

        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_store_rejected_for_guarded_source_model_without_permission(): void {
        $payload = $this->payload(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertForbidden();

        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_store_rejected_for_ledger_model_without_permission(): void {
        $payload = $this->payload(GeneralLedger::class, ['is_shared_all' => true]);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertForbidden();

        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_store_accepts_guarded_source_model_with_permission(): void {
        $this->actingWith([WidgetAccessGuardedRecord::class])
            ->post(route('numberCards.store'), $this->payload(WidgetAccessGuardedRecord::class))
            ->assertRedirect();

        $this->assertDatabaseHas('number_cards', ['model_class' => WidgetAccessGuardedRecord::class]);
    }

    public function test_store_rejected_when_class_does_not_match_permission_row(): void {
        $payload                   = $this->payload(WidgetAccessRecord::class);
        $payload['model']['model'] = GeneralLedger::class;

        $this->actingWith([WidgetAccessRecord::class, GeneralLedger::class])
            ->post(route('numberCards.store'), $payload)
            ->assertJsonValidationErrors(['model.model']);

        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_store_rejected_when_class_is_not_a_model(): void {
        $payload                   = $this->payload(WidgetAccessRecord::class);
        $payload['model']['model'] = \stdClass::class;

        $this->actingWith([WidgetAccessRecord::class])
            ->post(route('numberCards.store'), $payload)
            ->assertJsonValidationErrors(['model.model']);
    }

    public function test_store_keeps_class_name_from_permission_row(): void {
        $payload                   = $this->payload(WidgetAccessRecord::class);
        $payload['model']['model'] = strtolower(WidgetAccessRecord::class);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertRedirect();

        $this->assertDatabaseHas('number_cards', ['model_class' => WidgetAccessRecord::class]);
    }

    // ---- Simpan kartu: kolom dan filter --------------------------------------------------------

    public function test_store_rejects_aggregate_column_outside_model_columns(): void {
        $payload = $this->payload(WidgetAccessRecord::class, [
            'function' => 'sum', 'aggregate_function_based_on' => 'amount_not_a_column_marker',
        ]);

        $this->actingWith([WidgetAccessRecord::class])
            ->post(route('numberCards.store'), $payload)
            ->assertJsonValidationErrors(['aggregate_function_based_on']);

        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_store_rejects_hidden_column_as_aggregate_column(): void {
        $payload = $this->payload(WidgetAccessRecord::class, ['function' => 'maximum', 'aggregate_function_based_on' => 'secret']);

        $this->actingWith([WidgetAccessRecord::class])
            ->post(route('numberCards.store'), $payload)
            ->assertJsonValidationErrors(['aggregate_function_based_on']);
    }

    public function test_store_accepts_model_column_as_aggregate_column(): void {
        $payload = $this->payload(WidgetAccessRecord::class, ['function' => 'sum', 'aggregate_function_based_on' => 'amount']);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertRedirect();

        $this->assertDatabaseHas('number_cards', ['function' => 'sum', 'aggregate_function_based_on' => 'amount']);
    }

    public function test_store_rejects_filters_reaching_unreadable_restricted_model(): void {
        $payload = $this->payload(WidgetAccessRecord::class, ['filters' => ['root' => ['k' => 'and', 'c' => [
            'a' => ['k' => 'guarded_items.quantity', 'o' => '=', 'v' => 5],
        ]]]]);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertJsonValidationErrors(['filters']);
        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_store_drops_filter_items_outside_model_columns(): void {
        $payload = $this->payload(WidgetAccessRecord::class, ['filters' => ['root' => ['k' => 'and', 'c' => [
            'a' => ['k' => 'secret', 'o' => '=', 'v' => 'x'],
            'b' => ['k' => 'nope', 'o' => '=', 'v' => 'x'],
            'c' => ['k' => 'quantity', 'o' => '>', 'v' => 5],
        ]]]]);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertRedirect();

        $stored = NumberCard::query()->firstOrFail()->filters;
        $this->assertSame(['c'], array_keys($stored['root']['c']));
    }

    // ---- Ubah kartu ----------------------------------------------------------------------------

    public function test_update_rejected_when_new_source_model_is_not_readable(): void {
        $card = $this->card(WidgetAccessRecord::class);

        $this->actingWith([WidgetAccessRecord::class])
            ->put(route('numberCards.update', $card), $this->payload(WidgetAccessGuardedRecord::class))
            ->assertForbidden();

        $this->assertSame(WidgetAccessRecord::class, $card->fresh()->model_class);
    }

    public function test_update_and_show_rejected_when_current_source_model_is_not_readable(): void {
        $card = $this->card(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);

        $this->actingWith([WidgetAccessRecord::class])
            ->put(route('numberCards.update', $card), $this->payload(WidgetAccessRecord::class))
            ->assertForbidden();
        $this->actingWith([WidgetAccessRecord::class])->get(route('numberCards.show', $card))->assertForbidden();
    }

    // ---- Menghitung nilai ----------------------------------------------------------------------

    public function test_value_rejected_for_shared_card_on_guarded_model_without_permission(): void {
        WidgetAccessGuardedRecord::create(['amount' => 1]);
        $card = $this->card(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card))->assertForbidden();
    }

    public function test_value_rejected_for_shared_card_on_plain_model_without_permission(): void {
        WidgetAccessRecord::create(['amount' => 1]);
        $card = $this->card(WidgetAccessRecord::class, ['is_shared_all' => true]);

        $this->actingWith([])->post(route('numberCards.getValue', $card))->assertForbidden();
    }

    public function test_value_for_guarded_model_with_permission(): void {
        WidgetAccessGuardedRecord::create(['amount' => 1]);
        WidgetAccessGuardedRecord::create(['amount' => 2]);
        $card = $this->card(WidgetAccessGuardedRecord::class);

        $response = $this->actingWith([WidgetAccessGuardedRecord::class])->post(route('numberCards.getValue', $card));

        $response->assertOk();
        $this->assertSame(2.0, (float) $response->json('value'));
    }

    public function test_value_rejected_for_ledger_model_without_permission_and_allowed_with_it(): void {
        $card = $this->card(GeneralLedger::class, ['is_shared_all' => true]);

        $this->actingWith([])->post(route('numberCards.getValue', $card))->assertForbidden();
        $this->actingWith([GeneralLedger::class])->post(route('numberCards.getValue', $card))->assertOk();
    }

    public function test_value_for_financial_model_needs_full_select(): void {
        $card = $this->card(SalesInvoice::class, ['is_shared_all' => true]);

        $this->actingWith([], [SalesInvoice::class])->post(route('numberCards.getValue', $card))->assertForbidden();
        $this->actingWith([SalesInvoice::class])->post(route('numberCards.getValue', $card))->assertOk();
    }

    public function test_value_rejects_filters_that_are_not_an_array(): void {
        $card = $this->card(WidgetAccessRecord::class);

        $this->actingWith([WidgetAccessRecord::class])
            ->post(route('numberCards.getValue', $card), ['filters' => 'x'])
            ->assertJsonValidationErrors(['filters']);
    }

    public function test_value_ignores_filter_on_hidden_or_unknown_columns(): void {
        WidgetAccessRecord::create(['quantity' => 10, 'secret' => 'a']);
        WidgetAccessRecord::create(['quantity' => 20, 'secret' => 'b']);
        $card = $this->card(WidgetAccessRecord::class);

        $filter = fn (string $key, mixed $value) => ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => $key, 'o' => '=', 'v' => $value]]]]];
        $value  = fn (array $body) => (float) $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card), $body)->json('value');

        $this->assertSame(2.0, $value($filter('secret', 'a')));
        $this->assertSame(2.0, $value($filter('missing_column', 'a')));
        $this->assertSame(1.0, $value($filter('quantity', 10)));
    }

    public function test_value_filter_through_relation_needs_permission_on_related_model(): void {
        $first = WidgetAccessRecord::create(['amount' => 1]);
        WidgetAccessRecord::create(['amount' => 2]);
        WidgetAccessGuardedRecord::create(['record_id' => $first->id, 'quantity' => 5]);
        $card   = $this->card(WidgetAccessRecord::class);
        $filter = ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'guarded_items.quantity', 'o' => '=', 'v' => 5]]]]];

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card), $filter)->assertForbidden();
        $withAccess = $this->actingWith([WidgetAccessRecord::class, WidgetAccessGuardedRecord::class])->post(route('numberCards.getValue', $card), $filter);

        $this->assertSame(1.0, (float) $withAccess->json('value'));
    }

    public function test_stored_column_outside_model_never_reaches_sql(): void {
        WidgetAccessRecord::create(['amount' => 10]);
        $payload = 'amount_not_a_column_marker';
        $card    = $this->card(WidgetAccessRecord::class, [
            'function' => 'sum', 'aggregate_function_based_on' => $payload, 'show_percentage_stats' => true, 'stats_time_interval' => 'daily',
        ]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $response = $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card));

        $response->assertOk();
        $this->assertSame(0.0, (float) $response->json('value'));
        $this->assertEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, '_not_a_column_marker')));
    }

    public function test_valid_column_is_quoted_in_percentage_expression(): void {
        WidgetAccessRecord::create(['amount' => 10]);
        $card = $this->card(WidgetAccessRecord::class, [
            'function' => 'sum', 'aggregate_function_based_on' => 'amount', 'show_percentage_stats' => true, 'stats_time_interval' => 'daily',
        ]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card))->assertOk();

        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, 'SUM(CASE WHEN 1=1 THEN "amount" END)')));
    }

    // ---- Filter lewat relasi ke model biasa dan izin hanya data sendiri ------------------------

    public function test_filter_through_relation_needs_full_read_permission_on_plain_related_model(): void {
        $first = WidgetAccessRecord::create(['quantity' => 1]);
        WidgetAccessRecord::create(['quantity' => 2]);
        WidgetAccessNoteRecord::create(['record_id' => $first->id, 'quantity' => 5]);
        $card   = $this->card(WidgetAccessRecord::class);
        $filter = ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'notes.quantity', 'o' => '=', 'v' => 5]]]]];

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card), $filter)->assertForbidden();
        $this->actingWith([WidgetAccessRecord::class], [WidgetAccessNoteRecord::class])->post(route('numberCards.getValue', $card), $filter)->assertForbidden();
        $allowed = $this->actingWith([WidgetAccessRecord::class, WidgetAccessNoteRecord::class])->post(route('numberCards.getValue', $card), $filter);

        $this->assertSame(1.0, (float) $allowed->json('value'));
    }

    public function test_store_rejects_filter_through_relation_to_unreadable_plain_model(): void {
        $payload = $this->payload(WidgetAccessRecord::class, ['filters' => ['root' => ['k' => 'and', 'c' => [
            'a' => ['k' => 'notes.quantity', 'o' => '=', 'v' => 5],
        ]]]]);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.store'), $payload)->assertJsonValidationErrors(['filters']);
        $this->assertDatabaseCount('number_cards', 0);
    }

    public function test_only_creator_permission_counts_only_own_records_and_cache_is_per_user(): void {
        $other = User::factory()->create();
        WidgetAccessRecord::create(['created_by_id' => $this->user->id, 'amount' => 1]);
        WidgetAccessRecord::create(['created_by_id' => $this->user->id, 'amount' => 2]);
        WidgetAccessRecord::create(['created_by_id' => $other->id, 'amount' => 4]);
        $card = $this->card(WidgetAccessRecord::class, ['function' => 'sum', 'aggregate_function_based_on' => 'amount', 'is_shared_all' => true]);

        $own    = $this->actingWith([], [WidgetAccessRecord::class])->post(route('numberCards.getValue', $card));
        $theirs = $this->actingWith([], [WidgetAccessRecord::class], $other)->post(route('numberCards.getValue', $card));
        $full   = $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.getValue', $card));

        $this->assertSame(3.0, (float) $own->json('value'));
        $this->assertSame(4.0, (float) $theirs->json('value'));
        $this->assertSame(7.0, (float) $full->json('value'));
    }

    public function test_only_creator_permission_is_rejected_for_model_without_creator_column(): void {
        $card = $this->card(WidgetAccessNoteRecord::class, ['is_shared_all' => true]);

        $this->actingWith([], [WidgetAccessNoteRecord::class])->post(route('numberCards.getValue', $card))->assertForbidden();
        $this->actingWith([], [WidgetAccessNoteRecord::class])
            ->post(route('numberCards.store'), $this->payload(WidgetAccessNoteRecord::class))
            ->assertForbidden();
    }

    public function test_only_creator_permission_is_rejected_for_every_restricted_model(): void {
        WidgetAccessGuardedRecord::create(['amount' => 5]);
        WidgetAccessGuardedRecord::create(['amount' => 6]);
        $card = $this->card(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);

        // Model terjaga tidak punya batas data buatan pengguna: izin `only_creator` tidak boleh menghitung semua baris.
        $this->actingWith([], [WidgetAccessGuardedRecord::class])->post(route('numberCards.getValue', $card))->assertForbidden();
        $this->actingWith([], [WidgetAccessGuardedRecord::class])
            ->post(route('numberCards.store'), $this->payload(WidgetAccessGuardedRecord::class))
            ->assertForbidden();
        $this->actingWith([WidgetAccessGuardedRecord::class])->post(route('numberCards.getValue', $card))->assertOk();

        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->user);
        $session = app('session.store');
        $session->put('permissions', $this->permissions([], [WidgetAccessGuardedRecord::class]));
        $request->setLaravelSession($session);

        $this->assertFalse(WidgetSourceAccess::canRead($request, WidgetAccessGuardedRecord::class));
        $this->assertFalse(WidgetSourceAccess::canUse($request, WidgetAccessGuardedRecord::class));
        $this->assertFalse(WidgetSourceAccess::canReadFully($request, WidgetAccessGuardedRecord::class));
        $this->assertNull(WidgetSourceAccess::creatorScope($request, WidgetAccessGuardedRecord::class));
    }

    public function test_only_creator_permission_with_relation_filter_is_rejected(): void {
        $card   = $this->card(WidgetAccessRecord::class);
        $filter = ['filters' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'notes.quantity', 'o' => '=', 'v' => 5]]]]];

        $this->actingWith([WidgetAccessNoteRecord::class], [WidgetAccessRecord::class])->post(route('numberCards.getValue', $card), $filter)->assertOk();
        $this->actingWith([], [WidgetAccessRecord::class, WidgetAccessNoteRecord::class])->post(route('numberCards.getValue', $card), $filter)->assertForbidden();
    }

    public function test_hidden_columns_are_rejected_for_every_stored_column_field(): void {
        $acting = fn () => $this->actingWith([WidgetAccessRecord::class]);

        foreach (['sum', 'average', 'minimum', 'maximum'] as $function) {
            $acting()->post(route('numberCards.store'), $this->payload(WidgetAccessRecord::class, ['function' => $function, 'aggregate_function_based_on' => 'secret']))
                ->assertJsonValidationErrors(['aggregate_function_based_on']);
        }
        $this->assertDatabaseCount('number_cards', 0);
    }

    // ---- Daftar kartu dan ganti sumber ---------------------------------------------------------

    public function test_switching_to_custom_source_clears_model_settings(): void {
        $card = $this->card(WidgetAccessRecord::class, [
            'function' => 'sum', 'aggregate_function_based_on' => 'amount', 'filters' => ['root' => ['k' => 'and', 'c' => []]],
            'model_id' => $this->permissionRow(WidgetAccessRecord::class)->id,
        ]);

        $this->actingWith([WidgetAccessRecord::class])
            ->put(route('numberCards.update', $card), ['label' => 'Custom', 'source_type' => 'custom', 'method' => 'x'])
            ->assertJsonValidationErrors(['method']);

        app()->instance(CustomChartSourceRegistry::class, new class extends CustomChartSourceRegistry
        {
            public function isRegistered(string $key): bool {
                return $key === 'x';
            }
        });
        $this->actingWith([WidgetAccessRecord::class])
            ->put(route('numberCards.update', $card), ['label' => 'Custom', 'source_type' => 'custom', 'method' => 'x'])
            ->assertRedirect();

        $fresh = $card->fresh();
        $this->assertNull($fresh->model_class);
        $this->assertNull($fresh->model_id);
        $this->assertNull($fresh->aggregate_function_based_on);
        $this->assertNull($fresh->filters);
    }

    // ---- Daftar kartu dan kunci cache ----------------------------------------------------------

    public function test_list_hides_cards_on_unreadable_source_models(): void {
        $hidden = $this->card(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);
        $shown  = $this->card(WidgetAccessRecord::class, ['is_shared_all' => true]);
        $custom = NumberCard::create(['label' => 'Custom', 'source_type' => 'custom', 'is_shared_all' => true]);

        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->user);
        $session = app('session.store');
        $session->put('permissions', $this->permissions([WidgetAccessRecord::class]));
        $request->setLaravelSession($session);

        $method     = new \ReflectionMethod(NumberCardController::class, 'scopeVisible');
        $controller = (new \ReflectionClass(NumberCardController::class))->newInstanceWithoutConstructor();
        $visible    = $method->invoke($controller, NumberCard::query(), $request)->pluck('id');

        $this->assertTrue($visible->contains($shown->id));
        $this->assertTrue($visible->contains($custom->id));
        $this->assertFalse($visible->contains($hidden->id));
    }

    public function test_cache_scope_is_per_user_for_restricted_models_and_shared_otherwise(): void {
        $other = User::factory()->create();
        $make  = function (User $user): Request {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $user);

            return $request;
        };

        $this->assertSame('', WidgetSourceAccess::cacheScope($make($this->user), WidgetAccessRecord::class, false));
        $this->assertNotSame('', WidgetSourceAccess::cacheScope($make($this->user), WidgetAccessRecord::class, true));
        $this->assertNotSame(
            WidgetSourceAccess::cacheScope($make($this->user), GeneralLedger::class, false),
            WidgetSourceAccess::cacheScope($make($other), GeneralLedger::class, false),
        );
        $this->assertNotSame(
            WidgetSourceAccess::cacheScope($make($this->user), WidgetAccessGuardedRecord::class, false),
            WidgetSourceAccess::cacheScope($make($other), WidgetAccessGuardedRecord::class, false),
        );
    }

    public function test_filter_access_marks_relation_filters_and_drops_unknown_keys(): void {
        $tree = ['root' => ['k' => 'and', 'c' => [
            'a' => ['k' => 'quantity', 'o' => '>', 'v' => 1],
            'b' => ['k' => 'guarded_items.quantity', 'o' => '=', 'v' => 5],
            'c' => ['k' => 'secret', 'o' => '=', 'v' => 'x'],
            'd' => ['k' => 'quantity', 'o' => '=', 'v' => ['kind' => 'column', 'ref' => 'secret']],
        ]]];

        $result = FilterAccess::sanitize(WidgetAccessRecord::class, $tree, null);

        $this->assertTrue($result['relational']);
        $this->assertFalse($result['denied']);
        $this->assertSame(['a', 'b'], array_keys($result['tree']['root']['c']));
    }

    public function test_source_class_must_be_a_concrete_model(): void {
        $this->assertNull(WidgetSourceAccess::canonical(\stdClass::class));
        $this->assertNull(WidgetSourceAccess::canonical('Not\\A\\Class'));
        $this->assertNull(WidgetSourceAccess::canonical(null));
        $this->assertSame(WidgetAccessRecord::class, WidgetSourceAccess::canonical(strtolower(WidgetAccessRecord::class)));
    }

    // ---- Route per-record bawaan (hapus, komentar, tag, berkas, penerima tugas) -----------------

    public function test_legacy_record_routes_rejected_when_source_model_is_not_readable(): void {
        $card   = $this->card(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);
        $acting = fn () => $this->actingWith([WidgetAccessRecord::class]);

        $acting()->post(route('numberCards.addComment', $card), ['comment' => 'catatan'])->assertForbidden();
        $acting()->post(route('numberCards.addTag', $card), ['name' => 'tagx', 'isNew' => true])->assertForbidden();
        $acting()->delete(route('numberCards.destroy', $card))->assertForbidden();
        $acting()->delete(route('numberCards.destroyMany'), ['ids' => [$card->id]])->assertForbidden();

        $this->assertNotNull(NumberCard::find($card->id));
        $this->assertSame(0, DB::table('logs')->where('loggable_id', $card->id)->where('type', 'comment')->count());
    }

    public function test_legacy_record_routes_still_work_when_source_model_is_readable(): void {
        $card  = $this->card(WidgetAccessRecord::class);
        $other = $this->card(WidgetAccessRecord::class);

        $this->actingWith([WidgetAccessRecord::class])->post(route('numberCards.addComment', $card), ['comment' => 'catatan'])->assertRedirect();
        $this->actingWith([WidgetAccessRecord::class])->delete(route('numberCards.destroy', $card))->assertRedirect();
        $this->assertNull(NumberCard::find($card->id));
        $this->actingWith([WidgetAccessRecord::class])->delete(route('numberCards.destroyMany'), ['ids' => [$other->id]])->assertRedirect();
        $this->assertNull(NumberCard::find($other->id));
    }

    public function test_bulk_destroy_rejected_when_any_card_source_is_not_readable(): void {
        $readable = $this->card(WidgetAccessRecord::class);
        $denied   = $this->card(WidgetAccessGuardedRecord::class);

        $this->actingWith([WidgetAccessRecord::class])
            ->delete(route('numberCards.destroyMany'), ['ids' => [$readable->id, $denied->id]])
            ->assertForbidden();

        $this->assertNotNull(NumberCard::find($readable->id));
        $this->assertNotNull(NumberCard::find($denied->id));
    }

    public function test_every_record_route_is_guarded_or_checks_source_itself(): void {
        $actions = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), '{numberCard}'))
            ->map(fn ($route) => $route->getActionMethod())
            ->unique()
            ->diff(['show', 'update', 'getValue', 'getData'])
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(array_values(array_diff(NumberCardController::WIDGET_RECORD_ACTIONS, ['destroyMany'])), $actions);
    }

    public function test_remaining_legacy_record_routes_rejected_when_source_model_is_not_readable(): void {
        $record = $this->card(WidgetAccessGuardedRecord::class, ['is_shared_all' => true]);
        $log    = Log::create(['user_id' => $this->user->id, 'loggable_id' => $record->id, 'loggable_type' => $record::class, 'type' => 'comment', 'activity' => 'catatan']);
        $tag    = Tag::create(['name' => 'tagx']);
        $fileId = (string) Str::ulid();
        DB::table('files')->insert(['id' => $fileId, 'name' => 'f', 'mime_type' => 'text/plain', 'created_at' => now(), 'updated_at' => now()]);
        $todo   = Todo::factory()->create(['reference_id' => $record->id, 'reference_type' => $record::class]);
        $acting = fn () => $this->actingWith([WidgetAccessRecord::class]);

        $acting()->put(route('numberCards.editComment', [$record, $log]), ['comment' => 'ubahan'])->assertForbidden();
        $acting()->delete(route('numberCards.removeComment', [$record, $log]))->assertForbidden();
        $acting()->delete(route('numberCards.removeTag', [$record, $tag]))->assertForbidden();
        $acting()->post(route('numberCards.addFile', $record), ['filesId' => [$fileId]])->assertForbidden();
        $acting()->delete(route('numberCards.removeFile', [$record, $fileId]))->assertForbidden();
        $acting()->post(route('numberCards.addAssignee', $record), [])->assertForbidden();
        $acting()->delete(route('numberCards.removeAssignee', [$record, $todo]))->assertForbidden();

        $this->assertNotNull($log->fresh());
        $this->assertNotNull($todo->fresh());
    }
}
