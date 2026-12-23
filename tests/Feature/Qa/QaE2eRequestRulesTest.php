<?php

namespace Tests\Feature\Qa;

use App\Http\Requests\Core\BranchRequest;
use App\Http\Requests\Core\CountryRequest;
use App\Http\Requests\Inventory\StockEntryRequest;
use App\Models\Core\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Perbaikan temuan uji e2e 21 Desember 2026 (V-04, V-09, V-11).
 */
class QaE2eRequestRulesTest extends TestCase {
    use RefreshDatabase;

    public function test_country_request_does_not_inject_branch_columns(): void {
        $request = CountryRequest::create('/countries', 'POST', ['code' => 'ZZ', 'name' => 'Zeta']);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        $data = $request->validated();

        $this->assertArrayNotHasKey('branch', $data);
        $this->assertArrayNotHasKey('branch_id', $data);
    }

    public function test_stock_entry_transfer_requires_both_warehouses(): void {
        $rules  = (new StockEntryRequest)->rules();
        $errors = Validator::make([
            'date'  => '2026-12-21',
            'type'  => 'item_transfer',
            'items' => [['id' => 'x', 'item' => ['id' => 'a'], 'quantity' => 1, 'unit' => ['id' => 'u']]],
        ], $rules)->errors();

        $this->assertTrue($errors->has('items.0.source_warehouse.id'));
        $this->assertTrue($errors->has('items.0.target_warehouse.id'));
    }

    public function test_branch_code_must_be_unique_for_company_branches(): void {
        Branch::forceCreate(['code' => 'DUP', 'name' => 'Satu', 'is_disabled' => false]);

        $request = new BranchRequest;
        $errors  = Validator::make(['code' => 'DUP'], ['code' => $request->rules()['code']])->errors();

        $this->assertTrue($errors->has('code'));
    }
}
