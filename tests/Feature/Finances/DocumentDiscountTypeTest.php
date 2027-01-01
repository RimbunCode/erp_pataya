<?php

namespace Tests\Feature\Finances;

use App\Http\Requests\Finances\Rules\AdditionalDiscountRules;
use App\Models\Core\Country;
use App\Models\Core\FormatingSeries;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentDiscountTypeTest extends TestCase {
    use RefreshDatabase;

    public function test_an_unknown_discount_type_is_rejected(): void {
        $validator = Validator::make(['discount_type' => 'rate'], AdditionalDiscountRules::make(new Request));

        $this->assertTrue($validator->errors()->has('discount_type'));
    }

    public function test_the_migration_fills_the_type_of_stored_discounts(): void {
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, FormatingSeries::class, SalesOrder::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        $country  = Country::query()->find('IDN') ?? CountryFactory::new()->create(['code' => 'IDN']);
        $customer = CustomerFactory::new()->create(['country_id' => $country->code]);
        $userId   = User::factory()->create()->id;
        $insert   = function (?string $discountOn, float $rate) use ($customer, $userId): string {
            $id = (string) Str::ulid();
            DB::table('sales_orders')->insert([
                'id'            => $id,
                'code'          => 'SO-' . Str::random(8),
                'date'          => now(),
                'customer_id'   => $customer->id,
                'created_by_id' => $userId,
                'amount'        => 0,
                'discount_on'   => $discountOn,
                'discount_rate' => $rate,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

            return $id;
        };
        $percent = $insert('net_total', 12.5);
        $derived = $insert('net_total', 100 / 3);
        $nominal = $insert('grand_total', 0);
        $none    = $insert(null, 0);

        (require database_path('migrations/2027_01_03_300001_add_discount_type_to_orders_and_invoices.php'))->up();

        $types = DB::table('sales_orders')->pluck('discount_type', 'id');
        $this->assertSame('percentage', $types[$percent]);
        $this->assertSame('amount', $types[$derived]);
        $this->assertSame('amount', $types[$nominal]);
        $this->assertNull($types[$none]);
    }
}
