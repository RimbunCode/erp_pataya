<?php

namespace App\Services\Inventory\Returns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jejak penerapan retur Delivery Note dan Purchase Receipt (tabel `stock_return_applications`): satu baris per baris retur
 * dengan efek yang benar-benar diterapkan saat persetujuan. Pembatalan retur membaca jejak ini dan membaliknya persis
 * (lihat `DeliveryNoteCancellation` dan `PurchaseReceiptCancellation`). Baris yang sudah dibalik ditandai `reversed_at`.
 *
 * Persetujuan Stock Entry juga mencatat layer yang diambil dari gudang asal di sini (`StockEntryCancellation`), 26 Desember 2026.
 *
 * Kolom: `stock_quantity` kuantitas stok (satuan stok) yang bergerak; `origin_quantity` tambahan `returned_quantity` baris
 * asal (satuan baris asal); `source_quantity` perubahan `delivered_quantity`/`received_quantity` baris order yang diterapkan;
 * `layers` layer FIFO yang dipindah; `effects` efek tambahan (mis. substitusi Purchase Receipt).
 */
final class StockReturnApplications {
    /**
     * @param  list<array<string, mixed>>  $layers
     * @param  array<string, mixed>  $effects
     */
    public function record(Model $return, string $returnItemId, ?string $originItemId, ?string $stockId, float $stockQuantity, float $originQuantity, float $sourceQuantity, array $layers = [], array $effects = []): void {
        $now = now();
        DB::table('stock_return_applications')->insert([
            'id'              => (string) Str::ulid(),
            'return_type'     => $return::class,
            'return_id'       => $return->getKey(),
            'return_item_id'  => $returnItemId,
            'origin_item_id'  => $originItemId,
            'stock_id'        => $stockId,
            'stock_quantity'  => round($stockQuantity, 6),
            'origin_quantity' => round($originQuantity, 6),
            'source_quantity' => round($sourceQuantity, 6),
            'layers'          => json_encode($layers),
            'effects'         => json_encode($effects),
            'reversed_at'     => null,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
    }

    /**
     * Jejak aktif (belum dibalik) retur ini, urut pembuatan.
     *
     * @return Collection<int, object>
     */
    public function activeFor(Model $return, bool $lock = false): Collection {
        return DB::table('stock_return_applications')
            ->where('return_type', $return::class)
            ->where('return_id', $return->getKey())
            ->whereNull('reversed_at')
            ->orderBy('id')
            ->when($lock, static fn ($query) => $query->lockForUpdate())
            ->get()
            ->map(function (object $row): object {
                $row->layers  = (array) json_decode((string) $row->layers, true);
                $row->effects = (array) json_decode((string) $row->effects, true);

                return $row;
            });
    }

    /**
     * Kuantitas tiap layer baris asal yang sedang dipakai retur aktif, key = `origin_index` layer di `valuation_rates` baris asal.
     *
     * @return array<int, float>
     */
    public function usedLayerQuantities(string $returnType, string $originItemId): array {
        $used = [];
        $rows = DB::table('stock_return_applications')
            ->where('return_type', $returnType)
            ->where('origin_item_id', $originItemId)
            ->whereNull('reversed_at')
            ->pluck('layers');
        foreach ($rows as $json) {
            foreach ((array) json_decode((string) $json, true) as $layer) {
                if (isset($layer['origin_index'])) {
                    $used[(int) $layer['origin_index']] = ($used[(int) $layer['origin_index']] ?? 0.0) + (float) $layer['quantity'];
                }
            }
        }

        return $used;
    }

    /**
     * @param  array<string, mixed>  $effects
     */
    public function addEffects(Model $return, string $returnItemId, array $effects): void {
        $rows = DB::table('stock_return_applications')
            ->where('return_type', $return::class)
            ->where('return_id', $return->getKey())
            ->where('return_item_id', $returnItemId)
            ->whereNull('reversed_at')
            ->orderBy('id')
            ->get(['id', 'effects']);
        if ($rows->isEmpty()) {
            return;
        }
        DB::table('stock_return_applications')->where('id', $rows->first()->id)
            ->update(['effects' => json_encode([...(array) json_decode((string) $rows->first()->effects, true), ...$effects]), 'updated_at' => now()]);
    }

    public function markReversed(Model $return): void {
        DB::table('stock_return_applications')
            ->where('return_type', $return::class)
            ->where('return_id', $return->getKey())
            ->whereNull('reversed_at')
            ->update(['reversed_at' => now(), 'updated_at' => now()]);
    }
}
