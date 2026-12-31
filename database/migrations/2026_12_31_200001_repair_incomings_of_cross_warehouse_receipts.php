<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data lama: penerimaan ke gudang selain gudang baris PO dulu melepas `incomings` di gudang penerimaan. `incomings` PO
 * yang terdampak disetel ulang ke sisa barisnya per gudang (sama dengan `OrderStockHold::move`), dan `incoming_released`
 * baris penerimaan lintas gudang dikosongkan supaya pembatalannya memulihkan penuh, dibatasi sisa pesanan.
 * Aman dijalankan ulang.
 */
return new class extends Migration
{
    public function up(): void {
        $rows = DB::table('purchase_receipt_items as ri')
            ->join('purchase_receipts as r', 'r.id', '=', 'ri.purchase_receipt_id')
            ->join('purchase_order_items as oi', 'oi.id', '=', 'ri.purchase_order_item_id')
            ->whereNull('ri.deleted_at')
            ->whereNull('r.deleted_at')
            ->whereColumn('ri.target_warehouse_id', '<>', 'oi.target_warehouse_id')
            ->get(['ri.id', 'oi.purchase_order_id']);

        foreach ($rows->pluck('purchase_order_id')->unique() as $orderId) {
            DB::transaction(fn () => $this->repair((string) $orderId));
        }

        foreach ($rows->pluck('id')->chunk(500) as $ids) {
            DB::table('purchase_receipt_items')->whereIn('id', $ids->all())->update(['incoming_released' => null]);
        }
    }

    public function down(): void {
        // Perbaikan data: keadaan lama yang salah tidak dikembalikan.
    }

    private function repair(string $orderId): void {
        $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first(['code', 'status', 'deleted_at']);
        if ($order === null) {
            return;
        }

        $status = (array) json_decode((string) $order->status, true);
        $holds  = $order->deleted_at === null && array_intersect($status, ['draft', 'rejected', 'canceled']) === [];
        // PO selesai tidak boleh menambah pegangan; hanya kelebihannya yang dibuang.
        $completed = \in_array('completed', $status, true);
        $items     = DB::table('purchase_order_items')->where('purchase_order_id', $orderId)->whereNull('deleted_at')->get();
        $stocks    = DB::table('stocks')->whereIn('item_variant_id', $items->pluck('item_id')->unique()->all())->orderBy('id')->lockForUpdate()->get();

        foreach ($stocks as $stock) {
            $details = (array) json_decode((string) $stock->details, true);
            $held    = (float) ($details['incomings'][$order->code] ?? 0);

            $remaining = ! $holds ? 0.0 : (float) $items
                ->where('item_id', $stock->item_variant_id)
                ->where('target_warehouse_id', $stock->warehouse_id)
                ->sum(fn (object $item): float => max(0.0, (float) $item->quantity - (float) $item->received_quantity) * (float) ($item->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1));
            $target = round($completed ? min($held, $remaining) : $remaining, 6);

            if (abs($target - $held) < 0.000001) {
                continue;
            }

            if ($target > 0) {
                $details['incomings'][$order->code] = $target;
            } else {
                unset($details['incomings'][$order->code]);
            }

            DB::table('stocks')->where('id', $stock->id)->update([
                'details'           => json_encode($details),
                'incoming_quantity' => array_sum((array) ($details['incomings'] ?? [])),
            ]);
        }
    }
};
