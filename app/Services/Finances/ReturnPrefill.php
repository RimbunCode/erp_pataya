<?php

namespace App\Services\Finances;

use App\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Isian awal form retur faktur: hanya sisa yang belum diretur (PUR-12). */
final class ReturnPrefill {
    /**
     * @param  Collection<int, Model>  $items  baris faktur asal
     * @return Collection<int, array<string, mixed>>
     */
    public static function items(Collection $items): Collection {
        return $items->filter(fn ($item) => (float) $item->unreturned_quantity > 0)
            ->map(fn ($item) => [
                ...$item->toArray(),
                'id'                     => Utils::generateRandom(5),
                'return_against_item_id' => $item->id,
                'quantity'               => $item->unreturned_quantity,
                'basic_amount'           => round((float) $item->basic_amount * self::ratio($item), 2),
            ])->values();
    }

    /**
     * Diskon nominal dokumen sebanding dengan nilai baris yang masih bisa diretur.
     *
     * @param  Collection<int, Model>  $items
     */
    public static function discountAmount(mixed $amount, Collection $items): mixed {
        $total     = (float) $items->sum(fn ($item) => (float) $item->basic_amount);
        $remaining = (float) $items->sum(fn ($item) => (float) $item->basic_amount * self::ratio($item));

        return $total > 0 && $remaining < $total ? round((float) $amount * $remaining / $total, 2) : $amount;
    }

    private static function ratio(object $item): float {
        return (float) $item->quantity > 0 ? (float) $item->unreturned_quantity / (float) $item->quantity : 0.0;
    }
}
