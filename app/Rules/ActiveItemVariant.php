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
 * dokumen ini tetap diterima, begitu pula varian yang benar-benar ada di dokumen sumbernya, supaya pesanan yang berjalan
 * bisa diselesaikan. Keberadaan datanya diperiksa `ExistsExcludingTrashed`.
 */
class ActiveItemVariant implements DataAwareRule, ValidationRule {
    /** Tautan ke baris dokumen sumber, di baris dokumen ini. */
    private const ROW_SOURCE_KEYS = [
        'referenceable_id', 'referenceable.id', 'source_item_id', 'sales_order_item.id',
        'purchase_order_item.id', 'purchase_order_item_id', 'purchase_receipt_item.id',
        'return_against_item.id', 'return_against_item_id',
    ];

    /** Tautan ke dokumen sumber, di header (baris isian otomatisnya tidak membawa tautan sendiri). */
    private const HEADER_SOURCE_KEYS = ['referenceable_id', 'reference_so.id'];

    /** Tabel baris dokumen sumber => kolom variannya. */
    private const SOURCE_ROWS = [
        'asset_service_consumed_items' => 'item_id',
        'delivery_note_items'          => 'item_id',
        'internal_order_items'         => 'item_id',
        'purchase_invoice_items'       => 'item_id',
        'purchase_order_items'         => 'item_id',
        'purchase_receipt_items'       => 'item_id',
        'purchase_request_items'       => 'item_variant_id',
        'sales_invoice_items'          => 'item_id',
        'sales_order_items'            => 'item_id',
        'work_order_items'             => 'item_variant_id',
    ];

    /** Tabel baris dokumen sumber => [kolom dokumen induk, kolom varian]. */
    private const SOURCE_DOCUMENTS = [
        'asset_service_consumed_items' => ['asset_service_id', 'item_id'],
        'quotation_items'              => ['quotation_id', 'item_id'],
        'sales_order_items'            => ['sales_order_id', 'item_id'],
        'work_order_items'             => ['work_order_id', 'item_variant_id'],
        'work_orders'                  => ['id', 'item_service_id'],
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

        // Varian yang tidak diatur (null) mengikuti barang induknya.
        $disabled = DB::table('item_variants')->join('items', 'items.id', '=', 'item_variants.item_id')
            ->where('item_variants.id', $value)
            ->whereRaw('COALESCE(item_variants.is_disabled, items.is_disabled) = 1')
            ->exists();
        if ($disabled && ! $this->comesFromSource($attribute, $value)) {
            $fail('validation.inactive_item')->translate();
        }
    }

    private function comesFromSource(string $attribute, string $variantId): bool {
        $row = str_contains($attribute, '.item.id') ? (array) data_get($this->data, Str::beforeLast($attribute, '.item.id')) : [];

        $rowIds = $this->sourceIds($row, self::ROW_SOURCE_KEYS);
        foreach ($rowIds === [] ? [] : self::SOURCE_ROWS as $table => $variantColumn) {
            if (DB::table($table)->whereIn('id', $rowIds)->where($variantColumn, $variantId)->exists()) {
                return true;
            }
        }

        $documentIds = $this->sourceIds($this->data, self::HEADER_SOURCE_KEYS);
        foreach ($documentIds === [] ? [] : self::SOURCE_DOCUMENTS as $table => [$parentColumn, $variantColumn]) {
            if (DB::table($table)->whereIn($parentColumn, $documentIds)->where($variantColumn, $variantId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function sourceIds(array $values, array $keys): array {
        return array_values(array_filter(array_map(fn (string $key): mixed => data_get($values, $key), $keys), fn (mixed $id): bool => \is_string($id) && $id !== ''));
    }
}
