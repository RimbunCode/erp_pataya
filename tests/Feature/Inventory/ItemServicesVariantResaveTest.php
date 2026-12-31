<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Services\Inventory\ItemServices;
use Database\Factories\Inventory\AttributeFactory;
use Database\Factories\Inventory\ItemFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * INV-1: menyimpan ulang barang ber-atribut 2+ tidak boleh mengubah nilai varian atau menambah varian.
 */
class ItemServicesVariantResaveTest extends TestCase {
    use RefreshDatabase;

    /**
     * @return array{0: Item, 1: string, 2: array<int, array<string, mixed>>}
     */
    private function makeItemWithTwoAttributes(): array {
        $attributes = [];
        // Nilai kedua atribut sengaja sama.
        foreach (['Depan', 'Belakang'] as $name) {
            $attribute    = AttributeFactory::new()->create(['name' => $name]);
            $attributes[] = ['attribute' => ['id' => $attribute->id, 'name' => $name], 'values' => ['10', '20']];
        }

        $format = "@[Item Code](item)-@[Depan]({$attributes[0]['attribute']['id']})-@[Belakang]({$attributes[1]['attribute']['id']})";

        return [ItemFactory::new()->create(['format_variant' => $format]), $format, $attributes];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function snapshot(Item $item): array {
        return ItemVariant::with('values')->where('item_id', $item->id)->get()
            ->mapWithKeys(fn (ItemVariant $variant): array => [
                $variant->id . ' ' . $variant->code => $variant->values->pluck('value', 'attribute_id')->sortKeys()->all(),
            ])
            ->sortKeys()
            ->all();
    }

    #[Test]
    public function simpan_ulang_tidak_mengubah_varian(): void {
        [$item, $format, $attributes] = $this->makeItemWithTwoAttributes();
        $service                      = new ItemServices;

        $service->updateVariants($item, $format, $attributes);
        $first = $this->snapshot($item);
        $service->updateVariants($item->fresh(), $format, $attributes);
        $service->updateVariants($item->fresh(), $format, $attributes);

        $this->assertCount(4, $first);
        $this->assertSame($first, $this->snapshot($item));
    }

    #[Test]
    public function varian_rusak_dipulihkan_tanpa_varian_ganda(): void {
        [$item, $format, $attributes] = $this->makeItemWithTwoAttributes();
        $service                      = new ItemServices;
        $service->updateVariants($item, $format, $attributes);
        $healthy = $this->snapshot($item);

        // Bentuk kerusakan lama: semua baris nilai berisi atribut terakhir.
        foreach (ItemVariant::with('values')->where('item_id', $item->id)->get() as $variant) {
            $last = $variant->values->firstWhere('attribute_id', $attributes[1]['attribute']['id']);
            $variant->values->each(fn ($row) => $row->update($last->only(['attribute_id', 'attribute_name', 'value'])));
        }

        $service->updateVariants($item->fresh(), $format, $attributes);

        $this->assertSame($healthy, $this->snapshot($item));
    }
}
