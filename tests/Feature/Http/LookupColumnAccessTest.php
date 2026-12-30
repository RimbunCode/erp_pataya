<?php

namespace Tests\Feature\Http;

use App\Enums\DeskType;
use App\Models\Core\Branch;
use App\Models\Core\Chart;
use App\Models\Core\Country;
use App\Models\Core\Currency;
use App\Models\Core\Desk;
use App\Models\Core\NumberCard;
use App\Models\Core\Preference;
use App\Models\Core\SavedFilter;
use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Models\User\UserProvider;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\ChartService;
use App\Services\Core\NumberCardService;
use App\Services\Core\PermissionChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026 (K2): nama tabel/kolom dari request (`joins`, `keywords`, `order`, `translate`,
 * kolom widget) tidak boleh membaca kolom rahasia atau tabel kredensial, dan tidak boleh disambung mentah ke SQL.
 */
class LookupColumnAccessTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Country::class, Currency::class, StockEntry::class]);
        $this->withoutVite();
        DB::table('countries')->insert(['code' => 'ID', 'name' => 'Indonesia', 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  list<class-string>  $grants
     */
    private function actingWith(array $grants = []): static {
        $permissions = [];
        // Lookup Pengguna dijaga (keputusan 21 Desember 2026); yang diuji di sini pembatasan kolom sesudah izin lolos.
        foreach ([User::class, ...$grants] as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]];
        }

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @return list<string> SQL yang dijalankan selama callback
     */
    private function queriesDuring(\Closure $callback): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return \array_column(DB::getQueryLog(), 'query');
    }

    private function assertNoQueryMentions(string $needle, \Closure $callback): void {
        $hits = \array_filter($this->queriesDuring($callback), fn (string $sql) => \str_contains($sql, $needle));

        $this->assertSame([], \array_values($hits));
    }

    public function test_keywords_cannot_search_the_password_column(): void {
        $hash  = $this->user->getAuthPassword();
        $count = fn (string $needle) => $this->actingWith()
            ->postJson(route('model'), ['model' => User::class, 'keywords' => ['password'], 'search' => $needle])
            ->assertOk()->json('total');

        $this->assertSame($count('zzzzzzzzzzzz'), $count(\substr(\preg_replace('/[^A-Za-z0-9]+/', ' ', $hash), -8)));
        $this->assertNoQueryMentions('"password"', fn () => $count('abc'));
    }

    public function test_order_cannot_sort_by_the_password_column(): void {
        $this->assertNoQueryMentions('password', fn () => $this->actingWith()
            ->postJson(route('model'), ['model' => User::class, 'order' => 'password:asc'])->assertOk());
        $this->assertNoQueryMentions('password', fn () => $this->actingWith()
            ->postJson(route('model'), ['model' => User::class, 'order' => 'users.remember_token:desc'])->assertOk());
    }

    public function test_order_rejects_a_direction_that_is_not_asc_or_desc(): void {
        $this->actingWith()->postJson(route('model'), ['model' => User::class, 'order' => 'name:sideways'])->assertOk();
    }

    public function test_translate_cannot_compare_the_password_column(): void {
        $this->assertNoQueryMentions('password', fn () => $this->actingWith()->postJson(route('model'), [
            'model' => User::class, 'search' => 'abc', 'translate' => ['password' => [$this->user->getAuthPassword() => 'abc']],
        ])->assertOk());
    }

    public function test_filters_cannot_reach_hidden_columns(): void {
        $this->assertNoQueryMentions('password', fn () => $this->actingWith()->postJson(route('model'), [
            'model' => User::class, 'filters' => ['password' => ['like' => '$2y$'], 'createdBy.password' => ['like' => 'a']],
        ])->assertOk());
    }

    public function test_declared_columns_can_still_be_searched_ordered_and_translated(): void {
        $queries = $this->queriesDuring(fn () => $this->actingWith()->postJson(route('model'), [
            'model'     => Country::class, 'keywords' => ['name'], 'search' => 'Indo', 'order' => 'name:desc',
            'translate' => ['code' => ['ID' => 'indo']],
        ])->assertOk()->assertJsonPath('total', 1));

        $sql = \implode("\n", $queries);
        $this->assertStringContainsString('order by "name" desc', $sql);
        $this->assertStringContainsString('"name" like', $sql);
        $this->assertStringContainsString('"code" =', $sql);
    }

    /**
     * GAPA-501: istilah bertanda baca (`PSN/PO-0099/26`) dipecah; semua pecahannya wajib cocok, bukan salah satu.
     */
    public function test_a_full_document_number_only_finds_that_document(): void {
        $codes = \array_map(fn (int $n) => \sprintf('PSN/PO-%04d/26', $n), \range(1, 40));
        DB::table('countries')->insert(\array_map(fn (string $code, int $i) => [
            'code' => 'X' . $i, 'name' => $code, 'is_example' => false, 'created_at' => now(), 'updated_at' => now(),
        ], $codes, \array_keys($codes)));
        $find = fn (string $search) => \collect($this->actingWith()
            ->postJson(route('model'), ['model' => Country::class, 'keywords' => ['name'], 'search' => $search])
            ->assertOk()->json('data'))->pluck('name')->all();

        foreach (['0039', 'PO-0039', 'PSN/PO-0039', 'PSN/PO-0039/26', 'PO/0039', '26-0039'] as $search) {
            $this->assertSame(['PSN/PO-0039/26'], $find($search), $search);
        }
        $this->assertSame([], $find('PSN/PO-9999/26'));
    }

    public function test_search_only_uses_the_first_hundred_characters(): void {
        $long = \implode('/', \array_fill(0, 2000, 'a'));
        foreach (['model', 'model.selectData'] as $route) {
            $queries = $this->queriesDuring(fn () => $this->actingWith([Country::class])->postJson(route($route), [
                'model' => Country::class, 'keywords' => ['name'], 'search' => $long,
            ])->assertOk());

            $this->assertLessThanOrEqual(50, \max(\array_map(fn (string $sql) => \substr_count($sql, ' like '), $queries)), $route);
        }

        $name = \str_repeat('é', 100);
        DB::table('countries')->insert(['code' => 'EE', 'name' => $name, 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingWith()->postJson(route('model'), ['model' => Country::class, 'keywords' => ['name'], 'search' => $name . 'zzz'])
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_search_handles_accented_names_and_translated_labels_of_several_words(): void {
        DB::table('countries')->insert(\array_map(fn (array $row) => [...$row, 'is_example' => false, 'created_at' => now(), 'updated_at' => now()], [
            ['code' => 'C1', 'name' => 'Café-Barat'], ['code' => 'C2', 'name' => 'Caf Barat'],
        ]));
        $find = fn (array $body) => \collect($this->actingWith()
            ->postJson(route('model'), ['model' => Country::class, 'keywords' => ['name'], ...$body])
            ->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Café-Barat'], $find(['search' => 'Café-Barat']));
        $label = ['translate' => ['code' => ['C2' => 'Belum Dibayar', 'ID' => 'Sudah Dibayar']]];
        $this->assertSame(['Caf Barat'], $find(['search' => 'belum dibayar', ...$label]));
    }

    /**
     * Rahasia yang tersimpan sebagai nilai baris (`preferences`) disembunyikan global scope `Preference`; endpoint lookup
     * dan `joins` tidak boleh melewatinya.
     */
    public function test_private_preference_rows_are_never_sent(): void {
        foreach (['mail_password', 'github_token', 'payment_api_key', 'sso_secret'] as $key) {
            DB::table('preferences')->insert(['key' => $key, 'value' => \json_encode("RAHASIA-{$key}"), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        foreach ([
            ['model', ['model' => Preference::class]],
            ['model', ['model' => Preference::class, 'fields' => ['value'], 'keywords' => ['value'], 'search' => 'RAHASIA']],
            ['model', ['model' => Preference::class, 'id' => 'github_token']],
            ['model', ['model' => Preference::class, 'cacheMode' => true, 'fields' => ['value']]],
            ['model.selectData', ['model' => Preference::class, 'columns' => ['value'], 'includeAllLinkable' => true]],
            ['model.datatable', ['model' => Preference::class]],
            ['model.datatable', ['model' => Preference::class, 'id' => 'mail_password']],
        ] as [$route, $payload]) {
            $this->assertStringNotContainsString('RAHASIA-', (string) $this->actingWith()->postJson(route($route), $payload)->getContent(), $route);
        }

        $this->actingWith()->postJson(route('model'), ['model' => Country::class, 'joins' => ['preferences' => ['on' => ['preferences.key', '!=', 'countries.code']]]])
            ->assertStatus(422);
    }

    public function test_provider_tokens_are_never_sent(): void {
        $provider = UserProvider::create(['user_id' => $this->user->id, 'provider' => 'google', 'provider_id' => '1', 'token' => 'TOKEN-RAHASIA', 'refresh_token' => 'REFRESH-RAHASIA']);

        foreach ([
            ['model', ['model' => UserProvider::class, 'id' => $provider->id]],
            ['model', ['model' => UserProvider::class]],
            ['model', ['model' => User::class, 'id' => $this->user->id, 'with' => ['providers']]],
            ['model', ['model' => UserProvider::class, 'keywords' => ['token'], 'search' => 'TOKEN']],
        ] as [$route, $payload]) {
            $this->assertStringNotContainsString('RAHASIA', (string) $this->actingWith()->postJson(route($route), $payload)->getContent());
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function forbiddenJoins(): array {
        $on = fn (string $column) => ['on' => [$column, '!=', 'countries.code']];

        return [
            'users table'           => [['users' => $on('users.id')], 403],
            'user providers table'  => [['user_providers' => $on('user_providers.id')], 403],
            'sessions table'        => [['sessions' => $on('sessions.id')], 422],
            'password reset tokens' => [['password_reset_tokens' => $on('password_reset_tokens.email')], 422],
            'cache table'           => [['cache' => $on('cache.key')], 422],
            'unrelated table'       => [['units' => $on('units.id')], 422],
            'users columns'         => [['users' => ['on' => ['users.id', '!=', 'countries.code'], 'columns' => ['password as id']]], 403],
        ];
    }

    /**
     * @param  array<string, mixed>  $joins
     */
    #[DataProvider('forbiddenJoins')]
    public function test_join_is_limited_to_declared_relations(array $joins, int $status): void {
        $this->actingWith()->postJson(route('model'), ['model' => Country::class, 'joins' => $joins])->assertStatus($status);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function forbiddenJoinColumns(): array {
        $on = ['item_alternatives.item_id', '=', 'item_variants.id'];

        return [
            'selected columns'        => [['item_alternatives' => ['on' => $on, 'columns' => ['two_way']]]],
            'table alias'             => [['item_alternatives as x' => ['on' => ['x.item_id', '=', 'item_variants.id']]]],
            'unknown column'          => [['item_alternatives' => ['on' => ['item_alternatives.secret', '=', 'item_variants.id']]]],
            'column of another table' => [['item_alternatives' => ['on' => ['users.password', '=', 'item_variants.id']]]],
            'unqualified column'      => [['item_alternatives' => ['on' => ['item_id', '=', 'item_variants.id']]]],
            'unknown column in value' => [['item_alternatives' => ['on' => ['item_alternatives.item_id' => ['column' => 'users.password']]]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $joins
     */
    #[DataProvider('forbiddenJoinColumns')]
    public function test_join_conditions_are_limited_to_declared_columns(array $joins): void {
        $this->actingWith()->postJson(route('model'), ['model' => ItemVariant::class, 'joins' => $joins])->assertStatus(422);
    }

    /**
     * Operator `column` bersarang diteruskan ke `whereColumn`, jadi nilai `users.password` di daun mana pun menjadikan
     * muncul-tidaknya baris sebagai penebak hash. Array di bawah `column` ditolak seluruhnya.
     *
     * @return array<string, array{0: \Closure(string): array<string, mixed>}>
     */
    public static function nestedColumnOracles(): array {
        $compare = ['column' => ['>' => 'users.password']];

        return [
            'operator column berbentuk array'  => [fn (string $id) => ['saved_filters.id' => $id, 'saved_filters.name' => $compare]],
            'dibungkus or di tingkat operator' => [fn (string $id) => ['saved_filters.id' => $id, 'saved_filters.name' => ['or' => $compare]]],
            'dibungkus and di dalam column'    => [fn (string $id) => ['saved_filters.id' => $id, 'saved_filters.name' => ['column' => ['and' => ['<' => 'users.password']]]]],
            'dibungkus or di tingkat kondisi'  => [fn (string $id) => ['or' => ['saved_filters.id' => $id, 'saved_filters.name' => $compare]]],
            'column di dalam column'           => [fn (string $id) => ['saved_filters.name' => ['column' => ['column' => ['>=' => 'users.password']]]]],
            'daftar nilai di bawah column'     => [fn (string $id) => ['saved_filters.name' => ['column' => ['in' => ['users.password']]]]],
        ];
    }

    #[DataProvider('nestedColumnOracles')]
    public function test_join_column_operator_cannot_compare_the_password_column(\Closure $on): void {
        $filter = SavedFilter::create(['user_id' => $this->user->id, 'model' => User::class, 'name' => 'zzz', 'filter' => ['root' => ['k' => 'and', 'c' => []]]]);

        $this->assertNoQueryMentions('"users"."password"', fn () => $this->actingWith()->postJson(route('model'), [
            'model' => User::class, 'joins' => ['saved_filters' => ['on' => $on($filter->id)]],
        ])->assertStatus(422));
    }

    /** Filter, saved filter, chart, number card, dan pratinjau memakai FilterEvaluator: acuan kolom `$hidden` dibuang. */
    public function test_column_comparison_filters_cannot_reference_hidden_columns(): void {
        foreach (['password', 'remember_token', 'created_by.password', 'created_by.remember_token'] as $ref) {
            $this->assertNoQueryMentions(\str_contains($ref, 'password') ? 'password' : 'remember_token', fn () => $this->actingWith()->postJson(route('model.selectData'), [
                'model'   => User::class,
                'filters' => ['root' => ['k' => 'and', 'c' => ['a' => ['k' => 'name', 'o' => '>', 'v' => ['kind' => 'column', 'ref' => $ref]]]]],
            ])->assertOk());
        }
    }

    /**
     * Payload yang dikirim `Pages/Services/WorkOrders/Form.jsx` (item alternatif), termasuk `filters` `raw(...)`.
     */
    public function test_work_order_alternative_item_dropdown_works(): void {
        $source = ItemVariant::factory()->create();
        $direct = ItemVariant::factory()->create();
        $back   = ItemVariant::factory()->create();
        $other  = ItemVariant::factory()->create();
        foreach ([[$source->id, $direct->id, false], [$back->id, $source->id, true], [$other->id, $direct->id, false]] as [$item, $alternative, $twoWay]) {
            DB::table('item_alternatives')->insert(['id' => (string) Str::ulid(), 'item_id' => $item, 'alternative_item_id' => $alternative, 'two_way' => $twoWay, 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        $response = $this->actingWith()->postJson(route('model'), [
            'model'   => ItemVariant::class,
            'with'    => ['defaultUom', 'category'],
            'filters' => ['or' => ['raw(item_alternatives.item_id)' => $source->id, 'and' => ['raw(item_alternatives.alternative_item_id)' => $source->id, 'raw(item_alternatives.two_way)' => true]]],
            'joins'   => ['item_alternatives' => ['on' => ['or' => [
                'and[0]' => ['item_alternatives.item_id' => $source->id, 'item_alternatives.alternative_item_id' => ['column' => 'item_variants.id']],
                'and[1]' => ['item_alternatives.alternative_item_id' => $source->id, 'item_alternatives.item_id' => ['column' => 'item_variants.id'], 'item_alternatives.two_way' => true],
            ]]]],
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$direct->id, $back->id], \array_column($response->json('data'), 'id'));
    }

    public function test_quick_list_cannot_read_filter_or_sort_hidden_columns(): void {
        UserProvider::create(['user_id' => $this->user->id, 'provider' => 'google', 'provider_id' => '1', 'token' => 'TOKEN-RAHASIA']);
        $desk = Desk::factory()->create(['type' => DeskType::Custom, 'owner_id' => $this->user->id]);
        $call = fn () => $this->actingWith([UserProvider::class])->withCookie('active_desk', $desk->id)->withHeader('Accept', 'application/json')
            ->post(route('dashboard.quickList'), [
                'model'   => UserProvider::class, 'columns' => ['provider', 'token', 'refresh_token'],
                'filters' => [['token', 'like', 'zzzz']], 'sort_by' => 'token',
            ]);

        $response = $call()->assertOk();
        $this->assertSame(1, $response->json('total'));
        $this->assertStringNotContainsString('RAHASIA', (string) $response->getContent());
        $this->assertNoQueryMentions('"token"', $call);
    }

    private function previewAs(array $grants, array $payload) {
        Permission::withoutGlobalScopes()->updateOrCreate(['model' => $payload['model']], ['module' => 'Core', 'name' => 'x', 'route' => 'x', 'permissions' => ['select', 'read']]);

        // `post` (bukan `postJson`) supaya cookie `lang` ikut terkirim ke middleware halaman.
        return $this->actingWith([SavedFilter::class, ...$grants])->withHeader('Accept', 'application/json')
            ->post(route('filterTemplates.preview'), $payload);
    }

    public function test_filter_template_preview_respects_the_ledger_permission(): void {
        // SEC-5: tanpa cabang yang sah tidak ada baris sama sekali; di sini yang diuji izinnya.
        $this->user->branches()->attach(Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true])->id);
        BranchScopeCache::forget();
        $this->allowLegacyLedgerRows();
        $account = $this->makeAccount('1101', 'Kas');
        GeneralLedger::create([
            'referenceable_type' => StockEntry::class, 'referenceable_id' => (string) Str::ulid(),
            'account_id'         => $account->id, 'against_account_id' => $account->id, 'debit' => 777, 'credit' => 0, 'transaction_date' => now(),
        ]);
        $payload = ['model' => GeneralLedger::class, 'filter' => ['root' => ['k' => 'and', 'c' => []]]];

        // Sejak 10 Desember 2026 preview menolak (403) pengguna tanpa izin `select` model sasaran, bukan hanya mengosongkan hasil.
        $this->previewAs([], $payload)->assertForbidden();
        $this->assertCount(1, $this->previewAs([GeneralLedger::class], $payload)->assertOk()->json('data'));
    }

    public function test_filter_template_preview_cannot_sort_by_hidden_columns(): void {
        $this->assertNoQueryMentions('"password"', fn () => $this->previewAs([User::class], [
            'model' => User::class, 'filter' => ['root' => ['k' => 'and', 'c' => []]], 'sort' => '-password',
        ])->assertOk());
    }

    /**
     * Kolom agregat widget disimpan dari form pengguna lalu disambung ke SQL mentah.
     */
    public function test_number_card_column_cannot_inject_sql(): void {
        DB::table('currencies')->insert(['code' => 'IDR', 'name' => 'Rupiah', 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        $card = NumberCard::create([
            'label'                       => 'x', 'source_type' => 'document_type', 'model_class' => Currency::class, 'function' => 'maximum',
            'aggregate_function_based_on' => '(SELECT length(password) FROM users LIMIT 1)', 'show_percentage_stats' => true, 'stats_time_interval' => 'daily',
        ]);

        $this->assertSame(0.0, app(NumberCardService::class)->getValue($card));
    }

    public function test_chart_columns_cannot_inject_sql(): void {
        DB::table('currencies')->insert(['code' => 'IDR', 'name' => 'Rupiah', 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
        $chart = Chart::create([
            'chart_name'    => 'x', 'model_class' => Currency::class, 'chart_source_type' => 'group_by', 'group_by_based_on' => 'name',
            'group_by_type' => 'sum', 'aggregate_function_based_on' => '(SELECT length(password) FROM users LIMIT 1)', 'visual_type' => 'bar',
        ]);

        $data = app(ChartService::class)->getData($chart, [], new PermissionChecker([]), []);

        $this->assertSame([], $data['datasets']);
    }

    public function test_lookup_cannot_sort_by_a_column_it_may_not_filter_by(): void {
        $sorted = fn (array $grants) => \array_filter(
            $this->queriesDuring(fn () => $this->actingWith($grants)->postJson(route('model.selectData'), ['model' => Currency::class, 'sort' => '-symbol'])->assertOk()),
            fn (string $sql) => \str_contains($sql, '"symbol" desc'),
        );

        $this->assertSame([], $sorted([]));
        $this->assertNotSame([], $sorted([Currency::class]));
    }
}
