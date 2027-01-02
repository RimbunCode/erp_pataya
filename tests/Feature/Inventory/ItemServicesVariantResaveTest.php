<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Services\Inventory\ItemServices;
use Database\Factories\Inventory\AttributeFactory;
use Database\Factories\Inventory\ItemFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    #[Test]
    public function simpan_ulang_meneruskan_faktor_konversi_ke_varian_lama(): void {
        [$item, $format, $attributes] = $this->makeItemWithTwoAttributes();
        $service                      = new ItemServices;
        $service->updateVariants($item, $format, $attributes);
        DB::table('items')->where('id', $item->id)->update(['conversion_factor' => 12]);

        $service->updateVariants($item->fresh(), $format, $attributes);

        $this->assertSame([12.0], ItemVariant::where('item_id', $item->id)->pluck('conversion_factor')->map(fn ($factor) => (float) $factor)->unique()->values()->all());
    }

    /** Keputusan 1 Januari 2027 (INV-18): nilai dilepas, varian terpakai dinonaktifkan, yang belum terpakai dihapus. */
    #[Test]
    public function nilai_yang_dilepas_menonaktifkan_atau_menghapus_variannya(): void {
        $this->ensureUsageColumn();
        [$item, $format, $attributes] = $this->makeItemWithTwoAttributes();
        $service                      = new ItemServices;
        $service->updateVariants($item, $format, $attributes);
        $variants = ItemVariant::where('item_id', $item->id)->get()->keyBy('code');
        $used     = $variants->first(fn (ItemVariant $variant) => str_ends_with($variant->code, '-20-10'));
        $unused   = $variants->first(fn (ItemVariant $variant) => str_ends_with($variant->code, '-20-20'));
        $manual   = $variants->first(fn (ItemVariant $variant) => str_ends_with($variant->code, '-10-10'));
        DB::table('item_variants')->where('id', $used->id)->update(['have_transactions' => true]);
        $manual->update(['is_disabled' => true]);

        $removed              = $attributes;
        $removed[0]['values'] = ['10'];
        $service->updateVariants($item->fresh(), $format, $removed);

        $this->assertTrue($used->fresh()->is_disabled);
        $this->assertSoftDeleted($unused);

        $service->updateVariants($item->fresh(), $format, $attributes);

        $this->assertNull($used->fresh()->is_disabled);
        $this->assertTrue($manual->fresh()->is_disabled);
    }

    /** Atribut baru: varian lama yang belum terpakai dihapus, yang terpakai tetap aktif; begitu pula varian dasar. */
    #[Test]
    public function atribut_baru_menghapus_varian_lama_yang_belum_terpakai(): void {
        $this->ensureUsageColumn();
        [$item, $format, $attributes] = $this->makeItemWithTwoAttributes();
        $service                      = new ItemServices;
        $base                         = $service->updateVariants($item, '', []);
        $service->updateVariants($item->fresh(), $format, [$attributes[0]]);
        $this->assertSoftDeleted($base);

        $variants = ItemVariant::with('values')->where('item_id', $item->id)->get();
        $this->assertCount(2, $variants);
        [$used, $unused] = [$variants->first(), $variants->last()];
        DB::table('item_variants')->where('id', $used->id)->update(['have_transactions' => true]);

        $service->updateVariants($item->fresh(), $format, $attributes);

        $this->assertSoftDeleted($unused);
        $this->assertNotSoftDeleted($used);
        $this->assertNotTrue($used->fresh()->is_disabled);
        $this->assertSame(5, ItemVariant::where('item_id', $item->id)->count());
    }

    /** Kolom ini dibuat `initPermissions()` saat seeding, tidak ada di skema migrasi. */
    private function ensureUsageColumn(): void {
        if (! Schema::hasColumn('item_variants', 'have_transactions')) {
            Schema::table('item_variants', fn (Blueprint $table) => $table->boolean('have_transactions')->default(false));
        }
    }

    /** Baris nilai milik varian sendiri bukan pemakaian; tanpa ini tidak ada varian yang bisa dihapus. */
    #[Test]
    public function melepas_semua_atribut_menghapus_varian_yang_belum_terpakai(): void {
        [$item, $format, $attributes] = $this->makeItemWithTwoAttributes();
        $service                      = new ItemServices;
        $service->updateVariants($item, $format, $attributes);

        $service->updateVariants($item->fresh(), '', []);

        $this->assertSame([null], ItemVariant::where('item_id', $item->id)->pluck('format_variant')->all());
    }
}
