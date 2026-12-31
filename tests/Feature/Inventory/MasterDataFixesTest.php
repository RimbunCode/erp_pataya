<?php

namespace Tests\Feature\Inventory;

use App\Http\Requests\Inventory\ItemRequest;
use App\Http\Requests\Inventory\ItemVariantRequest;
use App\Models\Inventory\Attribute;
use App\Models\Inventory\Item;
use App\Models\Inventory\Unit;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MasterDataFixesTest extends TestCase {
    use RefreshDatabase;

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

        $this->expectException(ValidationException::class);
        Item::query()->findOrFail($variant->item_id)->delete();
    }
}
