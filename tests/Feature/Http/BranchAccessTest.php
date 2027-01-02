<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\ResolveActiveDesk;
use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\Customer;
use App\Models\Scopes\DataTableScope;
use App\Models\User\User;
use App\Rules\AllowedDefaultBranch;
use App\Rules\UserHasBranchAccess;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Database\Factories\Inventory\WarehouseFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 5 Desember 2026 (SEC-5): pindah cabang hanya ke cabang milik pengguna (pengguna cabang utama
 * ke semua cabang perusahaan), dan pembatasan cabang listing gagal-tertutup bagi pengguna tanpa cabang aktif yang sah.
 */
class BranchAccessTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Branch $mainBranch;
    private Branch $otherBranch;
    private Warehouse $ownWarehouse;
    private Warehouse $otherWarehouse;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([StockEntry::class, Warehouse::class]);
        $this->useUnaffiliatedUser();
        $this->withoutVite();
        $this->withoutMiddleware([EnsureUserIsOnboarded::class, ResolveActiveDesk::class]);

        $this->mainBranch     = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);
        $this->otherBranch    = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
        $this->ownWarehouse   = WarehouseFactory::new()->create(['branch_id' => $this->branch->id]);
        $this->otherWarehouse = WarehouseFactory::new()->create(['branch_id' => $this->otherBranch->id]);
        $this->user->branches()->attach($this->branch->id);
    }

    private function switchTo(string $branchId, ?User $user = null): TestResponse {
        BranchScopeCache::forget();

        return $this->withSession(['currentBranch' => $this->branch->id, 'permissions' => [], 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en')->actingAs($user ?? $this->user)
            ->put(route('branch.switch', $branchId));
    }

    /** Sesi yang belum memuat cabang aktif tetap hanya mendapat dokumen cabang pengguna pada route data. */
    public function test_data_routes_set_the_active_branch_on_a_fresh_session(): void {
        BranchScopeCache::forget();

        $this->withSession(['permissions' => [], 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user)
            ->postJson(route('model'), ['model' => Warehouse::class])
            ->assertOk()
            ->assertSessionHas('currentBranch', $this->branch->id)
            ->assertJsonFragment(['id' => $this->ownWarehouse->id])
            ->assertJsonMissing(['id' => $this->otherWarehouse->id]);
    }

    private function mainBranchUser(): User {
        $user = User::factory()->create();
        $user->branches()->attach($this->mainBranch->id);

        return $user;
    }

    private function customerBranch(): Branch {
        return Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
    }

    public function test_user_can_switch_to_an_own_branch(): void {
        $second = Branch::create(['name' => 'Cabang Kedua', 'code' => 'C2']);
        $this->user->branches()->attach($second->id);

        $this->switchTo($second->id)->assertRedirect()->assertSessionHas('currentBranch', $second->id);
    }

    public function test_user_cannot_switch_to_a_branch_that_is_not_theirs(): void {
        foreach ([$this->otherBranch->id, $this->mainBranch->id, $this->customerBranch()->id, (string) Str::ulid()] as $target) {
            $this->switchTo($target)->assertForbidden()->assertSessionHas('currentBranch', $this->branch->id);
        }
    }

    public function test_user_cannot_switch_to_a_deleted_own_branch(): void {
        $second = Branch::create(['name' => 'Cabang Kedua', 'code' => 'C2']);
        $this->user->branches()->attach($second->id);
        DB::table('branches')->where('id', $second->id)->update(['deleted_at' => now()]);

        $this->switchTo($second->id)->assertForbidden();
    }

    public function test_nobody_can_switch_to_a_disabled_branch(): void {
        $disabled = Branch::create(['name' => 'Cabang Nonaktif Rahasia', 'code' => 'CN', 'is_disabled' => true]);
        $this->user->branches()->attach($disabled->id);
        $mainUser = $this->mainBranchUser();
        $mainUser->branches()->attach($disabled->id);
        $this->otherBranch->update(['is_disabled' => true]);

        // Pengguna berafiliasi (cabang miliknya sendiri nonaktif) dan pengguna cabang utama (cabang perusahaan lain nonaktif):
        // respons sama untuk semua alasan dan tidak memuat nama cabang.
        $this->switchTo($disabled->id)->assertForbidden()->assertSessionHas('currentBranch', $this->branch->id);
        $this->switchTo($disabled->id, $mainUser)->assertForbidden();
        $this->switchTo($this->otherBranch->id, $mainUser)->assertForbidden()->assertDontSee('Cabang Lain')->assertSessionHas('currentBranch', $this->branch->id);
        $this->switchTo((string) Str::ulid())->assertForbidden();
    }

    public function test_enabled_branches_can_still_be_switched_to_after_the_disabled_check(): void {
        $second = Branch::create(['name' => 'Cabang Kedua', 'code' => 'C2']);
        $this->user->branches()->attach($second->id);
        $mainUser = $this->mainBranchUser();

        $this->switchTo($second->id)->assertRedirect()->assertSessionHas('currentBranch', $second->id);
        $this->switchTo($this->otherBranch->id, $mainUser)->assertRedirect()->assertSessionHas('currentBranch', $this->otherBranch->id);
    }

    public function test_finance_branch_access_does_not_accept_a_disabled_selected_branch(): void {
        $disabled = Branch::create(['name' => 'Cabang Nonaktif', 'code' => 'CN', 'is_disabled' => true]);
        $this->user->branches()->attach($disabled->id);
        $mainUser = $this->mainBranchUser();
        $allowed  = function (User $user, string $selected): ?array {
            BranchScopeCache::forget();
            Auth::setUser($user);
            session()->put('currentBranch', $selected);
            session()->forget(BranchAccess::FALLBACK_SESSION_KEY);

            return (new FinanceBranchAccess)->allowedBranchIds();
        };

        $this->assertSame([$this->branch->id], $allowed($this->user, $this->branch->id));
        $this->assertSame([], $allowed($this->user, $disabled->id));
        $this->assertSame([], $allowed($mainUser, $disabled->id));
        $this->assertSame([$this->otherBranch->id], $allowed($mainUser, $this->otherBranch->id));
    }

    public function test_default_branch_alone_does_not_make_a_branch_owned(): void {
        // `default_branch_id` bisa diubah sendiri lewat profil, jadi bukan bukti kepemilikan.
        $this->user->forceFill(['default_branch_id' => $this->otherBranch->id])->save();

        $this->switchTo($this->otherBranch->id)->assertForbidden();
    }

    public function test_main_branch_user_can_switch_to_any_company_branch(): void {
        $user = $this->mainBranchUser();

        foreach ([$this->otherBranch->id, $this->branch->id, $this->mainBranch->id] as $target) {
            $this->switchTo($target, $user)->assertRedirect()->assertSessionHas('currentBranch', $target);
        }
    }

    public function test_main_branch_user_cannot_switch_to_a_customer_address_or_unknown_branch(): void {
        $user = $this->mainBranchUser();

        $this->switchTo($this->customerBranch()->id, $user)->assertForbidden();
        $this->switchTo((string) Str::ulid(), $user)->assertForbidden();
    }

    public function test_customer_address_flagged_as_main_does_not_make_a_main_branch_user(): void {
        $customerMain = $this->customerBranch();
        $customerMain->update(['is_main_branch' => true]);
        $this->user->branches()->attach($customerMain->id);

        $this->switchTo($this->otherBranch->id)->assertForbidden();
        $this->assertFalse(BranchAccess::isMainBranchUser($this->user));
        $this->assertSame([$this->ownWarehouse->id], $this->listedWarehouses($this->user, $this->branch->id));
        // Sebagai cabang aktif pun alamat itu tidak membuka semua baris.
        $this->assertSame([], $this->listedWarehouses($this->user, $customerMain->id));
        // Scope non-listing `HasBranch` tetap memfilter.
        session()->put('currentBranch', $this->branch->id);
        $this->assertSame([$this->ownWarehouse->id], Warehouse::query()->pluck('id')->all());
        $this->assertTrue(Validator::make(['branch_id' => $this->otherBranch->id], ['branch_id' => [new UserHasBranchAccess]])->fails());
    }

    public function test_item_stock_panel_does_not_treat_a_customer_address_as_the_main_branch(): void {
        $customerMain = $this->customerBranch();
        $customerMain->update(['is_main_branch' => true]);
        $variant  = ItemVariant::factory()->create();
        $unit     = Unit::create(['code' => 'PCS-BA', 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit = ItemUnit::create(['item_id' => $variant->item_id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        Stock::create(['item_variant_id' => $variant->id, 'warehouse_id' => $this->otherWarehouse->id, 'item_unit_id' => $itemUnit->id, 'quantity' => 1, 'conversion_factor' => 1, 'stock_queue' => []]);
        Auth::logout();
        session()->put('currentBranch', $customerMain->id);

        $variant->showStocks();

        $this->assertCount(0, (Inertia::getShared('stocks'))());
    }

    /**
     * @return list<string> id gudang yang lolos pembatasan cabang listing
     */
    private function listedWarehouses(?User $user, ?string $currentBranch): array {
        BranchScopeCache::forget();
        DataTableScope::forgetBranchMainStatusCache();
        $user === null ? Auth::logout() : Auth::setUser($user);
        session()->forget('currentBranch');
        if ($currentBranch !== null) {
            session()->put('currentBranch', $currentBranch);
        }

        $query = Warehouse::query();
        DataTableScope::applyBranchFilter($query);

        return $query->pluck('id')->sort()->values()->all();
    }

    private function all(): array {
        return collect([$this->ownWarehouse->id, $this->otherWarehouse->id])->sort()->values()->all();
    }

    public function test_listing_shows_only_the_own_active_branch(): void {
        $this->assertSame([$this->ownWarehouse->id], $this->listedWarehouses($this->user, $this->branch->id));
    }

    public function test_listing_is_empty_without_a_valid_active_branch(): void {
        foreach ([null, $this->otherBranch->id, $this->mainBranch->id, (string) Str::ulid()] as $currentBranch) {
            $this->assertSame([], $this->listedWarehouses($this->user, $currentBranch), (string) $currentBranch);
        }
    }

    public function test_listing_is_empty_for_a_user_without_any_branch(): void {
        $user = User::factory()->create();

        $this->assertSame([], $this->listedWarehouses($user, null));
        $this->assertSame([], $this->listedWarehouses($user, $this->mainBranch->id));
    }

    public function test_listing_is_empty_when_the_own_active_branch_is_deleted(): void {
        DB::table('branches')->where('id', $this->branch->id)->update(['deleted_at' => now()]);

        $this->assertSame([], $this->listedWarehouses($this->user, $this->branch->id));
    }

    public function test_main_branch_user_keeps_the_previous_listing_rules(): void {
        $user = $this->mainBranchUser();

        $this->assertSame($this->all(), $this->listedWarehouses($user, null));
        $this->assertSame($this->all(), $this->listedWarehouses($user, $this->mainBranch->id));
        $this->assertSame([$this->otherWarehouse->id], $this->listedWarehouses($user, $this->otherBranch->id));
    }

    public function test_console_and_queue_without_a_user_are_unchanged(): void {
        $this->assertSame($this->all(), $this->listedWarehouses(null, null));
        $this->assertSame([$this->otherWarehouse->id], $this->listedWarehouses(null, $this->otherBranch->id));
    }

    public function test_unassigned_ledger_rows_follow_the_same_rule(): void {
        $this->allowLegacyLedgerRows();
        $account = $this->makeAccount('1101', 'Kas');
        $row     = GeneralLedger::create([
            'referenceable_type' => StockEntry::class, 'referenceable_id' => (string) Str::ulid(), 'account_id' => $account->id,
            'against_account_id' => $account->id, 'branch_id' => null, 'debit' => 1, 'credit' => 0, 'transaction_date' => now(),
        ]);
        $listed = function (?string $currentBranch): array {
            BranchScopeCache::forget();
            session()->forget('currentBranch');
            if ($currentBranch !== null) {
                session()->put('currentBranch', $currentBranch);
            }
            $query = GeneralLedger::query();
            DataTableScope::applyBranchFilter($query);

            return $query->pluck('id')->all();
        };
        Auth::setUser($this->user);

        $this->assertSame([$row->id], $listed($this->branch->id));
        $this->assertSame([], $listed($this->otherBranch->id));
        $this->assertSame([], $listed(null));
    }

    public function test_forged_or_empty_session_branch_falls_back_to_the_users_own_branch_on_the_generic_endpoint(): void {
        $call = fn (?string $currentBranch) => $this->withSession([
            'currentBranch'       => $currentBranch,
            'permissions'         => [Warehouse::class => [0 => [['model' => Warehouse::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]],
            'permissions_version' => '0|0|0|0',
        ])->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user)->postJson(route('model.selectData'), ['model' => Warehouse::class])->assertOk();

        $this->assertSame([$this->ownWarehouse->id], \array_column($call($this->branch->id)->json('data.data'), 'id'));
        BranchScopeCache::forget();
        DataTableScope::forgetBranchMainStatusCache();
        // Sama dengan halaman (SEC-9): cabang sesi yang bukan miliknya atau kosong diganti cabang pengguna sendiri.
        $this->assertSame([$this->ownWarehouse->id], \array_column($call($this->otherBranch->id)->json('data.data'), 'id'));
        $this->assertSame([$this->ownWarehouse->id], \array_column($call(null)->json('data.data'), 'id'));
    }

    // ---- Cabang bawaan dan sumber aturan cabang utama (lanjutan SEC-19) ------------------------

    public function test_disabled_or_deleted_branch_cannot_be_a_default_branch(): void {
        $disabled = Branch::create(['name' => 'Tutup', 'code' => 'TT', 'is_disabled' => true]);
        $deleted  = Branch::create(['name' => 'Hapus', 'code' => 'HP']);
        $deleted->delete();
        $affiliated = [$this->branch->id, $disabled->id, $deleted->id];

        $this->assertTrue(BranchAccess::canBeDefault($affiliated, $this->branch->id));
        $this->assertFalse(BranchAccess::canBeDefault($affiliated, $disabled->id));
        $this->assertFalse(BranchAccess::canBeDefault($affiliated, $deleted->id));
    }

    public function test_main_branch_user_cannot_default_to_a_disabled_company_branch(): void {
        $disabled = Branch::create(['name' => 'Tutup', 'code' => 'TT', 'is_disabled' => true]);

        $this->assertTrue(BranchAccess::canBeDefault([$this->mainBranch->id], $this->otherBranch->id));
        $this->assertFalse(BranchAccess::canBeDefault([$this->mainBranch->id], $disabled->id));
    }

    public function test_main_branch_checks_share_one_source(): void {
        $customerMain = $this->customerBranch();
        $customerMain->update(['is_main_branch' => true]);
        $mainUser  = $this->mainBranchUser();
        $plainUser = User::factory()->create();
        $plainUser->branches()->attach([$this->branch->id, $customerMain->id]);
        BranchScopeCache::forget();

        $this->assertTrue(BranchAccess::isMainBranch($this->mainBranch->id));
        $this->assertFalse(BranchAccess::isMainBranch($this->otherBranch->id));
        $this->assertFalse(BranchAccess::isMainBranch($customerMain->id));

        $this->assertTrue(BranchAccess::isMainBranchUser($mainUser));
        $this->assertFalse(BranchAccess::isMainBranchUser($plainUser));
        $this->assertSame([(string) $mainUser->id], BranchAccess::mainBranchUserIds([(string) $mainUser->id, (string) $plainUser->id]));
        $this->assertSame([], BranchAccess::mainBranchUserIds([]));

        $this->actingAs($mainUser);
        $this->assertTrue(Validator::make(['branch_id' => $this->otherBranch->id], ['branch_id' => [new UserHasBranchAccess]])->passes());
        $this->actingAs($plainUser);
        $this->assertTrue(Validator::make(['branch_id' => $this->otherBranch->id], ['branch_id' => [new UserHasBranchAccess]])->fails());
        $this->assertTrue(Validator::make(['branch_id' => $this->branch->id], ['branch_id' => [new UserHasBranchAccess]])->passes());
    }

    public function test_default_branch_rule_rejects_a_disabled_branch_but_keeps_unchanged_legacy_value(): void {
        $disabled = Branch::create(['name' => 'Tutup', 'code' => 'TT', 'is_disabled' => true]);
        $this->user->branches()->attach($disabled->id);
        $rule = fn (?array $submitted) => Validator::make(['default_branch_id' => $disabled->id], [
            'default_branch_id' => [new AllowedDefaultBranch($this->user, $submitted)],
        ]);

        $this->assertTrue($rule(null)->fails());

        // Data lama yang tidak diubah tetap diterima (tidak memblokir penyimpanan pengguna); cabang bawaan itu tidak dipakai.
        $this->user->forceFill(['default_branch_id' => $disabled->id])->save();
        $this->assertTrue($rule(null)->passes());
    }

    public function test_company_main_branch_cannot_be_disabled(): void {
        $this->expectException(ValidationException::class);

        $this->mainBranch->update(['is_disabled' => true]);
    }

    /** @param array<string, mixed> $extra */
    private function putBranchForm(Branch $branch, array $extra): TestResponse {
        $this->withoutMiddleware([AppMiddleware::class]);
        $country = Country::query()->value('code') ?? Country::query()->create(['code' => 'ID', 'name' => 'Indonesia'])->code;
        $payload = $branch->only(['code', 'name']) + $extra + [
            'shipping_street'  => 'Jl', 'shipping_city' => 'K', 'shipping_state' => 'S', 'shipping_zip_code' => '1',
            'shipping_country' => ['code' => $country],
        ];
        $permissions = [Branch::class => [0 => [['model' => Branch::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]];

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->withCookie('lang', 'en')->withHeader('Accept', 'application/json')->actingAs($this->user)
            ->put(route('branches.update', $branch), $payload);
    }

    public function test_main_branch_cannot_be_disabled_through_the_branch_form(): void {
        $this->putBranchForm($this->mainBranch, ['is_disabled' => true])
            ->assertStatus(422)->assertJsonValidationErrors('is_disabled');

        $this->assertFalse((bool) $this->mainBranch->fresh()->is_disabled);
    }

    public function test_main_branch_cannot_escape_the_rule_by_changing_ownership_in_the_payload(): void {
        $this->putBranchForm($this->mainBranch, [
            'is_disabled' => true, 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid(), 'billing_address' => 'same_main',
        ])->assertStatus(422)->assertJsonValidationErrors('is_disabled');

        $fresh = $this->mainBranch->fresh();
        $this->assertFalse((bool) $fresh->is_disabled);
        $this->assertTrue($fresh->isCompanyMainBranch());
    }

    public function test_model_rejects_turning_the_original_main_branch_into_a_customer_address(): void {
        $this->expectException(ValidationException::class);

        $this->mainBranch->update(['branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
    }

    public function test_ordinary_customer_and_company_branches_can_still_be_disabled(): void {
        $this->otherBranch->update(['is_disabled' => true]);
        $customerMain = $this->customerBranch();
        $customerMain->update(['is_main_branch' => true, 'is_disabled' => true]);

        $this->assertTrue((bool) $this->otherBranch->fresh()->is_disabled);
        $this->assertTrue((bool) $customerMain->fresh()->is_disabled);
    }

    public function test_migration_reenables_disabled_company_main_branches_only(): void {
        $customerMain = $this->customerBranch();
        $customerMain->update(['is_main_branch' => true]);
        DB::table('branches')->whereIn('id', [$this->mainBranch->id, $this->otherBranch->id, $customerMain->id])->update(['is_disabled' => true]);

        (require database_path('migrations/2026_12_13_100001_reenable_disabled_main_branches.php'))->up();

        $this->assertFalse((bool) $this->mainBranch->fresh()->is_disabled);
        $this->assertTrue((bool) $this->otherBranch->fresh()->is_disabled);
        $this->assertTrue((bool) $customerMain->fresh()->is_disabled);
    }

    /** @param array<string, mixed> $extra */
    private function postBranchForm(array $extra): TestResponse {
        $this->withoutMiddleware([AppMiddleware::class]);
        $country = Country::query()->value('code') ?? Country::query()->create(['code' => 'ID', 'name' => 'Indonesia'])->code;
        $payload = ['code' => 'NEW1', 'name' => 'Baru'] + $extra + [
            'shipping_street'  => 'Jl', 'shipping_city' => 'K', 'shipping_state' => 'S', 'shipping_zip_code' => '1',
            'shipping_country' => ['code' => $country],
        ];
        $permissions = [Branch::class => [0 => [['model' => Branch::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true]]]]];

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->withCookie('lang', 'en')->withHeader('Accept', 'application/json')->actingAs($this->user)
            ->post(route('branches.store'), $payload);
    }

    public function test_store_keeps_a_customer_address_as_a_customer_address(): void {
        Country::query()->firstOrCreate(['code' => 'IDN'], ['name' => 'Indonesia']);
        $customer = CustomerFactory::new()->create();

        $this->postBranchForm(['branchable_type' => Customer::class, 'branchable_id' => $customer->id, 'billing_address' => 'same_main'])->assertRedirect();

        $created = Branch::query()->where('code', 'NEW1')->first();
        $this->assertSame(Customer::class, $created->branchable_type);
        $this->assertSame($customer->id, $created->branchable_id);
    }

    public function test_store_creates_a_plain_company_branch(): void {
        $this->postBranchForm([])->assertRedirect();

        $this->assertTrue(Branch::query()->where('code', 'NEW1')->first()->isCompanyMainBranch() === false);
        $this->assertNull(Branch::query()->where('code', 'NEW1')->value('branchable_type'));
    }

    public function test_store_rejects_unknown_owner_type_missing_owner_and_half_filled_owner(): void {
        Country::query()->firstOrCreate(['code' => 'IDN'], ['name' => 'Indonesia']);
        $customer = CustomerFactory::new()->create();
        $cases    = [
            ['branchable_type' => User::class, 'branchable_id' => $this->user->id],
            ['branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid(), 'billing_address' => 'same_main'],
            ['branchable_type' => Customer::class, 'billing_address' => 'same_main'],
            ['branchable_id'   => $customer->id],
        ];

        foreach ($cases as $case) {
            $this->postBranchForm($case)->assertStatus(422);
        }
        $this->assertSame(0, Branch::query()->where('code', 'NEW1')->count());
    }
}
