<?php

namespace App\Services\Inventory;

use App\Models\Inventory\Category;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use App\Services\Finances\Tax\ItemTaxSelection;
use Illuminate\Support\Collection;

class ItemServices {
    /**
     * Turunkan `type`, `is_fixed_asset`, dan `is_stock_item` dari Category yang dipilih.
     * Kategori jasa (`type = 'service'`) tidak bisa jadi aset tetap, dan aset tetap
     * tidak pernah tercatat sebagai barang stok.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function applyCategoryDerivedFields(array $data, Category $category): array {
        $categoryIsStock        = $category->type != 'service';
        $data['is_fixed_asset'] = $categoryIsStock && ($data['is_fixed_asset'] ?? false);
        $data['is_stock_item']  = $categoryIsStock && ! $data['is_fixed_asset'];
        $data['type']           = $category->type;

        return $data;
    }

    /**
     * Summary of getSku
     *
     * @param  ItemVariant|Item  $item
     */
    public static function getSku(mixed $item, ?array $attributes = null) {
        if ($item->format_variant === null || $item->format_variant === '') {
            return $item->item_code;
        }
        $attributesValues = $item instanceof Item ? $attributes : $item->values->toArray();
        $data             = array_combine(array_column($attributesValues, 'attribute_id'), array_column($attributesValues, 'value'));
        $data['item']     = $item instanceof Item ? $item->code : ($item->item_code ?? $item->item->code);
        $result           = preg_replace_callback('/@\[(.*?)\]\((.*?)\)/', function ($matches) use ($data) {
            $key = $matches[1];
            $id  = $matches[2];

            return $data[$key] ?? ($data[$id] ?? $matches[0]);
        }, $item->format_variant ?? $item->item->format_variant);

        return $result;
    }

    /**
     * Menyinkronkan pajak default penjualan dan pembelian item (Requirement 15.1-15.2): `position` mengikuti urutan
     * pilihan (0 = Pajak Utama). Kunci yang tidak dikirim (null) tidak mengubah default modul itu; array kosong
     * mengosongkannya. Perubahan default tidak menyentuh dokumen yang sudah ada (Requirement 15.6).
     *
     * @param  array<string, mixed>  $data  `default_sales_taxes` dan/atau `default_purchase_taxes` (array objek `{id}`)
     */
    public function syncDefaultTaxes(Item $item, array $data): void {
        foreach (['default_sales_taxes' => 'salesDefaultTaxes', 'default_purchase_taxes' => 'purchaseDefaultTaxes'] as $field => $relation) {
            if (! \array_key_exists($field, $data) || $data[$field] === null) {
                continue;
            }

            $payload = [];
            foreach (ItemTaxSelection::rowTaxIds(['taxes' => $data[$field]]) as $position => $taxId) {
                $payload[$taxId] = ['position' => $position];
            }

            $item->{$relation}()->sync($payload);
            $item->unsetRelation($relation);
        }
    }

