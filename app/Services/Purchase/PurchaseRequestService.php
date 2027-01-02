<?php

namespace App\Services\Purchase;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Http\Requests\Purchase\Rules\SourceLineRules;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Services\Asset\AssetServiceService;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\SourceDocumentGuard;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class PurchaseRequestService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data) {
        return $data;
    }

    private function fillItemRelations(array $data, array $units = []) {
        $unit                    = $units[$data['unit']['id']] ?? null;
        $data['item_variant_id'] = $data['item']['id'];
        // Nama diambil dari master, bukan dari kiriman klien (PUR-8).
        $data['item_name']         = ItemVariant::query()->whereKey($data['item']['id'])->value('code');
        $data['item_unit_id']      = $data['unit']['id'];
        $data['unit_name']         = $unit?->name ?? $data['unit']['name'] ?? null;
        $data['conversion_factor'] = $unit?->conversion_factor ?? 1;

        return $data;
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::with('unit')->whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    public function create(array $data): Model {
        $data['code'] = FormatingSeries::generate(PurchaseRequest::class, $data, true);
        $pr           = PurchaseRequest::create($this->fillRelations($data));

        $units         = $this->batchLoadUnits($data);
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item      = $this->fillItemRelations($item, $units);
            $itemModel = $pr->items()->create($item);
            $this->recordItemRequestCoverage($itemModel);
        }
        app(AssetServiceService::class)->markWaitingPartsForConsumedItems(
            $pr->items()->where('referenceable_type', AssetServiceConsumedItem::class)->pluck('referenceable_id')->all(),
        );

        return $pr;
    }

    /**
     * Kalau baris PR ini di-prefill dari halaman Item Request (referenceable
     * mengarah ke SalesOrderItem/InternalOrderItem/AssetServiceConsumedItem —
     * lihat ItemRequestService::buildPrefillItem()), catat coverage-nya supaya
     * baris shortage terkait berkurang/hilang dari daftar Item Request
     * (spec item-request-auto-detect, Requirement 4.1).
     */
    private function recordItemRequestCoverage(PurchaseRequestItem $itemModel): void {
        if (! \in_array($itemModel->referenceable_type, [SalesOrderItem::class, InternalOrderItem::class, AssetServiceConsumedItem::class], true)) {
            return;
        }

        app(ItemRequestService::class)->recordCoverage(
            $itemModel,
            $itemModel->referenceable_type,
            $itemModel->referenceable_id,
            (float) $itemModel->quantity,
        );
    }

    public function update(Model $purchaseRequest, array $data): Model {
        $purchaseRequest->fillForUpdate($this->fillRelations($data));

        $purchaseRequest->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->update(['deleted_at' => now()]);
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $purchaseRequest->items()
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
            $purchaseRequest->items()->create($item);
        }

        app(AssetServiceService::class)->markWaitingPartsForConsumedItems(
            $purchaseRequest->items()->where('referenceable_type', AssetServiceConsumedItem::class)->pluck('referenceable_id')->all(),
        );

        return $purchaseRequest;
    }

    public function submit(Model $purchaseRequest): mixed {
        SourceDocumentGuard::assertLineSourcesNotVoided(PurchaseRequest::class, $purchaseRequest->id);
        $purchaseRequest->update([
            'code' => FormatingSeries::generate(PurchaseRequest::class, $purchaseRequest),
        ]);
        // Revisi amend dan baris yang ditambah saat ubah belum tercatat menutup Item Request.
        $purchaseRequest->items()->get()->each($this->recordItemRequestCoverage(...));
        $purchaseRequest->checkApproval();

        return $purchaseRequest;
    }

    public function onApproved(Model $purchaseRequest): mixed {
        $items = $purchaseRequest->items()
            ->whereNotNull('referenceable_type')
            ->whereNotNull('referenceable_id')
            ->get();
        // Draft lama bisa menyimpan jenis atau baris sumber yang tidak ada.
        foreach ($items as $item) {
            if (! \in_array($item->referenceable_type, SourceLineRules::REQUEST_SOURCES, true) || $item->referenceable === null) {
                throw ValidationException::withMessages(['items' => __('purchase/purchaseOrder.source_line_invalid')]);
            }
        }

        DB::beginTransaction();
        $purchaseRequest->update([
            'status' => FormStatus::TO_ORDER,
        ]);

        $modelConnections = [];
        foreach ($items as $item) {
            // Update ordered_quantity from source item
            $sourceItem         = $item->referenceable;
            $modelConnections[] = [
                'model'     => $item->referenceable,
                'reference' => $item,
                'data'      => [
                    'requested_quantity' => $item->quantity,
                ],
            ];

            $parentRelation     = $sourceItem->parentRelation();
            $parentRelationKey  = $parentRelation->getForeignKeyName();
            $modelConnections[] = [
                'model_type' => \get_class($parentRelation->getRelated()),
                'model_id'   => $sourceItem->$parentRelationKey,
            ];
        }
        // Baris sumber dikirim sebagai `model`, dokumen induknya sebagai `model_id`; keduanya dibedakan (W5B-7).
        $modelConnections = \collect($modelConnections)
            ->unique(fn (array $row): string => isset($row['model']) ? \get_class($row['model']) . $row['model']->id : $row['model_type'] . $row['model_id'])
            ->toArray();

        // Create ModelConnection for each item
        foreach ($modelConnections as $modelConnection) {
            $mType = isset($modelConnection['model']) ? \get_class($modelConnection['model']) : $modelConnection['model_type'];
            $mId   = isset($modelConnection['model']) ? $modelConnection['model']->id : $modelConnection['model_id'];
            $rType = isset($modelConnection['reference']) ? \get_class($modelConnection['reference']) : ($modelConnection['reference_type'] ?? PurchaseRequest::class);
            $rId   = isset($modelConnection['reference']) ? $modelConnection['reference']->id : ($modelConnection['reference_id'] ?? $purchaseRequest->id);

            ModelConnection::updateOrCreate(
                [
                    'model_type'     => $mType,
                    'model_id'       => $mId,
                    'reference_type' => $rType,
                    'reference_id'   => $rId,
                ],
                [
                    // Tetap pasang object ke dalam array payload agar
                    // event creating/updating pada model_display tetap berjalan.
                    ...(isset($modelConnection['model']) ? [
                        'model' => $modelConnection['model'],
                    ] : []),
                    ...(isset($modelConnection['reference']) ? [
                        'reference' => $modelConnection['reference'],
                    ] : []),
                    'data' => $modelConnection['data'] ?? null,
                ],
            );
        }

        $itemConnections = ModelConnection::with('reference')
            ->search(PurchaseRequestItem::class, $items->pluck('id')->toArray())
            ->get();

        foreach ($itemConnections->groupBy('reference_type') as $type => $connections) {
            // Baris audit (reference_type penanda bebas seperti 'sync') tidak
            // menunjuk model apa pun, sehingga relasi morph-nya null.
            if (! $type) {
                continue;
            }

            $uniqueReference = $connections->unique('reference_id');
            $ids             = $uniqueReference->pluck('reference_id')->toArray();

            $sums = ModelConnection::search($type, $ids)
                ->get()
                ->groupBy('reference_id')
                ->map(fn ($group) => $group->sum('data.requested_quantity'));

            foreach ($uniqueReference as $reference) {
                $item = $reference->reference;
                if ($item === null) {
                    continue;
                }

                $item->update([
                    'requested_quantity' => $sums->get($reference->id, 0),
                ]);
            }
        }

        DB::commit();

        return $purchaseRequest;
    }

    /**
     * Sinkron ulang `received_quantity` PurchaseRequestItem dari seluruh
     * PurchaseOrderItem yang menunjuk ke item PR tersebut (satu PR item bisa
     * dipecah ke banyak PO, jadi di-sum lintas PO). Status PR ("Selesai")
     * dihitung otomatis via PurchaseRequest::replaceStatus() begitu kolom ini
     * ter-update -- tidak perlu ditulis manual di sini.
     */
    public function updatePurchaseRequestReceiveStatus(PurchaseOrder $purchaseOrder): void {
        // Dihitung sesudah commit, dalam transaksi sendiri yang lebih dulu mengunci header PR: penerimaan PO lain untuk PR
        // yang sama bergantian, dan baca biasa sesudah kunci melihat commit terbaru tanpa mengunci baris PO lain (tanpa
        // risiko deadlock; urutan PR lalu barisnya sama dengan pembatalan PR dan pembuatan PO).
        // `rescue`: aksinya sudah tersimpan, jadi kegagalan di sini hanya dilaporkan, tidak membuat respons galat atau memotong callback lain.
        DB::afterCommit(fn () => rescue(function () use ($purchaseOrder): void {
            // Dibaca di luar transaksi supaya snapshot-nya tidak terbentuk sebelum kunci.
            $prItemIds = $purchaseOrder->items()
                ->where('referenceable_type', PurchaseRequestItem::class)
                ->pluck('referenceable_id')
                ->unique();
            if ($prItemIds->isEmpty()) {
                return;
            }
            $requestIds = PurchaseRequestItem::whereIn('id', $prItemIds)->pluck('purchase_request_id')->unique()->sort()->values();

            DB::transaction(function () use ($prItemIds, $requestIds): void {
                DB::table('purchase_requests')->whereIn('id', $requestIds)->orderBy('id')->lockForUpdate()->get(['id']);

                foreach ($prItemIds as $prItemId) {
                    $prItem           = PurchaseRequestItem::whereKey($prItemId)->first(['quantity', 'conversion_factor']);
                    $receivedQuantity = PurchaseOrderItem::where('referenceable_type', PurchaseRequestItem::class)
                        ->where('referenceable_id', $prItemId)
                        ->get(['received_quantity', 'conversion_factor'])
                        ->sum(fn (PurchaseOrderItem $item): float => (float) $item->received_quantity * (float) ($item->conversion_factor ?: 1))
                        / (float) ($prItem?->conversion_factor ?: 1);

                    PurchaseRequestItem::where('id', $prItemId)->update([
                        'received_quantity' => DerivedQuantity::normalize((float) $receivedQuantity, $prItem === null ? null : (float) $prItem->quantity),
                    ]);
                }
            }, 3);
        }));
    }

    public function onRejected(Model $purchaseRequest): mixed {
        $purchaseRequest->update([
            'status' => FormStatus::REJECTED,
        ]);

        return $purchaseRequest;
    }

    public function cancel(Model $purchaseRequest): mixed {
        // Keputusan 12: PO turunan yang belum batal/ditolak (termasuk draft, karena masih bisa diajukan) menahan pembatalan.
        // Kunci PR dulu (PO baru dari PR ini menunggu di `PurchaseOrderService::lockSourceRequests()`), lalu baca berkunci.
        $locked = PurchaseRequest::withoutGlobalScopes()->whereKey($purchaseRequest->getKey())->lockForUpdate()->first();
        if ($locked === null || \in_array(FormStatus::CANCELED, (array) $locked->status, true)) {
            throw ValidationException::withMessages(['cancel' => __('core/errors.cancel_not_allowed')]);
        }

        $hasActiveOrder = PurchaseOrderItem::where('referenceable_type', PurchaseRequestItem::class)
            ->whereIn('referenceable_id', $purchaseRequest->items()->select('id'))
            ->whereHas('purchaseOrder', fn ($query) => $query
                ->withoutGlobalScopes()
                ->whereNull('purchase_orders.deleted_at')
                ->whereJsonDoesntContain('status', FormStatus::CANCELED->value)
                ->whereJsonDoesntContain('status', FormStatus::REJECTED->value))
            ->lockForUpdate()
            ->first(['id']) !== null;
        if ($hasActiveOrder) {
            throw ValidationException::withMessages(['cancel' => __('purchase/purchaseRequest.has_active_purchase_order')]);
        }

        $purchaseRequest->update([
            'status' => FormStatus::CANCELED,
        ]);

        return $purchaseRequest;
    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
