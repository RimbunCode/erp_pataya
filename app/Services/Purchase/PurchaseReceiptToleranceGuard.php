<?php

namespace App\Services\Purchase;

use App\Models\Purchase\PurchaseOrderItem;
use App\Services\Core\Setting\ToleranceCalculator;

/**
 * Batas toleransi penerimaan berlebih per PO Item (spec module-defaults-and-controls,
 * Requirement 7.1) untuk satu Purchase Receipt. Dipakai bersama oleh
 * PurchaseReceiptRequest (saat simpan) dan PurchaseReceiptService::onApproved (di bawah lock).
 *
 * Dua hal yang dijaga di sini:
 *  - Seluruh pemenuhan atas satu PO Item dijumlahkan dalam satu batas: kuantitas baris
 *    normal (`quantity`) ditambah porsi yang digantikan baris pengganti (`replaced_quantity`).
 *  - Seluruh perbandingan dalam satuan PO Item, sama dengan `quantity` dan `received_quantity`
 *    baris PO (qty baris receipt x cf / cf PO Item).
 */
class PurchaseReceiptToleranceGuard {
    public function __construct(private readonly ToleranceCalculator $calculator) {}

    /**
     * @param  iterable<int|string, array<string, mixed>>  $rows  baris receipt: `purchase_order_item_id`, `quantity`,
     *                                                            `conversion_factor`, `replaces_purchase_order_item_id`, `replaced_quantity`
     * @param  array<string, true>  $skipSourceIds  PO Item yang sudah ditolak oleh pemeriksaan lain
     * @return array<string, array{index: int|string, remaining: float, limit: float}> pelanggaran per PO Item
     *                                                                                 (satuan PO Item), index = baris pertama yang memakainya
     */
    public function violations(iterable $rows, ?float $tolerance, array $skipSourceIds = [], bool $lock = false): array {
        if ($tolerance === null) {
            return [];
        }

        $baseQuantity     = [];
        $replacedQuantity = [];
        $firstIndex       = [];
        foreach ($rows as $index => $row) {
            $sourceId = $row['purchase_order_item_id'] ?? null;
            if ($sourceId) {
                $baseQuantity[$sourceId] = ($baseQuantity[$sourceId] ?? 0) + (float) ($row['quantity'] ?? 0) * (float) ($row['conversion_factor'] ?? 1 ?: 1);
                $firstIndex[$sourceId] ??= $index;

                continue;
            }

            $replacesId = $row['replaces_purchase_order_item_id'] ?? null;
            if ($replacesId) {
                $replacedQuantity[$replacesId] = ($replacedQuantity[$replacesId] ?? 0) + (float) ($row['replaced_quantity'] ?? 0);
                $firstIndex[$replacesId] ??= $index;
            }
        }

        $sourceIds = array_values(array_unique([...array_keys($baseQuantity), ...array_keys($replacedQuantity)]));
        if ($sourceIds === []) {
            return [];
        }

        $sources = PurchaseOrderItem::query()
            ->whereIn('id', $sourceIds)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('id');
        $violations = [];
        foreach ($sourceIds as $sourceId) {
            $source = $sources->get($sourceId);
            if (! $source || isset($skipSourceIds[$sourceId])) {
                continue;
            }

            $sourceFactor = (float) ($source->conversion_factor ?: 1);
            $requested    = ($baseQuantity[$sourceId] ?? 0) / $sourceFactor + ($replacedQuantity[$sourceId] ?? 0);
            $sourceTotal  = (float) $source->quantity;
            $received     = (float) $source->received_quantity;

            if (! $this->calculator->exceeds($requested, $sourceTotal, $received, $tolerance)) {
                continue;
            }

            $violations[$sourceId] = [
                'index'     => $firstIndex[$sourceId],
                'remaining' => max(0, $sourceTotal - $received),
                'limit'     => (float) $this->calculator->allowed($sourceTotal, $received, $tolerance),
            ];
        }

        return $violations;
    }
}
