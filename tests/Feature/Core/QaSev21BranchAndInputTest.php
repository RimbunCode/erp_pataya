<?php

namespace Tests\Feature\Core;

use App\Http\Requests\Asset\AssetMovementRequest;
use App\Http\Requests\Asset\AssetServiceRequest;
use App\Http\Requests\Core\BranchRequest;
use App\Http\Requests\CRM\OpportunityRequest;
use App\Http\Requests\Inventory\ItemRequest;
use App\Http\Requests\Rules\CustomerBranchRules;
use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Rules\UsableCompanyBranch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

class QaSev21BranchAndInputTest extends TestCase {
    use RefreshDatabase;

    private function passes(mixed $value, object $rule): bool {
        return Validator::make(['branch' => $value], ['branch' => [$rule]])->passes();
    }

    public function test_a_customer_branch_must_belong_to_the_customer_and_be_active(): void {
        $customer = (string) Str::ulid();
        $make     = fn (array $extra) => Branch::factory()->create(['branchable_type' => Customer::class, 'branchable_id' => $customer, ...$extra])->id;
        $active   = $make([]);
        $disabled = $make(['is_disabled' => true]);

        $this->assertTrue($this->passes($active, CustomerBranchRules::make($customer, null, [])[0]));
        $this->assertFalse($this->passes($active, CustomerBranchRules::make((string) Str::ulid(), null, [])[0]));
        $this->assertFalse($this->passes(Branch::factory()->create()->id, CustomerBranchRules::make($customer, null, [])[0]));
        $this->assertFalse($this->passes($disabled, CustomerBranchRules::make($customer, null, [])[0]));
    }

    public function test_a_document_branch_must_be_a_usable_company_branch_unless_unchanged(): void {
        $user  = User::factory()->create();
        $own   = Branch::factory()->create();
        $other = Branch::factory()->create();
        $user->branches()->attach($own->id);
        $this->actingAs($user);
        $address = Branch::factory()->create(['branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);

        $this->assertTrue($this->passes($own->id, new UsableCompanyBranch));
        $this->assertFalse($this->passes($other->id, new UsableCompanyBranch));
        $this->assertFalse($this->passes($address->id, new UsableCompanyBranch));
        $this->assertTrue($this->passes($other->id, new UsableCompanyBranch($other->id)));
    }

    public function test_a_relation_without_an_id_is_rejected(): void {
        $rules = array_intersect_key((new AssetMovementRequest)->rules(), ['items.*.source_location' => true]);

        $this->assertTrue(Validator::make(['items' => [['source_location' => 'teks']]], $rules)->fails());
        $this->assertTrue(Validator::make(['items' => [['source_location' => []]]], $rules)->fails());
        $this->assertTrue(Validator::make(['items' => [['source_location' => null]]], $rules)->passes());
    }

    public function test_null_flags_are_dropped_and_a_zero_quantity_is_rejected(): void {
        $branch = BranchRequest::create('/', 'PUT', ['is_disabled' => null]);
        (new \ReflectionMethod($branch, 'prepareForValidation'))->invoke($branch);
        $this->assertFalse($branch->exists('is_disabled'));

        $rules = array_intersect_key(AssetServiceRequest::create('/', 'POST')->rules(), ['consumedItems.*.quantity' => true]);
        $this->assertTrue(Validator::make(['consumedItems' => [['quantity' => 0.00001]]], $rules)->fails());
    }

    public function test_an_opportunity_value_is_bounded(): void {
        $rules = (new OpportunityRequest)->rules();

        $this->assertTrue(Validator::make(['title' => 'Peluang', 'stage' => 'identified', 'expected_value' => 1000], $rules)->passes());
        $this->assertTrue(Validator::make(['title' => 'Peluang', 'stage' => 'identified', 'expected_value' => 1e30], $rules)->fails());
    }

    public function test_attributes_that_are_not_a_list_do_not_break_the_item_rules(): void {
        foreach ([true, 'teks'] as $value) {
            $rules = ItemRequest::create('/', 'POST', ['attributes' => $value])->rules();

            $this->assertArrayNotHasKey('format_variant', $rules);
            $this->assertTrue(Validator::make(['attributes' => $value], ['attributes' => $rules['attributes']])->fails());
        }
    }
}