    public function sanitizeUoms(?string $defaultUnitId, array $uoms): array {
        if (! $defaultUnitId) {
            return [];
        }

        $unitIds = array_values(array_unique(array_filter([
            ...array_column($uoms, 'id'),
            $defaultUnitId,
        ])));

        /** @var Collection<string, Unit> $units */
        $units = Unit::query()
            ->whereIn('id', $unitIds)
            ->get()
            ->keyBy('id');

        $defaultUnit = $units->get($defaultUnitId);
        if (! $defaultUnit) {
            return [];
        }

        $defaultGroup          = $this->normalizeUnitGroup($defaultUnit->getRawOriginal('group'));
        $primaryNonOthersGroup = $defaultGroup;
        $normalizedUoms        = [];

        foreach ($uoms as $uom) {
            $unitId = $uom['id'] ?? null;
            if (! \is_string($unitId)) {
                continue;
            }

            $unit = $units->get($unitId);
            if (! $unit) {
                continue;
            }

            $unitGroup = $this->normalizeUnitGroup($unit->getRawOriginal('group'));
            if (! $primaryNonOthersGroup && $unitGroup) {
                $primaryNonOthersGroup = $unitGroup;
            }

            $normalizedUoms[$unitId] = [
                'id'                     => $unitId,
                'conversion_factor'      => $this->normalizeConversionFactor($uom['conversion_factor'] ?? null),
                'isManual'               => array_key_exists('isManual', $uom) ? (bool) $uom['isManual'] : null,
                'generatedByDefaultUnit' => array_key_exists('generatedByDefaultUnit', $uom) ? (bool) $uom['generatedByDefaultUnit'] : null,
            ];
        }

        $filteredUoms = [];
        foreach ($normalizedUoms as $unitId => $uom) {
            $unit = $units->get($unitId);
            if (! $unit) {
                continue;
            }

            $unitGroup = $this->normalizeUnitGroup($unit->getRawOriginal('group'));
            $isDefault = $unitId === $defaultUnitId;
            $isOthers  = $unitGroup === null;
            $inPrimary = $primaryNonOthersGroup && $unitGroup === $primaryNonOthersGroup;

            if (! ($isDefault || $isOthers || $inPrimary)) {
                continue;
            }

            $filteredUoms[$unitId] = $uom;
        }

        if (! \array_key_exists($defaultUnitId, $filteredUoms)) {
            $filteredUoms = [
                $defaultUnitId => [
                    'id'                     => $defaultUnitId,
                    'conversion_factor'      => $this->normalizeConversionFactor($defaultUnit->conversion_factor),
                    'isManual'               => false,
                    'generatedByDefaultUnit' => true,
                ],
                ...$filteredUoms,
            ];
        }

        return array_values($filteredUoms);
    }

    public function resolveDefaultUnitConversionFactor(?string $defaultUnitId, array $uoms): ?float {
        if (! $defaultUnitId) {
            return null;
        }

        $defaultUom = collect($uoms)->first(fn ($uom) => ($uom['id'] ?? null) === $defaultUnitId);

        if ($defaultUom) {
            return $this->normalizeConversionFactor($defaultUom['conversion_factor'] ?? null);
        }

        $fallback = Unit::query()
            ->where('id', $defaultUnitId)
            ->value('conversion_factor');

        return $this->normalizeConversionFactor($fallback);
    }

    public function updateUom(Item $item, array $uoms) {
        Unit::whereIn('id', array_column($uoms, 'id'))->update(['have_transactions' => 1]);
        foreach ($uoms as $order => $uom) {
            $item->uom()->updateOrCreate([
                'unit_id' => $uom['id'],
            ], [
                'order'                     => $order,
                'is_default'                => $uom['id'] === $item->default_unit_id,
                'conversion_factor'         => $this->normalizeConversionFactor($uom['conversion_factor'] ?? null),
                'is_manual'                 => \array_key_exists('isManual', $uom) ? (bool) $uom['isManual'] : null,
                'generated_by_default_unit' => \array_key_exists('generatedByDefaultUnit', $uom) ? (bool) $uom['generatedByDefaultUnit'] : null,
            ]);
        }
        foreach ($item->uom as $uom) {
            if (! \in_array($uom->unit_id, array_column($uoms, 'id'))) {
                $uom->delete();
            }
        }
    }

    private function normalizeUnitGroup(mixed $group): ?string {
        if ($group === null || $group === '' || $group === 'Others') {
            return null;
        }

        return (string) $group;
    }

    private function normalizeConversionFactor(mixed $value): ?float {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }

