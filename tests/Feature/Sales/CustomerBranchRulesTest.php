<?php

namespace Tests\Feature\Sales;

use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Http\Requests\Rules\CustomerBranchRules;
use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use Database\Factories\Finances\SalesInvoiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CustomerBranchRulesTest extends TestCase {
    use RefreshDatabase;

    #[Test]
    public function a_return_may_keep_the_disabled_branch_of_the_invoice_it_returns(): void {
        $customer = Customer::query()->create(['name' => 'Pelanggan', 'is_disabled' => false]);
        $address  = ['branchable_type' => Customer::class, 'branchable_id' => $customer->id];
        $disabled = Branch::create(['name' => 'Alamat lama', 'code' => 'AL', 'is_disabled' => true, ...$address]);
        $active   = Branch::create(['name' => 'Alamat baru', 'code' => 'AB', ...$address]);
        $invoice  = SalesInvoiceFactory::new()->create(['customer_branch_id' => $disabled->id]);

        $passes = function (Branch $branch, ?string $returnAgainst) use ($customer): bool {
            $data    = ['customer' => ['id' => $customer->id], 'customer_branch' => ['id' => $branch->id], 'return_against' => ['id' => $returnAgainst]];
            $request = SalesInvoiceRequest::create('/', 'POST', $data);
            $request->setContainer(app());

            return Validator::make($data, ['customer_branch.id' => $request->rules()['customer_branch.id']])->passes();
        };

        $this->assertTrue($passes($active, null));
        $this->assertTrue($passes($disabled, $invoice->id));
        $this->assertFalse($passes($disabled, null));
    }

    #[Test]
    public function an_internal_document_needs_an_active_company_branch(): void {
        $customer = Customer::query()->create(['name' => 'Pelanggan', 'is_disabled' => false]);
        $passes   = fn (array $attributes): bool => Validator::make(
            ['id' => $id = Branch::create($attributes)->id],
            ['id' => CustomerBranchRules::company($id, [])],
        )->passes();

        $this->assertTrue($passes(['name' => 'Gudang', 'code' => 'GD']));
        $this->assertFalse($passes(['name' => 'Tutup', 'code' => 'TP', 'is_disabled' => true]));
        $this->assertFalse($passes(['name' => 'Alamat', 'code' => 'AL', 'branchable_type' => Customer::class, 'branchable_id' => $customer->id]));
    }
}
