<?php

namespace Tests\Feature\Sales;

use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Sales\Customer;
use App\Services\Sales\CustomerService;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