    public function updateVariants(Item $item, string $formatVariants, array $attributes) {
        if (isset($attributes) && \count($attributes) > 0) {
            if (isset($formatVariants)) {
                $attribute_map              = array_column(array_column($attributes, 'attribute'), 'id', 'name');
                $attribute_map['Item Code'] = 'item';

                // Ganti format menggunakan regex
                $formatVariants = preg_replace_callback('/\{([^}]+)\}/', function ($matches) use ($attribute_map) {
                    $name = $matches[1];

                    return isset($attribute_map[$name]) ? "@[$name]({$attribute_map[$name]})" : $matches[0];
                }, $formatVariants);
            }
            $previous = $item->attributes()->get()->pluck('values', 'attribute_id')->all();
            foreach ($attributes as $attribute) {
                $item->attributes()->updateOrCreate([
                    'attribute_id' => $attribute['attribute']['id'],
                ], [
                    'values' => $attribute['values'],
                ]);
            }
            $attributeIds = array_column(
                array_column($attributes, 'attribute'),
                'id',
            );
            foreach ($item->attributes as $attribute) {
                if (
                    ! \in_array(
                        $attribute->attribute_id,
                        $attributeIds,
                    )
                ) {
                    $attribute->delete();
                }
            }
            $dataVariants = ItemVariant::with('values')->where('item_id', $item->id)->get();
            $this->generateVariants($dataVariants, $item, $attributes);
            $this->syncRemovedValues($item, array_column(array_map(fn (array $row) => [$row['attribute']['id'], $row['values']], $attributes), 1, 0), $previous);
        } else {
            $item->attributes()->delete();
            $this->syncRemovedValues($item, [], []);
            $itemVariant = ItemVariant::updateOrCreate([
                'item_id'        => $item->id,
                'format_variant' => null,
            ], [
                'code'              => $item->code,
                'item_code'         => $item->code,
                'item_name'         => $item->name,
                'category_id'       => $item->category_id,
                'default_unit_id'   => $item->default_unit_id,
                'is_stock_item'     => $item->is_stock_item,
                'type'              => $item->type,
                'conversion_factor' => $item->conversion_factor,
            ]);

            return $itemVariant;
        }
    }

    /**
     * Merapikan varian yang tidak cocok lagi dengan atribut barang (keputusan pemilik produk 1 Januari 2027). Yang belum
     * pernah dipakai dihapus. Yang sudah dipakai: nilainya dilepas = dinonaktifkan; barang hanya diberi atribut baru =
     * dibiarkan. Nilai yang dipasang lagi mengaktifkan varian lamanya; varian yang dinonaktifkan pengguna tidak
     * disentuh oleh simpan biasa.
     *
     * @param  array<string, array<int, mixed>>  $current  attribute_id => nilai yang kini terpasang
     * @param  array<string, array<int, mixed>|null>  $previous  attribute_id => nilai sebelum disimpan
     */
    private function syncRemovedValues(Item $item, array $current, array $previous): void {
        $has = fn (array $map, object $row): bool => \in_array((string) $row->value, array_map(strval(...), (array) ($map[$row->attribute_id] ?? [])), true);

        foreach (ItemVariant::with('values')->where('item_id', $item->id)->get() as $variant) {
            $valuesAttached = $variant->values->every(fn ($row) => $has($current, $row));
            $lacksAttribute = $variant->values->unique('attribute_id')->count() < \count($current);

            if ($valuesAttached && ($variant->have_transactions || ! $lacksAttribute)) {
                if ($variant->is_disabled && ! $variant->values->every(fn ($row) => $has($previous, $row))) {
                    // null = keadaan bawaan varian (tidak diatur).
                    $variant->update(['is_disabled' => null]);
                }
            } elseif ($variant->have_transactions) {
                $variant->update(['is_disabled' => true]);
            } else {
                $variant->values()->delete();
                $variant->barcodes()->delete();
                $variant->delete();
            }
        }
    }

