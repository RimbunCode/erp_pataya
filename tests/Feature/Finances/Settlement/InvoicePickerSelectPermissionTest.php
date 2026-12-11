<?php

namespace Tests\Feature\Finances\Settlement;

use App\Http\Middleware\AppMiddleware;
use App\Models\Core\Branch;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Seeders\AdministratorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Tugas lanjutan "kebocoran data lewat dropdown/id" butir E(3) (keputusan pemilik produk 11 Desember 2026, "Wajibkan
 * izin select"): pemilih faktur (lookup umum `model` dan `model.selectData` atas Sales Invoice dan Purchase Invoice)
 * mensyaratkan izin `select` atas faktur itu, sama dengan baris anaknya. Izin "hanya milik sendiri" membatasi hasil ke
 * faktur buatan pengguna. Peran bawaan yang memakai pemilih faktur tetap memegang `select` faktur lewat seeder.
 */
class InvoicePickerSelectPermissionTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const SELECT = ['select' => true, 'read' => true];

    private Branch $branchA;
    private Branch $branchB;
    private User $owner;
    private SalesInvoice $salesA;
    private SalesInvoice $salesB;
    private PurchaseInvoice $purchaseA;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        SalesOrder::initPermissions();

        $this->branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);

        $this->owner = User::factory()->create();
        $this->owner->branches()->attach([$this->branchA->id, $this->branchB->id]);
        $this->owner->forceFill(['default_branch_id' => $this->branchA->id])->save();
        BranchScopeCache::forget();

        $this->salesA    = $this->inBranch($this->makeUnpaidSalesInvoice(100), $this->branchA);
        $this->salesB    = $this->inBranch($this->makeUnpaidSalesInvoice(200), $this->branchB);
        $this->purchaseA = $this->inBranch($this->makeUnpaidPurchaseInvoice(100), $this->branchA);
    }

    private function inBranch(SalesInvoice|PurchaseInvoice $document, Branch $branch): SalesInvoice|PurchaseInvoice {
        DB::table($document->getTable())->where('id', $document->id)->update(['branch_id' => $branch->id]);

        return $document->fresh();
    }

    /**
     * @param  array<class-string, array<string, bool>>  $grants
     * @param  bool|list<bool>  $onlyCreator  satu nilai, atau satu nilai per peran (urutan baris izin) untuk pengguna dua peran
     */
    private function http(User $user, array $grants, bool|array $onlyCreator = false): static {
        $rows = [];
        foreach ($grants as $model => $actions) {
            $rows[$model] = [0 => array_map(
                fn (bool $flag) => ['model' => $model, 'level' => 0, 'only_creator' => $flag, 'permissions' => $actions],
                (array) $onlyCreator,
            )];
        }

        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this
            ->withCredentials()
            ->withSession(['permissions' => $rows, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user);
    }

    /**
     * @return array<string, array{0: array<class-string, array<string, bool>>}>
     */
    public static function withoutSelectProvider(): array {
        return [
            'tanpa izin faktur sama sekali'  => [[SalesOrder::class => self::SELECT]],
            'hanya read tanpa select faktur' => [[SalesInvoice::class => ['read' => true], PurchaseInvoice::class => ['read' => true]]],
        ];
    }

    /**
     * @param  array<class-string, array<string, bool>>  $grants
     *
     * @dataProvider withoutSelectProvider
     */
    public function test_the_invoice_picker_is_forbidden_without_select_permission(array $grants): void {
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $model) {
            $this->http($this->owner, $grants)->postJson(route('model'), ['model' => $model])->assertForbidden();
            $this->http($this->owner, $grants)->postJson(route('model'), ['model' => $model, 'id' => $this->salesA->id])->assertForbidden();
            $this->http($this->owner, $grants)->postJson(route('model.selectData'), ['model' => $model])->assertForbidden();
        }
    }

    public function test_the_opt_in_of_the_payment_form_does_not_bypass_the_select_requirement(): void {
        $this->http($this->owner, [SalesOrder::class => self::SELECT])
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'includeGlobalBranch' => true])->assertForbidden();
    }

    public function test_the_invoice_picker_works_with_select_permission_and_keeps_the_active_branch(): void {
        $grants = [SalesInvoice::class => self::SELECT, PurchaseInvoice::class => self::SELECT];

        $sales = $this->http($this->owner, $grants)->postJson(route('model'), ['model' => SalesInvoice::class])->assertOk();
        $this->assertSame([$this->salesA->id], array_column($sales->json('data'), 'id'));

        $purchase = $this->http($this->owner, $grants)->postJson(route('model.selectData'), ['model' => PurchaseInvoice::class])->assertOk();
        $this->assertSame([$this->purchaseA->id], array_column($purchase->json('data.data'), 'id'));

        $byId = $this->http($this->owner, $grants)->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id])->assertOk();
        $this->assertSame($this->salesA->id, $byId->json('id'));
    }

    public function test_an_own_only_select_permission_lists_only_the_invoices_the_user_created(): void {
        DB::table('sales_invoices')->where('id', $this->salesA->id)->update(['created_by_id' => $this->user->id]);
        $second = $this->inBranch($this->makeUnpaidSalesInvoice(300), $this->branchA);
        DB::table('sales_invoices')->where('id', $second->id)->update(['created_by_id' => $this->owner->id]);

        $grants = [SalesInvoice::class => self::SELECT];
        $ids    = fn (array $extra = []) => array_column(
            $this->http($this->owner, $grants, true)->postJson(route('model'), ['model' => SalesInvoice::class, ...$extra])->assertOk()->json('data'),
            'id',
        );

        $this->assertSame([$second->id], $ids());
        $this->assertSame([$second->id], $ids(['includeGlobalBranch' => true]));
        // Faktur milik orang lain tidak dapat diambil lewat id.
        $this->assertNull($this->http($this->owner, $grants, true)->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id])->assertOk()->json('id'));
    }

    public function test_an_own_only_select_permission_on_purchase_invoices_lists_only_the_ones_the_user_created(): void {
        DB::table('purchase_invoices')->where('id', $this->purchaseA->id)->update(['created_by_id' => $this->user->id]);
        $own = $this->inBranch($this->makeUnpaidPurchaseInvoice(300), $this->branchA);
        DB::table('purchase_invoices')->where('id', $own->id)->update(['created_by_id' => $this->owner->id]);

        $grants = [PurchaseInvoice::class => self::SELECT];
        $post   = fn (string $route, array $extra = []) => $this->http($this->owner, $grants, true)->postJson(route($route), ['model' => PurchaseInvoice::class, ...$extra])->assertOk();

        $this->assertSame([$own->id], array_column($post('model')->json('data'), 'id'));
        $this->assertSame([$own->id], array_column($post('model', ['includeGlobalBranch' => true])->json('data'), 'id'));
        $this->assertSame([$own->id], array_column($post('model.selectData')->json('data.data'), 'id'));
        // Faktur pembelian buatan orang lain tidak dapat diambil lewat id; milik sendiri tetap bisa.
        $this->assertNull($post('model', ['id' => $this->purchaseA->id])->json('id'));
        $this->assertSame($own->id, $post('model', ['id' => $own->id])->json('id'));
    }

    /**
     * @return array<string, array{0: list<bool>, 1: bool}>
     */
    public static function twoRolePermissionRowsProvider(): array {
        return [
            'peran penuh lalu hanya milik sendiri' => [[false, true], false],
            'hanya milik sendiri lalu peran penuh' => [[true, false], false],
            'dua peran hanya milik sendiri'        => [[true, true], true],
        ];
    }

    /**
     * Izin paling longgar menang (keputusan pemilik produk 11 Desember 2026, follow-up M-2): pengguna dengan dua peran
     * (satu penuh, satu hanya milik sendiri) melihat semua faktur cabang aktif, apa pun urutan baris izinnya.
     *
     * @param  list<bool>  $flags
     *
     * @dataProvider twoRolePermissionRowsProvider
     */
    public function test_a_user_with_two_roles_gets_the_loosest_select_permission_on_the_invoice_pickers(array $flags, bool $expectedOnlyCreator): void {
        DB::table('sales_invoices')->where('id', $this->salesA->id)->update(['created_by_id' => $this->user->id]);
        $own = $this->inBranch($this->makeUnpaidSalesInvoice(300), $this->branchA);
        DB::table('sales_invoices')->where('id', $own->id)->update(['created_by_id' => $this->owner->id]);

        DB::table('purchase_invoices')->where('id', $this->purchaseA->id)->update(['created_by_id' => $this->user->id]);

        $grants = [SalesInvoice::class => self::SELECT, PurchaseInvoice::class => self::SELECT];

        $sales = array_column($this->http($this->owner, $grants, $flags)->postJson(route('model'), ['model' => SalesInvoice::class])->assertOk()->json('data'), 'id');
        $this->assertContains($own->id, $sales);
        $this->assertSame(! $expectedOnlyCreator, in_array($this->salesA->id, $sales, true));

        $purchase = array_column($this->http($this->owner, $grants, $flags)->postJson(route('model.selectData'), ['model' => PurchaseInvoice::class])->assertOk()->json('data.data'), 'id');
        $this->assertSame(! $expectedOnlyCreator, in_array($this->purchaseA->id, $purchase, true));

        $byId = $this->http($this->owner, $grants, $flags)->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id])->assertOk();
        $this->assertSame(! $expectedOnlyCreator, $byId->json('id') === $this->salesA->id);
    }

    public function test_the_default_roles_that_use_the_invoice_pickers_hold_select_on_both_invoices(): void {
        $this->seed(AdministratorSeeder::class);

        foreach (['System Manager', 'Finance Officer', 'Approver', 'Auditor'] as $roleName) {
            $roleId = Role::where('name', $roleName)->firstOrFail()->id;
            foreach ([SalesInvoice::class, PurchaseInvoice::class] as $model) {
                $grant = RolePermission::where('role_id', $roleId)->where('permission_id', Permission::where('model', $model)->firstOrFail()->id)->first();

                $this->assertTrue((bool) ($grant?->permissions['select'] ?? false), "{$roleName} harus memegang select pada {$model}.");
                $this->assertFalse((bool) $grant->only_creator, "{$roleName} tidak boleh hanya milik sendiri pada {$model}.");
            }
        }
    }

    public function test_the_default_finance_officer_still_uses_the_invoice_pickers(): void {
        $this->branchA->forceFill(['is_main_branch' => true])->save();
        $this->seed(AdministratorSeeder::class);

        $officer = User::factory()->create();
        $officer->roles()->sync([Role::where('name', 'Finance Officer')->firstOrFail()->id]);
        $officer->branches()->attach($this->branchA->id);
        $officer->forceFill(['default_branch_id' => $this->branchA->id])->save();

        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        $http = $this->withCredentials()
            ->withSession(['permissions' => AppMiddleware::resolvePermissionsFor($officer->id), 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($officer);

        $ids = array_column($http->postJson(route('model'), ['model' => SalesInvoice::class])->assertOk()->json('data'), 'id');
        $this->assertContains($this->salesA->id, $ids);
    }
}
