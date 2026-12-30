<?php

namespace App\Services\Inventory;

use App\Models\Inventory\Stock;
use App\Models\Model;
use Illuminate\Support\Collection;

/** `incomings` (PO) atau `reservations` (SO) milik pesanan saat gudang satu barisnya berubah. */
class OrderStockHold {
    /**
     * Pegangan kedua gudang disetel ulang ke sisa baris pesanan di gudang itu. Baris penerimaan/pengiriman yang sudah
     * ada dicatat melepas sebanyak kuantitasnya, supaya pembatalannya mengembalikan pegangan ke gudang baru.
     * Pesanan yang tidak memegang apa pun (belum diajukan, batal) tidak disentuh.
     *
     * @param  Model  $line  baris pesanan, sudah berisi gudang baru
     * @param  string  $type  `incomings` | `reservations`
     * @param  Collection<int, Model>  $fulfilments  baris penerimaan/pengiriman berlaku atas baris itu
     */
    public static function move(Model $order, Model $line, string $type, string $warehouseColumn, ?string $fromWarehouseId, string $doneColumn, Collection $fulfilments, string $releasedColumn): void {
        $toWarehouseId = $line->{$warehouseColumn};
        if ($fromWarehouseId === $toWarehouseId) {
            return;
        }

        $stocks = Stock::query()
            ->where('item_variant_id', $line->item_id)
            ->whereIn('warehouse_id', [$fromWarehouseId, $toWarehouseId])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $held = fn (Stock $stock): float => (float) (((array) ($stock->details[$type] ?? []))[$order->code] ?? 0);
        if ($stocks->sum($held) <= 0) {
            return;
        }

        foreach ($stocks as $stock) {
            $remaining = $order->items()
                ->where('item_id', $line->item_id)
                ->where($warehouseColumn, $stock->warehouse_id)
                ->get()
                // Baris aset tidak pernah direservasi dan pengirimannya tidak melepas reservasi.
                ->filter(fn (Model $row): bool => blank($row->getAttributes()['asset_id'] ?? null))
                ->sum(fn (Model $row): float => max(0.0, (float) $row->quantity - (float) $row->{$doneColumn}) * (float) ($row->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1));
            $delta = round($remaining - $held($stock), 6);
            if ($delta != 0.0) {
                $stock->updateDetails($delta > 0 ? 'increment' : 'decrement', $type, $order->code, abs($delta));
            }
        }

        $factor = (float) ($stocks->firstWhere('warehouse_id', $toWarehouseId)?->conversion_factor ?: 1);
        foreach ($fulfilments as $row) {
            // getOriginal: `quantity` di memori sudah bersih dari retur (EffectiveLines).
            $row->newQuery()->whereKey($row->getKey())->update([
                $releasedColumn => (float) $row->getOriginal('quantity') * (float) ($row->conversion_factor ?: 1) / $factor,
            ]);
        }
    }
}
