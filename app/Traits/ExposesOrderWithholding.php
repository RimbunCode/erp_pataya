<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * `withholding_amount` dokumen order: jumlah pajak potong dari pivot pajak baris (baris order tidak punya kolom
 * `withholding_amount` seperti invoice). Null bila relasi `items` belum dimuat atau tidak ada potongan.
 */
trait ExposesOrderWithholding {
    public function getWithholdingAmountAttribute(): ?float {
        if (! $this->relationLoaded('items')) {
            return null;
        }
        if ($this->items instanceof EloquentCollection) {
            $this->items->loadMissing('taxLines');
        }

        return round((float) $this->items->sum(static function (mixed $item): float {
            if (\is_object($item) && method_exists($item, 'taxLines')) {
                return (float) $item->taxLines->sum('withholding_amount');
            }

            return (float) ($item->withholding_amount ?? 0);
        }), 6) ?: null;
    }

    /**
     * Hook `DataTableColumnSelector::applyAppends()`: baris pajak seluruh dokumen pada daftar dimuat dalam satu kueri.
     *
     * @param  iterable<int, self>  $orders
     * @param  list<string>  $appends
     */
    public static function preloadAppends(iterable $orders, array $appends): void {
        if (! \in_array('withholding_amount', $appends, true)) {
            return;
        }

        EloquentCollection::make($orders)->loadMissing('items.taxLines');
    }
}
