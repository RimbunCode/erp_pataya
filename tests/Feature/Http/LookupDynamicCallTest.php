<?php

namespace Tests\Feature\Http;

use App\Models\Core\Country;
use App\Models\Core\Currency;
use App\Models\Core\EmailTemplate;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\EmailTemplate\EmailTemplateRenderService;
use App\Services\Core\PrintTemplate\ExampleDataService;
use App\Services\Core\PrintTemplate\RelationTrackerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026 (K1): nama dari request tidak boleh dipanggil bebas pada model atau query builder.
 * Korban uji: tabel `countries`/`currencies` (truncate, save) dan baris `permissions` milik Currency yang hanya muncul
 * bila `initPermissions()` ikut terpanggil.
 */
class LookupDynamicCallTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Country::class]);
        $this->withoutVite();
        DB::table('countries')->insert(['code' => 'ID', 'name' => 'Indonesia', 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function noPermission(array $grants = []): static {
        $permissions = [];
        foreach ($grants as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]];
        }

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    private function assertNothingWasExecuted(): void {
        $this->assertSame(1, DB::table('countries')->count(), 'countries berubah');
        $this->assertFalse(Permission::withoutGlobalScopes()->where('model', Currency::class)->exists(), 'initPermissions terpanggil');
        $this->assertSame(0, DB::table('currencies')->count(), 'currencies berubah');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function methodNames(): array {
        return [
            'truncate'          => ['Country', 'truncate'],
            'delete'            => ['Country', 'delete'],
            'init permissions'  => ['Currency', 'initPermissions'],
            'save'              => ['Currency', 'save'],
            'method with query' => ['Country', 'newQuery'],
        ];
    }

    #[DataProvider('methodNames')]
    public function test_columns_select_never_runs_a_method(string $model, string $method): void {
        $this->noPermission()->get("/model/App/Models/Core/{$model}?select={$method}")->assertStatus(422);

        $this->assertNothingWasExecuted();
    }

    #[DataProvider('methodNames')]
    public function test_select_data_select_never_runs_a_method(string $model, string $method): void {
        $this->noPermission()->postJson(route('model.selectData'), ['model' => "App\\Models\\Core\\{$model}", 'select' => $method])->assertStatus(422);

        $this->assertNothingWasExecuted();
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function withPayloads(): array {
        $names = ['truncate', 'initPermissions', 'save'];

        return [
            'dropdown list truncate'       => ['model', ['model' => Country::class, 'with' => ['truncate']]],
            'dropdown id truncate'         => ['model', ['model' => Country::class, 'id' => 'ID', 'with' => ['truncate']]],
            'dropdown cache mode truncate' => ['model', ['model' => Country::class, 'cacheMode' => true, 'with' => ['truncate']]],
            'dropdown list init'           => ['model', ['model' => Currency::class, 'with' => $names]],
            'dropdown cache mode init'     => ['model', ['model' => Currency::class, 'cacheMode' => true, 'with' => $names]],
            'dropdown id callable value'   => ['model', ['model' => Country::class, 'id' => 'ID', 'with' => ['cities' => Currency::class . '::initPermissions']]],
            'dropdown nested name'         => ['model', ['model' => Country::class, 'id' => 'ID', 'with' => ['createdBy.truncate']]],
            'select data'                  => ['model.selectData', ['model' => Country::class, 'with' => ['truncate']]],
            'select data init'             => ['model.selectData', ['model' => Currency::class, 'with' => $names]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('withPayloads')]
    public function test_with_never_runs_a_method(string $route, array $payload): void {
        $this->noPermission()->postJson(route($route), $payload)->assertOk();

        $this->assertNothingWasExecuted();
    }

    public function test_listing_page_with_query_never_runs_a_method(): void {
        $this->noPermission([Country::class])
            ->get(route('countries.index', ['with' => ['truncate']]))
            ->assertOk();

        $this->assertNothingWasExecuted();
    }

    public function test_column_cookie_never_runs_a_method(): void {
        $this->noPermission([Country::class])
            ->withUnencryptedCookie('datatable_columns_countries', \json_encode(['truncate' => 1, 'truncate.x' => 1, 'initPermissions' => 1]))
            ->get(route('countries.index'))
            ->assertOk();

        $this->assertNothingWasExecuted();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function modelEndpoints(): array {
        return ['dropdown' => ['model'], 'select data' => ['model.selectData'], 'datatable' => ['model.datatable']];
    }

    #[DataProvider('modelEndpoints')]
    public function test_class_from_the_request_must_be_a_model(string $route): void {
        $this->noPermission()->postJson(route($route), ['model' => DB::class])->assertStatus(422);
        $this->noPermission()->postJson(route($route), ['model' => ['x']])->assertStatus(422);
    }

    public function test_columns_endpoint_rejects_a_class_that_is_not_a_model(): void {
        $this->noPermission()->get('/model/Illuminate/Support/Facades/DB')->assertStatus(422);
        $this->noPermission()->get('/model/App/Services/Core/PermissionChecker?select=forUser')->assertStatus(422);
    }

    public function test_columns_endpoint_still_follows_a_declared_relation(): void {
        $this->noPermission()->get('/model/App/Models/Purchase/PurchaseRequest?select=items')
            ->assertOk()
            ->assertJsonPath('model', 'App\\Models\\Purchase\\PurchaseRequestItem');
        $this->noPermission()->get('/model/App%5CModels%5CCore%5CCountry')->assertOk()->assertJsonPath('model', Country::class);
        $this->noPermission()->get('/model/App/Models/Core/Country')->assertOk()->assertJsonPath('model', Country::class);
    }

    public function test_select_data_still_follows_a_declared_relation(): void {
        $this->noPermission()->postJson(route('model.selectData'), ['model' => ItemVariant::class, 'select' => 'item'])
            ->assertOk()
            ->assertJsonPath('model', Item::class);
    }

    /**
     * Template cetak/email ditulis pengguna; nama di dalamnya tidak boleh dipanggil sembarangan pada model.
     */
    public function test_print_template_relations_never_run_a_method(): void {
        $tracker = app(RelationTrackerService::class);

        $this->assertSame([], $tracker->validateRelations(Currency::class, ['initPermissions', 'save', 'delete', 'truncate']));
        $this->assertNothingWasExecuted();

        app(ExampleDataService::class)->getExampleDataWithRelations(Currency::class, ['initPermissions', 'save']);
        $this->assertFalse(Permission::withoutGlobalScopes()->where('model', Currency::class)->exists());
    }

    public function test_email_template_tokens_never_run_a_method(): void {
        $currency = new Currency;
        $template = EmailTemplate::factory()->make([
            'model'     => Currency::class,
            'subject'   => 'A {{ $doc->initPermissions }}',
            'body_html' => '<p>{{ $doc->save->x }} {{ $doc->restore }}</p>',
        ]);

        app(EmailTemplateRenderService::class)->render($template, $currency);

        $this->assertNothingWasExecuted();
    }

    public function test_email_template_tokens_cannot_read_hidden_columns(): void {
        $template = EmailTemplate::factory()->make([
            'model'     => User::class,
            'subject'   => 'S',
            'body_html' => '<p>{{ $doc->name }}|{{ $doc->password }}|{{ $doc->remember_token }}</p>',
        ]);

        $body = app(EmailTemplateRenderService::class)->render($template, $this->user)['body'];

        $this->assertSame('<p>' . e($this->user->name) . '||</p>', $body);
    }

    public function test_print_template_keeps_declared_relations(): void {
        $relations = app(RelationTrackerService::class)->validateRelations(SalesOrder::class, ['customer', 'items.item', 'currency']);

        $this->assertContains('customer', $relations);
        $this->assertContains('items.item', $relations);
        $this->assertContains('currency', $relations);
    }
}
