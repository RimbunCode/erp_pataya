<?php

namespace Tests\Feature\Core;

use App\Http\Requests\Asset\AssetCategoryRequest;
use App\Http\Requests\Finances\TaxRequest;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class UniqueNameRulesTest extends TestCase {
    use RefreshDatabase;

    private function insertTax(string $id): void {
        DB::table('taxes')->insert(['id' => $id, 'name' => 'PPN Uji', 'rate' => 11, 'deleted_at' => now()]);
    }

    public function test_tax_name_must_be_unique_including_deleted_rows(): void {
        $this->insertTax('01TAXUJI000000000000000001');

        $rules = (new TaxRequest)->rules();

        $this->assertTrue(Validator::make(['name' => 'PPN Uji'], ['name' => $rules['name']])->fails());
        $this->assertTrue(Validator::make(['name' => 'PPN Lain'], ['name' => $rules['name']])->passes());
    }

    public function test_asset_category_name_has_unique_rule(): void {
        $rules = (new AssetCategoryRequest)->rules();

        $this->assertStringContainsString('unique:', implode('|', array_map('strval', $rules['category_name'])));
    }

    public function test_concurrent_duplicate_is_a_validation_error_not_a_500(): void {
        $this->insertTax('01TAXUJI000000000000000001');

        try {
            $this->insertTax('01TAXUJI000000000000000002');
            $this->fail('indeks unik taxes.name tidak ada');
        } catch (UniqueConstraintViolationException $e) {
            $request = Request::create('/taxes', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
            $status  = app(ExceptionHandler::class)->render($request, $e)->getStatusCode();

            $this->assertSame(422, $status);
        }
    }
}
