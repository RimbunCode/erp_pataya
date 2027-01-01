<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Varian (atau barang induknya) yang nonaktif tidak bisa dipakai di baris dokumen baru. Varian yang sudah tersimpan di
 * dokumen ini tetap diterima, begitu pula baris yang berasal dari dokumen sumber, supaya pesanan yang berjalan bisa
 * diselesaikan. Keberadaan datanya diperiksa `ExistsExcludingTrashed`.
 */
class ActiveItemVariant implements DataAwareRule, ValidationRule {
    private const SOURCE_KEYS = [
        'referenceable_id', 'referenceable.id', 'source_item_id', 'sales_order_item.id',
        'purchase_order_item.id', 'purchase_order_item_id', 'purchase_receipt_item.id',
        'return_against_item.id', 'return_against_item_id',
    ];

    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<int, mixed>  $stored  id varian yang sudah tersimpan pada dokumen ini */
    public function __construct(private readonly array $stored = []) {}

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static {
        $this->data = $data;

        return $this;
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        if (! \is_string($value) || \in_array($value, $this->stored, true)) {
            return;
        }

        $row = (array) data_get($this->data, Str::beforeLast($attribute, '.item.id'));
        foreach (self::SOURCE_KEYS as $key) {
            if (filled(data_get($row, $key))) {
                return;
            }
        }

        // Varian yang tidak diatur (null) mengikuti barang induknya.
        $disabled = DB::table('item_variants')->join('items', 'items.id', '=', 'item_variants.item_id')
            ->where('item_variants.id', $value)
            ->whereRaw('COALESCE(item_variants.is_disabled, items.is_disabled) = 1')
            ->exists();
        if ($disabled) {
            $fail('validation.inactive_item')->translate();
        }
    }
}
