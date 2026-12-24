<?php

namespace App\Http\Requests\Inventory;

use Closure;
use Illuminate\Contracts\Validation\Validator;

/**
 * Batas nilai input dokumen inventory, purchase, dan sales agar nilai ekstrem menjadi pesan validasi, bukan galat SQL 500
 * (QA V-27). Tanggal dibatasi rentang kolom `timestamp` (1900 ditolak database); angka dibatasi agar nilai baris dan
 * totalnya muat di kolom jurnal `decimal(20,4)`.
 */
final class InputBounds {
    private const int MAX_TOTAL = 1_000_000_000_000_000;

    /** @var list<string> */
    public const array DATE = ['after_or_equal:1970-01-02', 'before_or_equal:2037-12-31'];

    public const string QUANTITY = 'max:1000000000';
    public const string MONEY    = 'max:1000000000000';

    /** Barang boleh pecahan (T-INV-6), tetapi baris aset tetap minimal satu unit. */
    public static function assertWholeAsset(Validator $validator, int|string $index, mixed $quantity): void {
        if (is_numeric($quantity) && (float) $quantity < 1) {
            $validator->errors()->add("items.{$index}.quantity", __('validation.min.numeric', ['attribute' => __('validation.attributes.quantity'), 'min' => 1]));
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
