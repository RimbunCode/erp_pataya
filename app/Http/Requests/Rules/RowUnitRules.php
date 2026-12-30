<?php

namespace App\Http\Requests\Rules;

use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use Illuminate\Contracts\Validation\Validator;

/**
 * `items.*.unit.id` harus satuan milik barang baris itu. Faktor konversinya dipakai menghitung qty dan nilai, jadi satuan
 * barang lain menghasilkan angka yang salah.
 */
final class RowUnitRules {
    /**
     * @param  array<int|string, array{0: ?string, 1: ?string}>  $rows  index baris => [id ItemVariant, id ItemUnit]
     */
    public static function validate(Validator $validator, array $rows): void {
        $rows = array_filter($rows, static fn (array $row): bool => filled($row[0]) && filled($row[1]));
        if ($rows === []) {
            return;
        }

        // Id baris hasil sinkron PO berhuruf besar; dibandingkan tanpa beda huruf.
        $items = array_change_key_case(ItemVariant::query()->withTrashed()->whereKey(array_column($rows, 0))->pluck('item_id', 'id')->all());
        $units = array_change_key_case(ItemUnit::query()->whereIn('item_units.id', array_column($rows, 1))->pluck('item_units.item_id', 'item_units.id')->all());
        foreach ($rows as $index => [$variantId, $unitId]) {
            $itemId = $items[strtolower($variantId)] ?? null;
            $owner  = $units[strtolower($unitId)] ?? null;
            if ($itemId !== null && $owner !== null && strcasecmp($owner, $itemId) !== 0) {
                $validator->errors()->add("items.{$index}.unit.id", __('validation.exists', ['attribute' => 'unit']));
            }
        }
    }
}
