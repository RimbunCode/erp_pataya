<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Inventory\DeliveryNoteFactory;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        foreach ([User::class, FormatingSeries::class, SalesOrder::class, DeliveryNote::class, SalesInvoice::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);
        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);

        $actions           = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true, 'submit' => true, 'cancel' => true, 'amend' => true, 'print' => true, 'export' => true, 'share' => true];
        $this->permissions = [];
        foreach ([SalesOrder::class, DeliveryNote::class, SalesInvoice::class, User::class] as $model) {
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
}
