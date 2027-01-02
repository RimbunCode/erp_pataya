<?php

namespace Tests\Feature\Core;

use App\Enums\Permission as PermissionEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Inventory\DeliveryNote;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\PermissionChecker;
use Database\Factories\Inventory\DeliveryNoteFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\InitsDependentTables;
use Tests\TestCase;

/**
 * Pembatasan rincian dan aksi dokumen per cabang di luar finance (SEC-10, keputusan pemilik produk 12 Desember 2026).
 * Penjaga rincian di `Controller` (`BranchAccess::assertDocumentAccessible`) memakai aturan listing: pengguna bukan
 * cabang utama hanya membuka dokumen dari cabang aktifnya yang milik sendiri dan tidak nonaktif, selebihnya 404;
 * pengguna cabang utama tidak dibatasi; model tanpa `HasBranch` (data induk) tidak dibatasi.
 */
class DetailBranchScopeTest extends TestCase {
    use InitsDependentTables;
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private Branch $branchC;
    private Branch $mainBranch;
    private User $limited;

    /** @var array<string, mixed> */
    private array $permissions;

    protected function setUp(): void {
        parent::setUp();
        $this->initDependentTables();

        $this->withoutMiddleware(LanguageMiddleware::class);

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, Customer::class, Supplier::class, SalesOrder::class, PurchaseOrder::class, DeliveryNote::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->branchC    = Branch::create(['name' => 'Cabang C', 'code' => 'CC']);
        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach([$this->branchA->id, $this->branchC->id]);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();

        $actions           = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true, 'submit' => true, 'cancel' => true, 'amend' => true, 'print' => true, 'export' => true, 'share' => true];
        $this->permissions = [];
        foreach ([SalesOrder::class, PurchaseOrder::class, DeliveryNote::class] as $model) {
            $this->permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }
        BranchScopeCache::forget();
    }

    /**
     * @return array<string, array{0: class-string<Model>, 1: string}>
     */
    public static function documentModels(): array {
        return [
            'sales order'    => [SalesOrder::class, 'salesOrders.email.preview'],
            'purchase order' => [PurchaseOrder::class, 'purchaseOrders.email.preview'],
            'delivery note'  => [DeliveryNote::class, 'deliveryNotes.email.preview'],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function makeIn(string $model, ?Branch $branch): Model {
        $attributes = ['branch_id' => $branch?->id];

        return match ($model) {
            SalesOrder::class    => SalesOrderFactory::new()->create($attributes),
            PurchaseOrder::class => PurchaseOrderFactory::new()->create($attributes),
            DeliveryNote::class  => DeliveryNoteFactory::new()->create($attributes),
        };
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_own_branch_document_opens_and_other_branch_is_not_found(string $model, string $route): void {
        $own   = $this->makeIn($model, $this->branchA);
        $other = $this->makeIn($model, $this->branchB);

        $this->httpAs()->getJson(route($route, $own))->assertOk();
        $this->httpAs()->getJson(route($route, $other))->assertNotFound();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_main_branch_user_opens_any_branch(string $model, string $route): void {
        $other = $this->makeIn($model, $this->branchB);
        $main  = User::factory()->create();
        $main->branches()->attach($this->mainBranch->id);

        $this->httpAs($this->mainBranch->id, $main)->getJson(route($route, $other))->assertOk();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_user_without_any_branch_is_not_found(string $model, string $route): void {
        $doc = $this->makeIn($model, $this->branchA);

        $this->httpAs($this->branchA->id, User::factory()->create())->getJson(route($route, $doc))->assertNotFound();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_disabled_own_branch_is_not_found(string $model, string $route): void {
        $doc = $this->makeIn($model, $this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();

        $this->httpAs()->getJson(route($route, $doc))->assertNotFound();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documentModels')]
    public function test_document_without_branch_is_not_found_for_limited_user(string $model, string $route): void {
        $doc = $this->makeIn($model, null);

        $this->httpAs()->getJson(route($route, $doc))->assertNotFound();
    }

    public function test_master_data_without_branch_column_is_not_restricted(): void {
        $customer = Customer::query()->create(['name' => 'Pelanggan Bersama', 'is_disabled' => false]);
        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => null]);
        Auth::login(User::factory()->create());

        $this->assertNotNull(Customer::query()->find($customer->id));
    }

    /** Sidebar "Koneksi" pada rincian data induk menyebut semua dokumen; hanya yang boleh dibuka yang bertautan. */
    public function test_connections_on_master_data_link_only_documents_the_user_can_open(): void {
        $customer = Customer::query()->create(['name' => 'Pelanggan Bersama', 'is_disabled' => false]);
        $own      = $this->makeIn(SalesOrder::class, $this->branchA);
        $other    = $this->makeIn(SalesOrder::class, $this->branchB);
        foreach ([$own, $other] as $order) {
            ModelConnection::create(['model_type' => Customer::class, 'model_id' => $customer->id, 'reference_type' => SalesOrder::class, 'reference_id' => $order->id]);
        }
        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => $this->branchA->id]);
        Auth::login($this->limited);
        $this->app->instance(PermissionChecker::class, new PermissionChecker($this->permissions));

        $customer->showDetail();
        $canOpen = Inertia::getShared('connections')()->flatMap(fn (array $group) => $group['items'])->pluck('can_open', 'reference_id')->all();

        $this->assertSame([$own->id => true, $other->id => false], [$own->id => $canOpen[$own->id], $other->id => $canOpen[$other->id]]);
    }

    public function test_actions_on_other_branch_document_answer_not_found_and_change_nothing(): void {
        $other = $this->makeIn(SalesOrder::class, $this->branchB);

        foreach ([
            ['get', 'salesOrders.show'],
            ['get', 'salesOrders.print'],
            ['put', 'salesOrders.submit'],
            ['put', 'salesOrders.cancel'],
            ['put', 'salesOrders.amend'],
            ['put', 'salesOrders.update'],
            ['delete', 'salesOrders.destroy'],
            ['post', 'salesOrders.addComment'],
            ['post', 'salesOrders.markDone'],
            ['post', 'salesOrders.reopen'],
        ] as [$verb, $route]) {
            $this->httpAs()->{$verb . 'Json'}(route($route, $other))->assertNotFound();
        }

        $this->httpAs()->deleteJson(route('salesOrders.destroyMany'), ['ids' => [$other->id]])->assertNotFound();
        $this->assertDatabaseHas('sales_orders', ['id' => $other->id, 'deleted_at' => null]);
    }

    public function test_reopening_other_branch_purchase_order_answers_not_found(): void {
        $other = $this->makeIn(PurchaseOrder::class, $this->branchB);

        $this->httpAs()->postJson(route('purchaseOrders.reopen', $other))->assertNotFound();
    }

    public function test_redeliverable_follows_delivery_note_permission_and_sales_order_read_scope(): void {
        $order  = $this->makeIn(SalesOrder::class, $this->branchA);
        $others = [$this->makeIn(SalesOrder::class, $this->branchB), $this->makeIn(SalesOrder::class, $this->branchC)];
        $all    = $this->permissions;
        // Controller di-cache per Route: tanpa flush, izin Delivery Note hanya dinilai pada permintaan pertama.
        $get = function (SalesOrder $order) {
            app('router')->getRoutes()->getByName('deliveryNotes.redeliverable')->flushController();

            return $this->httpAs()->getJson(route('deliveryNotes.redeliverable', $order));
        };

        foreach ($others as $other) {
            $get($other)->assertNotFound();
        }

        $this->permissions[DeliveryNote::class][0][0]['permissions']['create'] = false;
        $get($order)->assertOk();
        $this->permissions[DeliveryNote::class][0][0]['permissions']['write'] = false;
        $get($order)->assertForbidden();

        $this->permissions                                          = $all;
        $this->permissions[SalesOrder::class][0][0]['only_creator'] = true;
        $get($order)->assertForbidden();
        $order->forceFill(['created_by_id' => $this->limited->id])->saveQuietly();
        $get($order)->assertOk();

        unset($this->permissions[SalesOrder::class]);
        $get($order)->assertForbidden();
    }

    public function test_stale_session_branch_is_resolved_before_route_binding(): void {
        $own   = $this->makeIn(SalesOrder::class, $this->branchA);
        $other = $this->makeIn(SalesOrder::class, $this->branchB);

        // Sesi masih menyimpan cabang lama yang bukan milik pengguna: middleware memilih cabang sahnya sebelum binding.
        $fields = $this->httpAs($this->branchB->id)->getJson(route('salesOrders.email.preview', $own))->assertOk()->json('resolvedFields.*.id');
        $this->assertContains('doc.code', $fields);
        $this->assertSame([], array_intersect(['doc.keyModel', 'doc.thisModel', 'doc.route'], $fields), 'kolom internal tidak ditawarkan');
        $this->httpAs($this->branchB->id)->getJson(route('salesOrders.email.preview', $other))->assertNotFound();
    }

    public function test_get_detail_of_other_owned_branch_asks_confirmation_and_does_not_switch(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);

        $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $doc))
            ->assertStatus(409)
            ->assertJsonPath('documentBranch.name', 'Cabang C')
            ->assertJsonPath('currentBranch.name', 'Cabang A')
            ->assertJsonPath('message', 'This document is in branch Cabang C. Switch from branch Cabang A to branch Cabang C to open it?');

        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_confirmation_page_is_an_inertia_page_without_side_effects(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);

        foreach ([[], ['Purpose' => 'prefetch', 'Sec-Purpose' => 'prefetch;prerender']] as $extra) {
            $this->httpAs($this->branchA->id)
                ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '', ...$extra])
                ->get(route('salesOrders.show', $doc))
                ->assertOk()
                ->assertJsonPath('component', 'Core/BranchConfirm')
                ->assertJsonPath('props.documentBranch.id', $this->branchC->id)
                ->assertJsonPath('props.currentBranch.id', $this->branchA->id)
                ->assertJsonPath('props.redirect', route('salesOrders.show', $doc, false))
                ->assertJsonPath('props.activeBranchId', $this->branchA->id)
                ->assertJsonPath('props.auth.user.id', $this->limited->id)
                ->assertJsonPath('props.lang', 'en');
            $this->assertSame($this->branchA->id, session('currentBranch'));
        }
    }

    public function test_creating_from_a_source_in_another_owned_branch_asks_confirmation(): void {
        PurchaseReceipt::initPermissions();
        $this->permissions[PurchaseReceipt::class] = [0 => [['model' => PurchaseReceipt::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true]]]];
        $source                                    = $this->makeIn(PurchaseOrder::class, $this->branchC);

        $this->httpAs($this->branchA->id)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? ''])
            ->get('/purchaseReceipts/create/purchaseOrder/' . $source->id)
            ->assertOk()
            ->assertJsonPath('component', 'Core/BranchConfirm')
            ->assertJsonPath('props.documentBranch.id', $this->branchC->id);
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_approval_link_to_another_reachable_branch_asks_to_switch(): void {
        $order      = $this->makeIn(SalesOrder::class, $this->branchC);
        $schemeId   = (string) Str::ulid();
        $instanceId = (string) Str::ulid();
        $stamps     = ['created_at' => now(), 'updated_at' => now()];
        DB::table('approval_schemes')->insert([
            'id'    => $schemeId, 'name' => 'Skema', 'permission_id' => DB::table('permissions')->where('model', SalesOrder::class)->value('id'), 'name_model' => 'SalesOrder',
            'model' => SalesOrder::class, 'is_active' => 1, 'is_example' => 0, 'trigger_on' => 'submit', ...$stamps,
        ]);
        DB::table('approval_instances')->insert(['id' => $instanceId, 'approval_scheme_id' => $schemeId, 'document_type' => SalesOrder::class, 'document_id' => $order->id, 'status' => 'pending', ...$stamps]);
        DB::table('approval_instance_steps')->insert(['id' => (string) Str::ulid(), 'sequence' => 0, 'approval_instance_id' => $instanceId, 'approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $this->limited->id, 'status' => 'pending', ...$stamps]);

        $response = $this->httpAs()->get(route('approvalInstances.show', $instanceId))->assertStatus(409);

        $this->assertStringContainsString('BranchConfirm', $response->getContent());
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_confirmation_never_names_a_branch_outside_the_reach_of_the_user(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchB);

        $response = $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $doc))->assertNotFound();
        $this->assertStringNotContainsString('Cabang B', $response->getContent());
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_approved_confirmation_switches_branch_and_redirects_to_the_document(): void {
        $doc  = $this->makeIn(SalesOrder::class, $this->branchC);
        $path = route('salesOrders.show', $doc, false);

        $this->httpAs($this->branchA->id)->put(route('branch.switch', $this->branchC->id), ['redirect' => $path])
            ->assertRedirect(url($path));
        $this->assertSame($this->branchC->id, session('currentBranch'));
    }

    public function test_confirmation_cannot_switch_to_a_branch_outside_the_reach_of_the_user(): void {
        $this->httpAs($this->branchA->id)->put(route('branch.switch', $this->branchB->id), ['redirect' => '/dashboard'])->assertForbidden();
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    #[DataProvider('unsafeRedirects')]
    public function test_confirmation_ignores_redirect_targets_outside_the_application(string $target): void {
        $response = $this->httpAs($this->branchA->id)->put(route('branch.switch', $this->branchC->id), ['redirect' => $target]);

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringNotContainsString('evil.example', $location);
        $this->assertSame($this->branchC->id, session('currentBranch'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeRedirects(): array {
        return [
            'absolute url'      => ['https://evil.example/path'],
            'protocol-relative' => ['//evil.example/path'],
            'backslash'         => ['/\evil.example'],
            'no leading slash'  => ['evil.example/path'],
            'scheme only'       => ['javascript:alert(1)'],
        ];
    }

    public function test_branch_switch_is_not_reachable_with_get(): void {
        $this->httpAs($this->branchA->id)->get(route('branch.switch', $this->branchC->id))->assertStatus(405);
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_get_detail_of_disabled_owned_branch_does_not_switch_and_is_not_found(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);
        $this->branchC->forceFill(['is_disabled' => true])->save();

        $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $doc))->assertNotFound();

        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_changing_actions_never_switch_branch_and_need_same_active_branch(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);

        foreach ([['put', 'salesOrders.submit'], ['put', 'salesOrders.cancel'], ['delete', 'salesOrders.destroy'], ['post', 'salesOrders.addComment']] as [$verb, $route]) {
            $this->httpAs($this->branchA->id)->{$verb . 'Json'}(route($route, $doc))->assertNotFound();
            $this->assertSame($this->branchA->id, session('currentBranch'));
        }
    }

    public function test_stale_tab_is_rejected_with_clear_message_and_synced_tab_passes(): void {
        $own = $this->makeIn(SalesOrder::class, $this->branchA);

        $this->httpAs($this->branchA->id)
            ->withHeader(BranchAccess::BRANCH_HEADER, $this->branchC->id)
            ->postJson(route('salesOrders.addComment', $own), ['comment' => 'x'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'The active branch changed in another tab. Reload this page, then repeat the action.');
        $this->assertSame($this->branchA->id, session('currentBranch'));

        $this->assertNotSame(409, $this->httpAs($this->branchA->id)->withHeader(BranchAccess::BRANCH_HEADER, $this->branchA->id)
            ->postJson(route('salesOrders.addComment', $own), ['comment' => 'x'])->getStatusCode());
    }

    public function test_changing_request_without_branch_header_uses_the_session_branch(): void {
        $own = $this->makeIn(SalesOrder::class, $this->branchA);

        $this->assertNotSame(409, $this->httpAs($this->branchA->id)->postJson(route('salesOrders.addComment', $own), ['comment' => 'x'])->getStatusCode());
    }

    public function test_user_without_read_permission_gets_no_confirmation(): void {
        $doc                                                                = $this->makeIn(SalesOrder::class, $this->branchC);
        $this->permissions[SalesOrder::class][0][0]['permissions']['print'] = false;

        $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $doc))->assertForbidden();
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_soft_deleted_document_gets_no_confirmation(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);
        $doc->delete();

        $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $doc->id))->assertNotFound();
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_session_without_loaded_permissions_opens_the_document_link(): void {
        $doc  = $this->makeIn(SalesOrder::class, $this->branchA);
        $role = Role::create(['name' => 'role-' . uniqid()]);
        $this->limited->roles()->attach($role->id);
        $permission = Permission::create(['name' => 'Perm ' . uniqid(), 'model' => SalesOrder::class, 'module' => 'Sales', 'permissions' => [PermissionEnum::Print->value]]);
        RolePermission::create([
            'role_id' => $role->id, 'permission_id' => $permission->id, 'model' => SalesOrder::class, 'module' => 'Sales', 'name' => 'Perm',
            'level'   => 0, 'only_creator' => false, 'permissions' => [PermissionEnum::Print->value => true],
        ]);

        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => $this->branchA->id])->withCookie('lang', 'en')->actingAs($this->limited)
            ->getJson(route('salesOrders.email.preview', $doc))->assertOk();
    }

    public function test_only_own_documents_user_gets_no_confirmation_for_documents_of_others(): void {
        $this->permissions[SalesOrder::class][0][0]['only_creator'] = true;
        $others                                                     = $this->makeIn(SalesOrder::class, $this->branchC);
        $mine                                                       = $this->makeIn(SalesOrder::class, $this->branchC);
        DB::table('sales_orders')->where('id', $others->id)->update(['created_by_id' => User::factory()->create()->id]);
        DB::table('sales_orders')->where('id', $mine->id)->update(['created_by_id' => $this->limited->id]);

        $response = $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $others))->assertNotFound();
        $this->assertStringNotContainsString('Cabang C', $response->getContent());
        $this->httpAs($this->branchA->id)->getJson(route('salesOrders.email.preview', $mine))->assertStatus(409)->assertJsonPath('documentBranch.name', 'Cabang C');
    }

    public function test_full_html_load_of_the_confirmation_has_status_conflict_and_inertia_visit_stays_ok(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);

        $response = $this->httpAs($this->branchA->id)->get(route('salesOrders.show', $doc))->assertStatus(409);
        $this->assertStringContainsString('Core\/BranchConfirm', $response->getContent());
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_head_request_gets_the_confirmation_without_switching(): void {
        $doc = $this->makeIn(SalesOrder::class, $this->branchC);

        $this->httpAs($this->branchA->id)->withHeader('Accept', 'application/json')->call('HEAD', route('salesOrders.email.preview', $doc))->assertStatus(409);
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    public function test_branch_switch_is_not_blocked_by_a_stale_tab(): void {
        $this->httpAs($this->branchA->id)
            ->withHeader(BranchAccess::BRANCH_HEADER, $this->branchC->id)
            ->put(route('branch.switch', $this->branchC->id), ['redirect' => '/dashboard'])
            ->assertRedirect();
        $this->assertSame($this->branchC->id, session('currentBranch'));
    }

    public function test_bulk_ids_beyond_limit_are_rejected_before_any_query(): void {
        $ids = array_map(fn (int $i): string => (string) $i, range(1, 501));

        $this->httpAs()->deleteJson(route('salesOrders.destroyMany'), ['ids' => $ids])->assertStatus(422);
    }

    public function test_asset_value_adjustment_is_guarded_by_its_own_branch_column(): void {
        $this->assertTrue(BranchAccess::isDocumentGuarded(AssetValueAdjustment::class));
        $this->assertTrue(BranchAccess::isDocumentGuarded(AssetService::class));
        // Cabang aset = cabang lokasinya (keputusan pemilik produk 29 Desember 2026).
        $this->assertTrue(BranchAccess::isDocumentGuarded(Asset::class));
    }

    public function test_documents_without_branch_follow_the_list_rule_of_the_model(): void {
        Schema::create('branch_probes', function ($table): void {
            $table->ulid('id')->primary();
            $table->ulid('branch_id')->nullable();
        });
        $row = (string) Str::ulid();
        DB::table('branch_probes')->insert(['id' => $row, 'branch_id' => null]);

        Auth::login($this->limited);
        $this->withSession(['currentBranch' => $this->branchA->id]);
        BranchScopeCache::forget();

        // Model yang menampilkan baris tanpa cabang di daftar (seperti Journal dan General Ledger) boleh dibuka.
        BranchAccess::assertDocumentsAccessible($this->limited, UnassignedBranchProbe::class, [$row]);
        $this->expectException(NotFoundHttpException::class);
        BranchAccess::assertDocumentsAccessible($this->limited, StrictBranchProbe::class, [$row]);
    }

    public function test_logged_in_user_without_usable_branch_gets_no_rows_from_the_scope(): void {
        $this->makeIn(SalesOrder::class, $this->branchA);

        Auth::login($this->limited);
        BranchScopeCache::forget();
        $this->withSession(['currentBranch' => $this->branchB->id]);
        $this->assertSame(0, SalesOrder::query()->count());

        $this->withSession(['currentBranch' => null]);
        $this->assertSame(0, SalesOrder::query()->count());

        $this->withSession(['currentBranch' => $this->branchA->id]);
        $this->assertSame(1, SalesOrder::query()->count());

        Auth::logout();
        $this->assertSame(1, SalesOrder::query()->count());
    }

    private function httpAs(?string $currentBranch = null, ?User $user = null): static {
        BranchScopeCache::forget();

        return $this
            ->withSession(['permissions' => $this->permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch ?? $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($user ?? $this->limited);
    }
}

class UnassignedBranchProbe extends Model {
    protected $table = 'branch_probes';

    public static function getBranchColumn(): string {
        return 'branch_id';
    }

    public static function branchFilterIncludesUnassigned(): bool {
        return true;
    }
}

class StrictBranchProbe extends UnassignedBranchProbe {
    public static function branchFilterIncludesUnassigned(): bool {
        return false;
    }
}
