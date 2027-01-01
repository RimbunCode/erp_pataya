<?php

namespace Tests\Feature\Inventory;

use App\Http\Requests\Inventory\ItemRequest;
use Database\Factories\Inventory\AttributeFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V-25: format varian yang diketik sebagai teks menghasilkan SKU berbeda; dua SKU sama ditolak. */
class ItemVariantFormatRequestTest extends TestCase {
    use RefreshDatabase;

    private function request(string $format, array $values): ItemRequest {
        $request = ItemRequest::create('/items', 'POST', [
            'format_variant' => $format,
            'attributes'     => [['attribute' => ['id' => 'attr-1', 'name' => 'Warna'], 'values' => $values]],
        ]);
        $request->setContainer($this->app);
        (fn () => $this->prepareForValidation())->call($request);

        return $request;
    }

    public function test_typed_placeholders_become_mentions_and_keep_existing_mentions(): void {
        $this->assertSame('@[Item Code](item)-@[Warna](attr-1)', $this->request('{Item Code}-{Warna}', ['Merah'])->input('format_variant'));
        $this->assertSame('@[Item Code](item)-{Asal}', $this->request('@[Item Code](item)-{Asal}', ['Merah'])->input('format_variant'));
    }

    public function test_validator_rejects_duplicate_skus_on_format_variant(): void {
        AttributeFactory::new()->create(['id' => 'attr-1', 'name' => 'Warna', 'values' => [['value' => 'Merah'], ['value' => 'Biru']]]);
        $errors = function (array $values): array {
            $request   = $this->request('{Item Code}-{Warna}', $values);
            $validator = validator($request->all(), []);
            $request->withValidator($validator);

            return $validator->errors()->keys();
        };

        $this->assertSame([], $errors(['Merah', 'Biru']));
        $this->assertSame(['format_variant'], $errors(['Merah', 'Merah']));
        $this->assertSame(['attributes.0.values'], $errors(['Ungu']));
    }

    public function test_duplicate_skus_are_detected(): void {
        $duplicate = fn (ItemRequest $request): bool => (fn () => $this->producesDuplicateSku())->call($request);

        $this->assertFalse($duplicate($this->request('{Item Code}-{Warna}', ['Merah', 'Biru'])));
        $this->assertTrue($duplicate($this->request('{Item Code}-{Warna}', ['Merah', 'merah'])));
    }
}
