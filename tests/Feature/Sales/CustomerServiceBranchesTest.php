<?php

namespace Tests\Feature\Sales;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Sales\CustomerService;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Baris cabang pada form pelanggan hanya boleh mengubah cabang milik pelanggan itu sendiri.
 */
class CustomerServiceBranchesTest extends TestCase {
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function row(?string $id, string $code, array $extra = []): array {
        return [
            'id'              => $id, 'code' => $code, 'name' => $code, 'billing_address' => 'same_main',
            'shipping_street' => 'Jl', 'shipping_city' => 'K', 'shipping_state' => 'S', 'shipping_zip_code' => '1',
            ...$extra,
        ];
    }

    private function customer(): Customer {
        Country::query()->firstOrCreate(['code' => 'IDN'], ['name' => 'Indonesia']);
        $customer = CustomerFactory::new()->create();
        // Factory menambah 0-2 cabang acak yang namanya bisa kembar; tes memakai cabang buatannya sendiri saja.
        $customer->branches()->where('is_main_branch', false)->forceDelete();
        app(CustomerService::class)->storeBranches($customer, []);

        return $customer;
    }

    public function test_row_with_another_customers_branch_id_changes_nothing(): void {
        $mine   = $this->customer();
        $other  = $this->customer();
        $branch = $other->branches()->create($this->row(null, 'OTH', ['is_main_branch' => false]));

        app(CustomerService::class)->storeBranches($mine, [$this->row($branch->id, 'TAKEOVER', ['is_disabled' => true])]);

        $fresh = $branch->fresh();
        $this->assertSame('OTH', $fresh->code);
        $this->assertFalse((bool) $fresh->is_disabled);
        $this->assertSame($other->id, $fresh->branchable_id);
        $this->assertSame(0, Branch::where('code', 'TAKEOVER')->count());
    }

    public function test_row_with_a_company_main_branch_id_changes_nothing(): void {
        $customer = $this->customer();
        $main     = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);

        app(CustomerService::class)->storeBranches($customer, [$this->row($main->id, 'TAKEOVER', ['is_disabled' => true])]);

        $fresh = $main->fresh();
        $this->assertSame('HQ', $fresh->code);
        $this->assertFalse((bool) $fresh->is_disabled);
        $this->assertNull($fresh->branchable_id);
        $this->assertTrue($fresh->isCompanyMainBranch());
    }

    public function test_own_branch_is_still_updated_and_new_row_is_created(): void {
        $customer = $this->customer();
        $own      = $customer->branches()->create($this->row(null, 'OWN', ['is_main_branch' => false]));

        app(CustomerService::class)->storeBranches($customer, [
            $this->row($own->id, 'OWN2'),
            $this->row(null, 'NEW'),
        ]);

        $this->assertSame('OWN2', $own->fresh()->code);
        $this->assertSame(1, $customer->branches()->where('code', 'NEW')->count());
    }

    public function test_branch_not_sent_is_soft_deleted_and_main_branch_stays(): void {
        $customer = $this->customer();
        $keep     = $customer->branches()->create($this->row(null, 'KEEP', ['is_main_branch' => false]));
        $drop     = $customer->branches()->create($this->row(null, 'DROP', ['is_main_branch' => false]));

        app(CustomerService::class)->removeMissingBranches($customer, [$this->row($keep->id, 'KEEP')]);

        $this->assertSoftDeleted($drop);
        $this->assertNotSoftDeleted($keep);
        $this->assertSame(1, $customer->branches()->where('is_main_branch', true)->count());
    }

    public function test_two_branches_with_the_same_name_can_be_removed_together(): void {
        $customer = $this->customer();
        $twins    = collect(['TWIN-1', 'TWIN-2'])->map(fn (string $code) => $customer->branches()->create($this->row(null, $code, ['name' => 'Kembar', 'is_main_branch' => false])));

        app(CustomerService::class)->removeMissingBranches($customer, []);

        $twins->each(fn ($branch) => $this->assertSoftDeleted($branch));
    }

    public function test_used_branch_cannot_be_removed(): void {
        $customer = $this->customer();
        $used     = $customer->branches()->create($this->row(null, 'USED', ['is_main_branch' => false]));
        DB::table('assets')->insert([
            'id'                           => (string) Str::ulid(),
            'code'                         => 'AST-1',
            'asset_name'                   => 'Aset',
            'ownership_customer_branch_id' => $used->id,
        ]);

        $this->expectException(ValidationException::class);
        app(CustomerService::class)->removeMissingBranches($customer, []);
    }

    public function test_update_rejecting_a_used_branch_keeps_the_customer_unchanged(): void {
        $customer = $this->customer();
        $used     = $customer->branches()->create($this->row(null, 'USED', ['is_main_branch' => false]));
        DB::table('assets')->insert(['id' => (string) Str::ulid(), 'code' => 'AST-2', 'asset_name' => 'Aset', 'ownership_customer_branch_id' => $used->id]);
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $permissions = [Customer::class => [0 => [['model' => Customer::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]];

        $this->actingAs(User::factory()->create())
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
            ->put(route('customers.update', $customer), [
                'name'     => 'Nama Baru', 'phone' => '081234567890', 'email' => 'a@example.com', 'vat' => '123',
                'street'   => 'Jalan', 'city' => 'Kota', 'province' => 'Prov', 'zip_code' => '123', 'country' => ['code' => 'IDN'],
                'branches' => [],
            ])
            ->assertSessionHasErrors('branches');

        $this->assertSame($customer->name, $customer->fresh()->name);
        $this->assertNotSoftDeleted($used);
    }
}
