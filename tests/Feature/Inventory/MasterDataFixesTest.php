<?php

namespace Tests\Feature\Inventory;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Http\Requests\Inventory\ItemRequest;
use App\Http\Requests\Inventory\ItemVariantRequest;
use App\Http\Requests\Inventory\WarehouseRequest;
use App\Models\Inventory\Attribute;
use App\Models\Inventory\Category;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MasterDataFixesTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        // `have_transactions` dibuat `initPermissions()`, bukan migrasi.
        Item::initPermissions();
        ItemVariant::initPermissions();
        Unit::initPermissions();
    }

    public function test_a_numeric_attribute_keeps_the_value_zero(): void {
        $attribute         = new Attribute;
        $attribute->values = [['id' => 'a', 'value' => 0], ['id' => 'b', 'value' => 1], ['id' => 'c', 'value' => '']];

        $this->assertSame([0, 1], array_column($attribute->values, 'value'));
    }

    public function test_the_stored_image_id_sent_back_by_the_edit_form_is_ignored(): void {
        $request = ItemRequest::create('/', 'PUT', ['name' => 'Barang', 'image' => '01abc']);
        (new \ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

        $this->assertArrayNotHasKey('image', $request->all());
    }

    public function test_variant_barcodes_are_validated_on_the_unit_sent_by_the_form(): void {
        $unit = Unit::create(['code' => 'PCS', 'name' => 'Pieces', 'conversion_factor' => 1]);
        $data = ['barcodes' => [['barcode' => '899123', 'basic_unit' => ['id' => $unit->id]]]];

        $validator = Validator::make($data, (new ItemVariantRequest)->rules());

        $this->assertSame($unit->id, $validator->validate()['barcodes'][0]['basic_unit']['id']);
    }

    public function test_an_item_whose_variant_has_transactions_cannot_be_deleted(): void {
        $variant = ItemVariantFactory::new()->create();
        DB::table('item_variants')->where('id', $variant->id)->update(['have_transactions' => true]);
        DB::table('items')->where('id', $variant->item_id)->update(['have_transactions' => false]);

        $this->assertTrue(Item::query()->findOrFail($variant->item_id)->variantsHaveTransactions());
        $this->expectException(ValidationException::class);
        Item::query()->findOrFail($variant->item_id)->delete();
    }

    public function test_updating_a_variant_without_barcodes_keeps_them_and_an_empty_list_clears_them(): void {
        $variant = ItemVariantFactory::new()->create();
        $variant->barcodes()->create(['barcode' => '899000']);
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $permissions = [ItemVariant::class => [0 => [['model' => ItemVariant::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]];
        $this->actingAs(User::factory()->create())->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0']);

        $this->put(route('itemVariants.update', $variant), ['description' => 'Baru'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, $variant->barcodes()->count());

        $this->put(route('itemVariants.update', $variant), ['barcodes' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $variant->barcodes()->count());
    }

    public function test_a_warehouse_keeps_its_inactive_person_in_charge_on_save(): void {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['status' => 'inactive']);
        $request = WarehouseRequest::create('/warehouses/x', 'PUT');
        $route   = (new Route('PUT', '/warehouses/{warehouse}', fn () => null))->bind($request);
        $route->setParameter('warehouse', (new Warehouse)->forceFill(['user_id' => $user->id]));
        $request->setRouteResolver(fn () => $route);

        $validator = Validator::make(['pic' => ['id' => $user->id]], ['pic.id' => $request->rules()['pic.id']]);

        $this->assertTrue($validator->passes());
    }

    public function test_the_flag_migration_recalculates_an_existing_item(): void {
        $variant = ItemVariantFactory::new()->create();
        DB::table('items')->where('id', $variant->item_id)->update(['have_transactions' => true]);

        (require database_path('migrations/2026_12_31_200002_recalculate_item_have_transactions.php'))->up();

        $this->assertFalse((bool) DB::table('items')->where('id', $variant->item_id)->value('have_transactions'));
    }

    public function test_the_default_unit_stays_locked_when_a_variant_has_transactions(): void {
        $old      = Unit::create(['code' => 'PCS', 'name' => 'Pieces', 'conversion_factor' => 1]);
        $new      = Unit::create(['code' => 'BOX', 'name' => 'Box', 'conversion_factor' => 1]);
        $category = Category::create(['name' => 'Barang', 'type' => 'item']);
        $variant  = ItemVariantFactory::new()->create();
        DB::table('item_variants')->where('id', $variant->id)->update(['have_transactions' => true]);
        DB::table('items')->where('id', $variant->item_id)->update(['default_unit_id' => $old->id, 'have_transactions' => false]);
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $permissions = [Item::class => [0 => [['model' => Item::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]];

        $this->actingAs(User::factory()->create())
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
            ->put(route('items.update', $variant->item_id), [
                'code'         => 'BRG-1', 'name' => 'Barang', 'category' => ['id' => $category->id],
                'default_unit' => ['id' => $new->id], 'uoms' => [['id' => $old->id, 'conversion_factor' => 1]],
            ])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($old->id, Item::query()->findOrFail($variant->item_id)->default_unit_id);
    }

    public function test_can_delete_of_a_list_loads_variants_once(): void {
        // Tanpa ini factory memakai ulang barang yang sudah ada, sehingga ketiganya varian satu barang.
        $variants = ItemVariantFactory::new()->count(3)->state(fn (): array => ['item_id' => ItemFactory::new()->create()->id])->create();
        DB::table('item_variants')->where('id', $variants[0]->id)->update(['have_transactions' => true]);
        DB::table('items')->update(['have_transactions' => false]);

        DB::enableQueryLog();
        $items = Item::query()->get();
        $flags = $items->mapWithKeys(fn (Item $item): array => [$item->id => $item->canDelete()]);
        $reads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'item_variants'));
        DB::disableQueryLog();

        $this->assertCount(1, $reads);
        $this->assertFalse($flags[$variants[0]->item_id]);
        $this->assertTrue($flags[$variants[1]->item_id]);
        $this->assertArrayNotHasKey('used_variants', $items->first()->toArray());
    }
}
