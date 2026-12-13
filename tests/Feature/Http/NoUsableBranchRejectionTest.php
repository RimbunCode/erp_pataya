<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\SalesInvoice;
use App\Models\Helpdesk\Ticket;
use App\Models\Inventory\DeliveryNote;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\Assignable;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\DeliveryNoteFactory;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pengguna yang punya afiliasi cabang tetapi semua cabangnya nonaktif atau terhapus ditolak penuh di semua modul
 * (keputusan pemilik produk 13 Desember 2026, sisa SEC-19). Keluar dan profil sendiri tetap bisa; pengguna cabang
 * utama, pengguna dengan satu cabang aktif, dan pengguna tanpa afiliasi tidak terpengaruh.
 */
class NoUsableBranchRejectionTest extends TestCase {
    use RefreshDatabase;

    private Branch $mainBranch;
    private Branch $branchA;
    private Branch $branchB;

    /** @var array<string, mixed> */
    private array $permissions;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(LanguageMiddleware::class);

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, SalesOrder::class, DeliveryNote::class, SalesInvoice::class, Ticket::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);
        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);

        $actions           = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true, 'submit' => true, 'cancel' => true, 'amend' => true, 'print' => true, 'export' => true, 'share' => true];
        $this->permissions = [];
        foreach ([SalesOrder::class, DeliveryNote::class, SalesInvoice::class, Ticket::class, Assignable::class, User::class] as $model) {
            $this->permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }
        BranchScopeCache::forget();
    }

    /** @param list<Branch> $branches */
    private function userWith(array $branches): User {
        $user = User::factory()->create();
        $user->branches()->attach(array_map(fn (Branch $branch) => $branch->id, $branches));
        if ($branches !== []) {
            $user->forceFill(['default_branch_id' => $branches[0]->id])->save();
        }

        return $user;
    }

    private function httpAs(User $user, ?string $currentBranch = null): static {
        BranchScopeCache::forget();

        return $this
            ->withSession(['permissions' => $this->permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch ?? $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($user);
    }

    private function disabledUser(): User {
        $user = $this->userWith([$this->branchA]);
        DB::table('branches')->where('id', $this->branchA->id)->update(['is_disabled' => true]);

        return $user;
    }

    public function test_user_with_all_branches_disabled_is_rejected_in_sales_inventory_and_finance(): void {
        $order = SalesOrderFactory::new()->create(['branch_id' => $this->branchA->id]);
        $note  = DeliveryNoteFactory::new()->create(['branch_id' => $this->branchA->id]);
        $user  = $this->disabledUser();

        foreach ([
            ['getJson', route('salesOrders.index')],
            ['getJson', route('salesOrders.show', $order)],
            ['putJson', route('salesOrders.update', $order)],
            ['deleteJson', route('salesOrders.destroy', $order)],
            ['getJson', route('deliveryNotes.index')],
            ['getJson', route('deliveryNotes.show', $note)],
            ['getJson', route('salesInvoices.index')],
        ] as [$verb, $url]) {
            $this->httpAs($user)->{$verb}($url)
                ->assertForbidden()
                ->assertJsonPath('message', 'All of your branches are inactive, so you cannot open this data. Please contact your administrator.');
        }

        $this->assertDatabaseHas('sales_orders', ['id' => $order->id, 'deleted_at' => null]);
    }

    public function test_page_requests_show_the_notice_page(): void {
        $user = $this->disabledUser();

        $this->httpAs($user)->get(route('salesOrders.index'))
            ->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('Core/NoActiveBranch'));

        $version = (string) app(HandleInertiaRequests::class)->version(request());
        $this->httpAs($user)->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->get(route('salesOrders.index'))
            ->assertOk()
            ->assertJsonPath('component', 'Core/NoActiveBranch');
    }

    public function test_model_lookup_endpoints_are_rejected(): void {
        $user = $this->disabledUser();

        $this->httpAs($user)->postJson(route('model.datatable'), ['model' => SalesOrder::class])->assertForbidden();
        $this->httpAs($user)->postJson(route('model.selectData'), ['model' => SalesOrder::class])->assertForbidden();
    }

    public function test_user_with_all_branches_deleted_is_rejected(): void {
        $user = $this->userWith([$this->branchA]);
        $this->branchA->delete();

        $this->httpAs($user)->getJson(route('salesOrders.index'))->assertForbidden();
    }

    public function test_logout_and_own_profile_still_work(): void {
        $user = $this->disabledUser();

        $this->httpAs($user)->getJson(route('users.show', $user->id))->assertOk();
        $this->httpAs($user)->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_other_users_profile_is_still_rejected(): void {
        $user = $this->disabledUser();
        $this->httpAs($user)->getJson(route('users.show', User::factory()->create()->id))->assertForbidden();
    }

    public function test_user_with_one_active_branch_is_not_affected(): void {
        $user = $this->userWith([$this->branchA, $this->branchB]);
        DB::table('branches')->where('id', $this->branchA->id)->update(['is_disabled' => true]);

        $this->httpAs($user, $this->branchB->id)->getJson(route('salesOrders.index'))->assertOk();
    }

    public function test_main_branch_user_is_not_affected(): void {
        $user = $this->userWith([$this->mainBranch]);

        $this->httpAs($user, $this->mainBranch->id)->getJson(route('salesOrders.index'))->assertOk();
    }

    public function test_user_without_any_affiliation_keeps_the_existing_rules(): void {
        $user = $this->userWith([]);

        $this->httpAs($user)->getJson(route('salesOrders.index'))->assertOk();
    }

    public function test_user_whose_only_affiliation_is_a_customer_address_keeps_the_existing_rules(): void {
        $address = Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $user    = $this->userWith([$address]);

        $this->httpAs($user)->getJson(route('salesOrders.index'))->assertOk();
    }

    public function test_user_with_a_disabled_company_branch_and_a_customer_address_is_rejected(): void {
        $address = Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $user    = $this->userWith([$this->branchA, $address]);
        DB::table('branches')->where('id', $this->branchA->id)->update(['is_disabled' => true]);

        $this->httpAs($user)->getJson(route('salesOrders.index'))->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
    }

    public function test_helpdesk_ticket_pages_and_lookups_are_not_rejected(): void {
        $user = $this->disabledUser();

        $this->httpAs($user)->getJson(route('tickets.index'))->assertOk();
        foreach ([Ticket::class, Assignable::class] as $model) {
            $datatable = $this->httpAs($user)->postJson(route('model.datatable'), ['model' => $model, 'showedColumns' => []]);
            $this->assertNotSame(403, $datatable->status(), $model . ' ' . $datatable->getContent());
            $model === Assignable::class && $datatable->assertOk();
            $this->httpAs($user)->getJson(route('model.columns', ['model' => str_replace('\\', '/', $model)]))->assertOk();
            // Bentuk permintaan selectData per model berbeda; yang dijamin di sini hanya bukan penolakan cabang.
            $this->assertNotSame(403, $this->httpAs($user)->postJson(route('model.selectData'), ['model' => $model, 'columns' => ['id']])->status(), $model);
        }
    }

    public function test_ticket_lookup_exemption_does_not_apply_to_other_routes(): void {
        $user   = $this->disabledUser();
        $ticket = Ticket::class;

        $this->httpAs($user)->getJson(route('salesOrders.index', ['model' => $ticket]))
            ->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
        $this->httpAs($user)->postJson(route('salesOrders.store'), ['model' => $ticket])
            ->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
        $this->httpAs($user)->getJson(route('model.columns', ['model' => str_replace('\\', '/', SalesOrder::class), 'x' => 1]) . '&model=' . urlencode($ticket))
            ->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
        $this->httpAs($user)->postJson(route('model.datatable'), ['model' => SalesOrder::class])
            ->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
    }

    public function test_command_search_is_rejected(): void {
        $user = $this->disabledUser();

        $this->httpAs($user)->getJson(route('commands.search', ['q' => 'a']))->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
        $this->httpAs($user)->postJson(route('commands.recent.track'), [])->assertForbidden()->assertJsonPath('code', 'no_usable_branch');
    }

    public function test_data_endpoints_answer_json_even_without_json_headers(): void {
        $user = $this->disabledUser();

        foreach ([[], ['Accept' => '*/*'], ['X-Inertia' => 'true', 'Accept' => 'text/html']] as $headers) {
            $this->httpAs($user)->withHeaders($headers)->get(route('commands.search', ['q' => 'a']))
                ->assertForbidden()
                ->assertHeader('content-type', 'application/json')
                ->assertJsonPath('code', 'no_usable_branch');
        }
    }

    public function test_other_plain_forbidden_responses_still_use_the_error_page(): void {
        config(['app.debug' => false]);
        Route::get('/_test/plain-forbidden', fn () => 'ok')->middleware(['web', 'auth', PlainForbiddenProbe::class]);
        $user = $this->userWith([$this->branchA]);

        $this->httpAs($user)->get('/_test/plain-forbidden')
            ->assertForbidden()
            ->assertInertia(fn ($page) => $page->component('Error'));
    }
}

/** Meniru penolakan 403 teks polos yang dilempar dari middleware (mis. penjaga cabang finance). */
class PlainForbiddenProbe {
    public function handle(): never {
        throw new HttpResponseException(response('Pilih cabang dulu', 403));
    }
}