    private function generateVariants($variants, Item $item, array $attributes, array $prefix = []) {
        if (! $attributes) {
            // Cocokkan pasangan atribut => nilai, bukan nilainya saja: dua atribut boleh punya nilai yang sama.
            $wanted  = array_column($prefix, 'value', 'attribute_id');
            $variant = $variants->first(fn ($variant) => $variant->values->count() === \count($prefix)
                && $variant->values->pluck('value', 'attribute_id')->all() == $wanted);

            if (! $variant) {
                // Varian rusak dari simpan ulang lama (INV-1): baris nilainya memuat atribut ganda, kodenya masih benar.
                // Pakai ulang dan ganti barisnya, supaya tidak lahir varian berkode sama.
                $variant = $variants->first(fn ($variant) => $variant->values->count() > $variant->values->unique('attribute_id')->count()
                    && $variant->values->every(fn ($row) => ($wanted[$row->attribute_id] ?? null) == $row->value)
                    && $variant->code === static::getSku($item, $prefix));
                $variant?->values()->delete();
                // Koleksi di memori ikut dikosongkan, supaya varian yang sama tidak dipulihkan dua kali.
                $variant?->setRelation('values', $variant->values()->getModel()->newCollection());
            }
            if (! $variant) {
                $variant = ItemVariant::create([
                    'item_id'           => $item->id,
                    'code'              => static::getSku($item, $prefix),
                    'item_code'         => $item->code,
                    'item_name'         => $item->name,
                    'format_variant'    => $item->format_variant,
                    'category_id'       => $item->category_id,
                    'default_unit_id'   => $item->default_unit_id,
                    'is_stock_item'     => $item->is_stock_item,
                    'type'              => $item->type,
                    'conversion_factor' => $item->conversion_factor,
                ]);
                foreach ($prefix as $attribute) {
                    $variant->values()->create([
                        ...$attribute,
                    ]);
                }

                return;
            } else {
                $variant->update([
                    'format_variant'    => $item->format_variant,
                    'code'              => static::getSku($item, $prefix),
                    'item_code'         => $item->code,
                    'item_name'         => $item->name,
                    'category_id'       => $item->category_id,
                    'default_unit_id'   => $item->default_unit_id,
                    'is_stock_item'     => $item->is_stock_item,
                    'type'              => $item->type,
                    'conversion_factor' => $item->conversion_factor,
                ]);
            }
            foreach ($prefix as $attribute) {
                $variant->values()->updateOrCreate(['attribute_id' => $attribute['attribute_id']], [
                    ...$attribute,
                ]);
            }

            // $sku = $item->code . '-' . implode('-', \array_column($prefix, 'value'));
            return;
        }
        $currentAttributes = array_shift($attributes);
        foreach ($currentAttributes['values'] as $value) {
            $this->generateVariants(
                $variants,
                $item,
                $attributes,
                [
                    ...$prefix,
                    [
                        'attribute_id'   => $currentAttributes['attribute']['id'],
                        'attribute_name' => $currentAttributes['attribute']['name'],
                        'value'          => $value,
                    ],
                ],
            );
        }
    }

    public function updateBarcodes(?ItemVariant $variant, array $barcodes) {
        if (! $variant) {
            return;
        }

        $keptIds = [];

        $unitIds = \array_filter(\array_map(fn ($barcode) => $barcode['basic_unit']['id'] ?? null, $barcodes), fn ($barcode) => $barcode != null);

        $uomIds = $variant
            ->uoms()
            ->whereIn('unit_id', $unitIds)
            ->get()
            ->mapWithKeys(fn ($uom) => [$uom->unit_id => $uom->id]);
        $existingBarcodes = $variant->barcodes()->get();
        $existingById     = $existingBarcodes->keyBy('id');
        $existingByCode   = $existingBarcodes->keyBy('barcode');

        foreach ($barcodes as $barcode) {
            $unitId  = $barcode['basic_unit']['id'];
            $payload = [
                'barcode'      => $barcode['barcode'],
                'unit_id'      => $unitId,
                'item_unit_id' => $uomIds[$unitId] ?? null,
            ];

            if (! empty($barcode['id'])) {
                $barcodeModel = $existingById->get($barcode['id']);
                if ($barcodeModel) {
                    $barcodeModel->update($payload);
                    $keptIds[] = $barcodeModel->id;
                }

                continue;
            }

            $model = $existingByCode->get($barcode['barcode']);
            if ($model) {
                $model->update($payload);
            } else {
                $model = $variant->barcodes()->create($payload);
            }
            $keptIds[] = $model->id;
        }

        if (\count($keptIds)) {
            $variant->barcodes()->whereNotIn('id', $keptIds)->delete();
        } else {
            // kosongkan semua jika input kosong
            $variant->barcodes()->delete();
        }
    }
}
