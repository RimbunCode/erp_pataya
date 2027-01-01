<?php

namespace Tests\Feature\Core;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Exceptions\Core\BusinessRuleException;
use App\Http\Requests\Core\UpdateSavedFilterRequest;
use App\Http\Requests\Inventory\AttributeRequest;
use App\Http\Requests\Inventory\ItemAlternativeRequest;
use App\Http\Requests\Inventory\ItemRequest;
use App\Http\Requests\Inventory\ItemVariantRequest;
use App\Http\Requests\Inventory\StockEntryRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Core\SavedFilter;
use App\Models\Inventory\Attribute;
use App\Models\Inventory\Category;
use App\Models\Inventory\ItemAlternative;
use App\Models\User\User;
use App\Services\Asset\AssetServiceService;
use App\Services\Core\FilterEvaluator;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class QaSev21RulesTest extends TestCase {
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function errorKeys(string $class, array $data): array {
        $request   = $class::create('/', 'POST', $data);
        $validator = Validator::make($data, $request->rules());
        if (method_exists($request, 'withValidator')) {
            $request->withValidator($validator);
        }

        return $validator->errors()->keys();
    }

    public function test_numeric_attribute_range_is_limited(): void {
        $base = ['name' => 'Ukuran', 'is_numeric' => true, 'from_range' => 0];

        $this->assertContains('increment', $this->errorKeys(AttributeRequest::class, [...$base, 'to_range' => 100000, 'increment' => 1]));
        $this->assertContains('increment', $this->errorKeys(AttributeRequest::class, [...$base, 'to_range' => 5, 'increment' => 10]));
        $this->assertNotContains('increment', $this->errorKeys(AttributeRequest::class, [...$base, 'to_range' => 10, 'increment' => 1]));
    }

    public function test_the_same_barcode_cannot_be_sent_twice(): void {
        $keys = $this->errorKeys(ItemVariantRequest::class, ['barcodes' => [['barcode' => 'abc'], ['barcode' => 'ABC']]]);

        $this->assertContains('barcodes.0.barcode', $keys);
    }

    public function test_attribute_values_must_be_registered(): void {
        $attribute = Attribute::create(['name' => 'Warna', 'values' => [['id' => 'a', 'value' => 'Merah']]]);
        $check     = function (string $value) use ($attribute): array {
            $request   = ItemRequest::create('/', 'POST', ['attributes' => [['attribute' => ['id' => $attribute->id], 'values' => [$value]]]]);
            $validator = Validator::make([], []);
            (new \ReflectionMethod($request, 'assertAttributeValues'))->invoke($request, $validator);

            return $validator->errors()->keys();
        };

        $this->assertSame([], $check('Merah'));
        $this->assertSame(['attributes.0.values'], $check('Hijau'));
    }

    public function test_a_reversed_alternative_pair_is_rejected(): void {
        $item        = ItemVariantFactory::new()->create();
        $alternative = ItemVariantFactory::new()->create();
        ItemAlternative::create(['item_id' => $item->id, 'alternative_item_id' => $alternative->id, 'two_way' => false]);

        $keys = $this->errorKeys(ItemAlternativeRequest::class, ['item' => ['id' => $alternative->id], 'alternative' => ['id' => $item->id]]);

        $this->assertContains('alternative.id', $keys);
    }

    public function test_item_consumption_needs_its_work_order(): void {
        $this->assertContains('referenceable_id', $this->errorKeys(StockEntryRequest::class, ['type' => 'item_consumption']));
        $this->assertNotContains('referenceable_id', $this->errorKeys(StockEntryRequest::class, ['type' => 'item_issue']));
    }

    public function test_a_saved_filter_name_is_unique_per_user_and_model(): void {
        $user = User::factory()->create();
        $make = fn (string $name) => SavedFilter::create(['user_id' => $user->id, 'model' => Category::class, 'name' => $name, 'filter' => [], 'is_saved' => true]);
        $make('Satu');
        $second  = $make('Dua');
        $request = UpdateSavedFilterRequest::create('/', 'PUT', ['name' => 'Satu']);
        $request->setUserResolver(fn () => $user);
        $request->setRouteResolver(fn () => new class($second)
        {
            public function __construct(private SavedFilter $filter) {}

            public function parameter(string $name, mixed $default = null): mixed {
                return $name === 'savedFilter' ? $this->filter : $default;
            }
        });

        $this->assertContains('name', Validator::make($request->all(), $request->rules())->errors()->keys());
    }

    public function test_matches_on_a_translated_option_column_searches_its_label(): void {
        $vehicle = Category::create(['name' => 'Armada', 'type' => 'vehicle']);
        Category::create(['name' => 'Gudang', 'type' => 'inventory']);
        $query = Category::query();

        (new FilterEvaluator(collect(Category::getColumns(1))->keyBy('name')->all()))->apply($query, [
            'root' => ['k' => 'and', 'c' => ['i1' => ['k' => 'type', 'o' => 'matches', 'v' => 'Vehic']]],
        ]);

        $this->assertSame([$vehicle->id], $query->pluck('id')->all());
    }

    public function test_a_repeated_activity_is_rejected_and_the_first_one_sets_the_start_date(): void {
        $this->actingAs(User::factory()->create());
        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::NEED_CONFIRMATION], 'start_date' => null]);
        $data    = ['action_date' => '2026-12-30 08:00:00', 'status' => FormStatus::IN_PROGRESS->value, 'description' => 'Bongkar'];

        app(AssetServiceService::class)->saveActivity($service, $data);

        $this->assertNotNull($service->fresh()->start_date);
        $this->expectException(BusinessRuleException::class);
        app(AssetServiceService::class)->saveActivity($service->fresh(), $data);
    }
}
