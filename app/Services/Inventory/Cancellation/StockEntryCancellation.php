<?php

namespace App\Services\Inventory\Cancellation;

use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Services\Finances\PriceCorrections;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use Illuminate\Validation\ValidationException;

/**
 * Pembatalan Stock Entry yang sudah selesai mengembalikan `stocks.quantity` dan `stock_queue` (keputusan pemilik produk
 * 26 Desember 2026). Gudang tujuan: layer yang ditambahkan (layer terakhir pada Stock Ledger Entry dokumen) dikeluarkan.
 * Gudang asal: layer yang diambil (jejak `stock_return_applications`) disisipkan kembali di depan antrean; dokumen lama
 * tanpa jejak memakai kuantitas dan nilai dari Stock Ledger Entry. Jurnal dan Stock Ledger Entry dibereskan hook `Submitable`,
 * jadi ini harus dipanggil sebelum status `canceled` disimpan.
 *
 * Ditolak seluruhnya, sebelum penulisan apa pun, bila stok di gudang tujuan sudah terpakai atau sudah dijanjikan.
 */
final class StockEntryCancellation {
    private const float EPSILON = 0.000001;

    public function __construct(private readonly StockReturnApplications $applications) {}

    public function reverseEffects(StockEntry $stockEntry): void {
        $rows = StockLedgerEntry::query()
            ->where('referenceable_type', StockEntry::class)
            ->where('referenceable_id', $stockEntry->getKey())
            ->orderBy('id')
            ->get();
        if ($rows->isEmpty()) {
            return;
        }

        $stocks = Stock::query()
            ->whereIn('item_variant_id', $rows->pluck('item_id')->unique())
            ->whereIn('warehouse_id', $rows->pluck('warehouse_id')->unique())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Stock $stock): string => "{$stock->item_variant_id}-{$stock->warehouse_id}");

        $state = [];
        $load  = function (Stock $stock) use (&$state): void {
            $state[$stock->id] ??= ['stock' => $stock, 'quantity' => (float) $stock->quantity, 'queue' => (array) ($stock->stock_queue ?? [])];
        };

        // Barang yang masuk dikeluarkan dulu; urutan terbalik dari persetujuan.
        foreach ($rows->where('quantity_change', '>', 0)->reverse() as $row) {
            $stock = $stocks->get("{$row->item_id}-{$row->warehouse_id}") ?? $this->used();
            $load($stock);
            $added                                = (array) $row->stock_queue;
            $layer                                = [...(array) end($added), 'quantity' => (float) $row->quantity_change];
            [$state[$stock->id]['queue'], $short] = StockQueue::remove($state[$stock->id]['queue'], [$layer]);
            if ($short > self::EPSILON) {
                $this->used();
            }
            $state[$stock->id]['quantity'] -= (float) $row->quantity_change;
        }

        $trace = $this->applications->activeFor($stockEntry);
        if ($trace->isNotEmpty()) {
            $byId  = $stocks->keyBy('id');
            $taken = $trace->map(fn (object $row): array => [$byId->get($row->stock_id), (float) $row->stock_quantity, $row->layers]);
        } else {
            $taken = $rows->where('quantity_change', '<', 0)->values()->map(function (StockLedgerEntry $row) use ($stocks): array {
                $quantity = -(float) $row->quantity_change;

                return [$stocks->get("{$row->item_id}-{$row->warehouse_id}"), $quantity, [['rate' => -(float) $row->change_in_stock_value / $quantity, 'quantity' => $quantity]]];
            });
        }

        $prices      = app(PriceCorrections::class);
        $corrections = [];
        foreach ($taken->reverse() as [$stock, $quantity, $layers]) {
            if (! $stock) {
                continue;
            }
            $load($stock);
            // Transfer bukan barang keluar: porsinya tidak pernah masuk koreksi HPP.
            if ($stockEntry->type !== 'item_transfer') {
                [$layers, $repriced] = $prices->repriceIssued($layers, $stock->warehouse_id, (string) $rows->first()->id);
                $corrections         = [...$corrections, ...$repriced];
            }
            $state[$stock->id]['queue'] = StockQueue::restore($state[$stock->id]['queue'], $layers, (float) $stock->rented_quantity);
            $state[$stock->id]['quantity'] += $quantity;
        }

        foreach ($state as ['stock' => $stock, 'quantity' => $quantity]) {
            $committed = (float) $stock->reserved_quantity + (float) $stock->rented_quantity;
            if ($quantity < -self::EPSILON) {
                $this->used();
            }
            if ($quantity + self::EPSILON < $committed && (float) $stock->quantity + self::EPSILON >= $committed) {
                throw ValidationException::withMessages(['status' => __('inventory/stockEntry.cancel_stock_reserved')]);
            }
        }

        foreach ($state as ['stock' => $stock, 'quantity' => $quantity, 'queue' => $queue]) {
            $stock->update(['quantity' => max(0.0, $quantity), 'stock_queue' => array_values($queue)]);
        }

        $prices->reverseIssued($corrections, (string) $stockEntry->getKey());
        $this->applications->markReversed($stockEntry);
    }

    private function used(): never {
        throw ValidationException::withMessages(['status' => __('inventory/stockEntry.cancel_stock_used')]);
    }
}
