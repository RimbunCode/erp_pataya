<?php

namespace App\Services\Sales;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\DocumentSubmitted;
use App\Events\Inventory\StockReservationChanged;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Model;
use App\Models\Sales\InternalOrder;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\SourceQuantityGuard;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class InternalOrderService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data) {
        return $data;
    }

    private function fillItemRelations(array $data, array $units = []) {
        $unit                        = $units[$data['unit']['id']] ?? null;
        $data['item_id']             = $data['item']['id'];
        $data['item_unit_id']        = $data['unit']['id'];
        $data['conversion_factor']   = $unit?->conversion_factor ?? 1;
        $data['source_warehouse_id'] = $data['source_warehouse']['id'] ?? null;

        // Requirement 1, spec asset-service-internal-order: baris referenceable
        // ke AssetService/AssetServiceConsumedItem (opsional) — TIDAK mengubah
        // logic ItemVariant existing di atas, cuma cabang baru untuk field baru.
        if (! empty($data['referenceable']['type']) && ! empty($data['referenceable']['id'])) {
            $data['referenceable_type'] = $data['referenceable']['type'];
            $data['referenceable_id']   = $data['referenceable']['id'];
        }

        return $data;
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    public function create(array $data): Model {
        $data['code']  = FormatingSeries::generate(InternalOrder::class, $data, true);
        $internalOrder = InternalOrder::create($this->fillRelations($data));
        $units         = $this->batchLoadUnits($data);
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $units);
            $internalOrder->items()->create($item);
        }

        return $internalOrder;
    }

    public function update(Model $internalOrder, array $data): Model {
        $internalOrder->fillForUpdate($this->fillRelations($data));

        $internalOrder->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $internalOrder->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $units         = $this->batchLoadUnits($data);
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $units);

            if (Ulid::isValid($item['id'])) {
                $existingItems->get($item['id'])?->update($item);

                continue;
            }

            $internalOrder->items()->create($item);
        }

        return $internalOrder;
    }

    public function submit(Model $internalOrder): mixed {
        DB::beginTransaction();

        $internalOrder->update([
            'code' => FormatingSeries::generate(InternalOrder::class, $internalOrder),
        ]);

        $items  = $internalOrder->items()->with(['item', 'unit'])->get();
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('source_warehouse_id'))
            ->with(['unit'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");
        $errorItems     = [];
        $validatedItems = [];
        // Dua baris barang dan gudang yang sama dijumlah: `ready_quantity` tidak berubah di antara baris.
        $requestedByStock = [];

        foreach ($items as $item) {
            // Jasa tidak punya stok dan tidak dicadangkan.
            if (! $item->item?->is_stock_item) {
                continue;
            }
            $stockKey  = "{$item->item_id}-{$item->source_warehouse_id}";
            $stock     = $stocks->get($stockKey);
            $itemLabel = "{$item->item->code} - {$item->item->item_name}";

            if (! $stock) {
                $errorItems[] = "Item {$itemLabel} not found in source warehouse";

                continue;
            }

            $quantity = $item->quantity * $item->conversion_factor / $stock->conversion_factor;

            $ready = $stock->ready_quantity - ($requestedByStock[$stockKey] ?? 0);
            if ($ready < $quantity) {
                $stockUnitName = $stock->unit?->name;
                $orderUnitName = $item->unit?->name;
                $errorItems[]  = "Item {$itemLabel} stock {$ready} {$stockUnitName}, need {$quantity} {$stockUnitName} ({$item->quantity} {$orderUnitName})";

                continue;
            }
            $requestedByStock[$stockKey] = ($requestedByStock[$stockKey] ?? 0) + $quantity;

            $validatedItems[] = [
                'itemVariantId' => $item->item_id,
                'warehouseId'   => $item->source_warehouse_id,
                'quantity'      => $quantity,
            ];
        }

        if (count($errorItems) > 0) {
            DB::rollBack();
            throw ValidationException::withMessages([
                'items' => $errorItems,
            ]);
        }

        if (\count($validatedItems) > 0) {
            event(new StockReservationChanged($internalOrder, 'increment', 'reservations', $validatedItems));
        }

        // Requirement FR1 (spec document-connection-coverage): item ber-referenceable
        // dicatat ke graf koneksi, di dalam transaksi yang sama dengan reservasi stok.
        // Hanya satu tingkat di-eager-load, lihat WorkOrderService::submit().
        $referencedItems = $internalOrder->items()
            ->whereNotNull('referenceable_type')
            ->whereNotNull('referenceable_id')
            ->with('referenceable')
            ->get();

        foreach ($referencedItems as $item) {
            $internalOrder->attachConnections($item, null);
        }
        if ($internalOrder->referenceable_type && $internalOrder->referenceable_id) {
            event(new DocumentSubmitted($internalOrder, $internalOrder->referenceable));
        }

        DB::commit();
        $internalOrder->checkApproval();

        return $internalOrder;
    }

    public function updateInternalOrderStatus(InternalOrder $internalOrder): void {
        // Header dibaca ulang berkunci, lebih dulu dari baris: status dari instance lama bisa menimpa tulisan transaksi lain.
        $internalOrder    = InternalOrder::where('id', $internalOrder->id)->lockForUpdate()->firstOrFail();
        $undeliveredItems = $internalOrder->items()
            ->leftJoin('item_variants', 'item_variants.id', '=', 'internal_order_items.item_id')
            ->where('is_stock_item', true)
            ->select(['undelivered_quantity', 'quantity'])->lockForUpdate()->get();
        $countUndeliveredItems = $undeliveredItems->sum('undelivered_quantity');
        $sumQuantity           = $undeliveredItems->sum('quantity');
        // Hasil konversi satuan (mis. 12 x 1/12) tidak persis nol atau sama dengan kuantitas pesanan.
        if ($undeliveredItems->isEmpty()) {
            // Jasa saja: tidak ada yang dikirim, jadi tanpa status kirim.
            $status = Utils::replaceStatus(
                $internalOrder->status,
                [FormStatus::TO_DELIVER, FormStatus::PARTIALLY_DELIVERED, FormStatus::DELIVERED],
                FormStatus::APPROVED,
            );
        } elseif (abs($countUndeliveredItems - $sumQuantity) < 0.0001) {
            $status = Utils::replaceStatus(
                $internalOrder->status,
                [FormStatus::DELIVERED, FormStatus::PARTIALLY_DELIVERED],
                FormStatus::TO_DELIVER,
            );
        } elseif ($countUndeliveredItems >= 0.0001) {
            $status = Utils::replaceStatus(
                $internalOrder->status,
                FormStatus::TO_DELIVER,
                FormStatus::PARTIALLY_DELIVERED,
            );
        } else {
            $status = Utils::replaceStatus(
                $internalOrder->status,
                [FormStatus::TO_DELIVER, FormStatus::PARTIALLY_DELIVERED],
                FormStatus::DELIVERED,
            );
        }

        $internalOrder->update(['status' => $status]);
    }

    public function onApproved(Model $internalOrder): mixed {
        // Dokumen sumber bisa dibatalkan selagi Internal Order menunggu persetujuan.
        $problem = SourceDocumentGuard::headerProblem($internalOrder->referenceable_type, $internalOrder->referenceable_id, blocked: SourceDocumentGuard::VOIDED, lock: true);
        if ($problem !== null) {
            throw ValidationException::withMessages(['status' => $problem]);
        }
        $errors = SourceQuantityGuard::errors($internalOrder);
        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
        $hasStock = $internalOrder->items()->get()->contains(fn ($row): bool => (bool) $row->item()->withTrashed()->first()?->is_stock_item);
        $internalOrder->update([
            'status' => [
                $hasStock ? FormStatus::TO_DELIVER : FormStatus::APPROVED,
            ],
        ]);

        return $internalOrder;
    }

    private function rollbackItems(InternalOrder $internalOrder) {
        $items  = $internalOrder->items()->get();
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('source_warehouse_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");

        $validatedItems = [];
        foreach ($items as $item) {
            $stockKey = "{$item->item_id}-{$item->source_warehouse_id}";
            $stock    = $stocks->get($stockKey);
            if (! $stock) {
                continue;
            }

            $quantity         = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $validatedItems[] = [
                'itemVariantId' => $item->item_id,
                'warehouseId'   => $item->source_warehouse_id,
                'quantity'      => $quantity,
            ];
        }

        if (\count($validatedItems) > 0) {
            event(new StockReservationChanged($internalOrder, 'decrement', 'reservations', $validatedItems));
        }
    }

    public function onRejected(Model $internalOrder): mixed {
        DB::beginTransaction();

        $internalOrder->update([
            'status' => [
                FormStatus::REJECTED,
            ],
        ]);

        $this->rollbackItems($internalOrder);

        DB::commit();

        return $internalOrder;
    }

    public function cancel(Model $internalOrder): mixed {
        DB::beginTransaction();
        ApprovalInstance::lockForDocument($internalOrder);

        $internalOrder->update([
            'status' => [
                FormStatus::CANCELED,
            ],
        ]);

        $this->rollbackItems($internalOrder);

        DB::commit();

        return $internalOrder;
    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
