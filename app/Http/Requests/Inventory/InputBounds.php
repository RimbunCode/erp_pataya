<?php

namespace App\Http\Requests\Inventory;

use App\Models\Inventory\ItemVariant;
use Closure;
use Illuminate\Contracts\Validation\Validator;

/**
 * Batas nilai input dokumen inventory, purchase, dan sales agar nilai ekstrem menjadi pesan validasi, bukan galat SQL 500
 * (QA V-27). Tanggal dibatasi rentang kolom `timestamp` (1900 ditolak database); angka dibatasi agar nilai baris dan
 * totalnya muat di kolom jurnal `decimal(20,4)`.
 */
final class InputBounds {
    private const int MAX_TOTAL = 1_000_000_000_000_000;

    /** PHP membaca tahun lima digit ("10000-01-01") sebagai tahun 2000, jadi ditolak dari teksnya. */
    public const string LONG_YEAR = '/^\s*\d{5,}[-\/]/';

    /** @var list<string> */
    public const array DATE = ['not_regex:' . self::LONG_YEAR, 'after_or_equal:1970-01-02', 'before_or_equal:2037-12-31'];

    public const string QUANTITY = 'max:1000000000';
    public const string MONEY    = 'max:1000000000000';

    /** Barang boleh pecahan (T-INV-6), tetapi baris aset tetap minimal satu unit. */
    public static function assertWholeAsset(Validator $validator, int|string $index, mixed $quantity): void {
        if (is_numeric($quantity) && (float) $quantity < 1) {
            $validator->errors()->add("items.{$index}.quantity", __('validation.min.numeric', ['attribute' => __('validation.attributes.quantity'), 'min' => 1]));
        }
    }

    /**
     * Barang aset pada dokumen pembelian dicatat per unit, jadi kuantitasnya wajib bilangan bulat minimal satu
     * (keputusan pemilik produk 24 Desember 2026).
     *
     * @param  array<int|string, mixed>  $rows
     */
    public static function assertWholeFixedAssets(Validator $validator, array $rows, string $prefix = 'items'): void {
        $fractional = array_filter($rows, static function (mixed $row): bool {
            $quantity = \is_array($row) ? ($row['quantity'] ?? null) : null;

            return is_numeric($quantity) && ((float) $quantity < 1 || floor((float) $quantity) !== (float) $quantity);
        });
        if ($fractional === []) {
            return;
        }

        // Huruf kecil: MySQL mencocokkan ULID tanpa membedakan huruf, pembandingan di bawah membedakannya.
        $variantIds = array_map(strtolower(...), array_filter(array_map(static fn (array $row): mixed => data_get($row, 'item.id'), $fractional), is_string(...)));
        $assetIds   = ItemVariant::query()->whereKey(array_values($variantIds))->whereRelation('item', 'is_fixed_asset', true)->pluck('id')->map(strtolower(...))->all();
        foreach ($variantIds as $index => $variantId) {
            if (\in_array($variantId, $assetIds, true)) {
                $validator->errors()->add("{$prefix}.{$index}.quantity", __('purchase/bounds.whole_fixed_asset'));
            }
        }
    }

    /** Aturan untuk `items`: jumlah kuantitas x harga (x kurs) semua baris. */
    public static function total(string $priceKey, mixed $exchangeRate = null): Closure {
        return static function (string $attribute, mixed $rows, Closure $fail) use ($priceKey, $exchangeRate): void {
            $total = 0.0;
            foreach ((array) $rows as $row) {
                $quantity = $row['quantity'] ?? null;
                $price    = $row[$priceKey] ?? null;
                if (is_numeric($quantity) && is_numeric($price)) {
                    $total += abs((float) $quantity * (float) $price);
                }
            }
            if ($total * max(1.0, is_numeric($exchangeRate) ? (float) $exchangeRate : 1.0) > self::MAX_TOTAL) {
                $fail(__('purchase/bounds.total_too_large'));
            }
        };
    }
}
