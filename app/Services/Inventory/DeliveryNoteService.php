<?php

namespace App\Services\Inventory;

use App\Contracts\SubmitableService;
use App\Enums\AssetMovementPurpose;
use App\Enums\FormStatus;
use App\Events\Asset\AssetRentalDeliveryApproved;
use App\Events\Asset\AssetRentalReturnApproved;
use App\Events\Asset\AssetSoldViaDelivery;
use App\Events\Core\DocumentSubmitted;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Events\Sales\Order\DocumentDeliveryStatusRecalculationRequested;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetService;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Core\ModelConnection;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Model;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Traits\HasDefaultDelete;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\Uid\Ulid;

class DeliveryNoteService implements SubmitableService {
    use HasDefaultDelete;

    /**
     * Create a new class instance.
     */
    public function fillRelations(array $data) {
        $data['customer_id']        = $data['customer']['id'] ?? null;
        $data['customer_branch_id'] = $data['customer_branch']['id'];
        $data['return_against_id']  = $data['return_against']['id'] ?? null;
        $data['reference_to_id']    = $data['reference_to']['id'];

        return $data;
    }

    private function fillItemRelations(array $item, array $units = [], array $referenceableItems = []) {
        // Identitas item/aset: baris SO/IO mengambil dari baris sumber (bukan dari
        // payload FE); baris bebas (spec delivery-note-sales-invoice-off-source-items)
        // dari `item.id` (ItemVariant) atau `asset.id` -- prioritas sumber > item > asset.
        $source = filled($item['referenceable_id'] ?? null) ? $referenceableItems[$item['referenceable_id']] : null;
        if ($source) {
            $item['item_id']  = $source->item_id;
            $item['asset_id'] = $source->asset_id ?? null;
        } else {
            $item['referenceable_type'] = null;
            $item['referenceable_id']   = null;
            $item['item_id']            = $item['item']['id'] ?? null;
            $item['asset_id']           = $item['item_id'] ? null : ($item['asset']['id'] ?? null);
        }

        $item['item_unit_id']        = $item['asset_id'] ? null : ($item['unit']['id'] ?? null);
        $item['source_warehouse_id'] = $item['source_warehouse']['id'] ?? null;
        $unit                        = $units[$item['item_unit_id']] ?? null;
        $item['conversion_factor']   = $unit?->conversion_factor ?? 1;
        $item['quantity'] ??= 0;
        // Akun baris tidak diterima dari input: dikosongkan pada create dan update draft sampai engine mencatatnya
        // (Q-P2-24, Task 12.1 bagian B).
        $item['posted_account_id']       = null;
        $item['posted_stock_account_id'] = null;
        $item['valuation_rates']         = [];
        $item['return_against_item_id']  = $item['return_against_item']['id'] ?? null;

        return $item;
    }

    private function batchLoadReferenceableItems(array $data): array {
        $grouped = collect($data['items'])
            ->filter(fn ($item) => filled($item['referenceable_id'] ?? null))
            ->groupBy('referenceable_type')
            ->map(fn ($items, $type) => [
                'type' => $type,
                'ids'  => $items->pluck('referenceable_id')->filter()->unique()->values()->all(),
            ]);

        $result = [];
        foreach ($grouped as $group) {
            $models = $group['type']::whereIn('id', $group['ids'])->get()->keyBy('id');
            foreach ($models as $id => $model) {
                $result[$id] = $model;
            }
        }

        return $result;
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    public function create(array $data): Model {
        $data['code'] = FormatingSeries::generate(DeliveryNote::class, $data, true);
        $deliveryNote = DeliveryNote::create($this->fillRelations($data));

        $units              = $this->batchLoadUnits($data);
        $referenceableItems = $this->batchLoadReferenceableItems($data);
        foreach ($data['items'] as $item) {
            $deliveryNote->items()->create($this->fillItemRelations($item, $units, $referenceableItems));
        }

        return $deliveryNote;
    }

    public function update(Model $deliveryNote, array $data): Model {
        $deliveryNote->fillForUpdate($this->fillRelations($data));

        $deliveryNote->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $deliveryNote->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $units              = $this->batchLoadUnits($data);
        $referenceableItems = $this->batchLoadReferenceableItems($data);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $units, $referenceableItems);

            if (Ulid::isValid($item['id'])) {
                $existingItem = $existingItems->get($item['id']);
                $existingItem?->update($item);

                continue;
            }

            $deliveryNote->items()->create($item);
        }

        return $deliveryNote;
    }

    // submit function for delivery note
    public function submit(Model $deliveryNote): mixed {
        // Pra-pemeriksaan periode juga di awal submit: dengan auto-approve, `onApproved` berjalan sesudah submit ter-commit,
        // sehingga penolakan di sana tidak lagi membatalkan efek submit (kode, cadangan stok, pembatalan draft lain).
        // Task 11.1, review 12 Desember 2026.
        $periods = app(FiscalPeriodService::class);
        $periods->assertDocumentDateCanBeSubmitted($periods->bookingDate($deliveryNote->delivery_date ?? now()), Auth::user(), DeliveryNote::class);

        DB::beginTransaction();

        $deliveryNote->update([
            'code' => FormatingSeries::generate(DeliveryNote::class, $deliveryNote),
        ]);

        event(new DocumentSubmitted($deliveryNote, $deliveryNote->referenceable));

        // Requirement FR3 (spec document-connection-coverage): retur tercatat ke delivery
        // note yang diretur. Arah mengikuti DocumentSubmitted: model = asal, reference = retur.
        $returnAgainst = $deliveryNote->returnAgainst;
        if ($returnAgainst) {
            ModelConnection::createConnection([
                'model'     => $returnAgainst,
                'reference' => $deliveryNote,
            ]);
        }

        DeliveryNote::orWhere(function ($query) use ($deliveryNote) {
            $query->where(function ($query) use ($deliveryNote) {
                $query->where('referenceable_type', $deliveryNote->referenceable_type)
                    ->where('referenceable_id', $deliveryNote->referenceable_id);
            });
            $query->where('return_against_id', $deliveryNote->return_against_id);
        })->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
            ->whereNot('created_by_id', Auth::user()->id)
            ->update([
                'status'      => 'canceled',
                'canceled_at' => now(),
            ]);
        DB::commit();
        $deliveryNote->checkApproval();

        return $deliveryNote;
    }

    public function onApproved(Model $deliveryNote): mixed {
        // Tanggal pembukuan = tanggal dokumen (D-21, diperluas ke titik posting lain pada 12 Desember 2026, Task 11.1):
        // sejajar dengan Sales Invoice yang menagih pengiriman ini, sehingga pendapatan dan harga pokok jatuh pada
        // hari dokumen masing-masing. Periode tertutup atau tak terdefinisi menolak approve sebelum efek apa pun.
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate($deliveryNote->delivery_date ?? now());
        $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());

        DB::beginTransaction();
        $returnAgainst = $deliveryNote->returnAgainst;
        $deliveryNote->update([
            'status' => $returnAgainst ? FormStatus::RETURNED : FormStatus::DELIVERED,
        ]);

        $toReference = $deliveryNote->referenceable;
        $items       = $deliveryNote->items()
            ->with([
                'item',
                'asset',
                'item.item',
                'item.item.category',
                'item.defaultUom',
                'referenceable',
                'returnAgainstItem',
                'sourceWarehouse',
                'unit',
            ])
            ->get();

        $deliveryTolerance = SalesSetting::current()->over_delivery_tolerance_percent;
        if (! $returnAgainst && $deliveryTolerance !== null) {
            $sourceRows = $items
                ->filter(fn (DeliveryNoteItem $item): bool => $item->referenceable instanceof SalesOrderItem || $item->referenceable instanceof InternalOrderItem)
                ->groupBy(fn (DeliveryNoteItem $item): string => $item->referenceable::class . '|' . $item->referenceable_id);
            $calculator      = app(ToleranceCalculator::class);
            $toleranceErrors = [];
            foreach ($sourceRows as $group) {
                $sourceClass = $group->first()->referenceable::class;
                $source      = $sourceClass::whereKey($group->first()->referenceable_id)->lockForUpdate()->first();
                $requested   = (float) $group->sum('quantity');
                if (! $source || ! $calculator->exceeds($requested, (float) $source->quantity, (float) $source->delivered_quantity, $deliveryTolerance)) {
                    continue;
                }

                $toleranceErrors[] = __('inventory/deliveryNote.over_delivery_tolerance_exceeded', [
                    'remaining' => max(0, (float) $source->quantity - (float) $source->delivered_quantity),
                    'limit'     => $calculator->allowed((float) $source->quantity, (float) $source->delivered_quantity, $deliveryTolerance),
                ]);
            }
            if ($toleranceErrors !== []) {
                DB::rollBack();
                throw ValidationException::withMessages(['items' => $toleranceErrors]);
            }
        }

        // Preload all needed stocks in one query to avoid N+1
        /** @var Collection<string, Stock> $stocks */
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('source_warehouse_id'))
            ->with(['unit'])
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");

        // Validasi stok seluruh baris DULU, sebelum ada mutasi apa pun (delivered_quantity, stok, SLE, status GL, event),
        // supaya penolakan tidak meninggalkan efek samping. Semua baris yang gagal dilaporkan sekaligus.
        $stockErrors = $this->collectStockErrors($items, $stocks, (bool) $returnAgainst);
        if ($stockErrors !== []) {
            DB::rollBack();

            throw ValidationException::withMessages(['items' => $stockErrors]);
        }

        // Retur ke gudang yang belum punya baris stok: buat barisnya (satuan dasar barang, antrean kosong),
        // setelah validasi lolos dan di dalam transaksi, sehingga penolakan di tahap lain tidak menyisakan baris baru.
        if ($returnAgainst) {
            foreach ($items as $item) {
                if (! $this->isStockMutatingLine($item)) {
                    continue;
                }
                $stockKey = "{$item->item_id}-{$item->source_warehouse_id}";
                if ($stocks->has($stockKey)) {
                    continue;
                }

                $defaultUom = $item->item->defaultUom;
                $newStock   = Stock::lockForUpdate()->firstOrCreate([
                    'item_variant_id' => $item->item_id,
                    'warehouse_id'    => $item->source_warehouse_id,
                ], [
                    'conversion_factor' => $defaultUom->conversion_factor,
                    'item_unit_id'      => $defaultUom->id,
                    'stock_queue'       => [],
                ]);
                $stocks->put($stockKey, $newStock->load('unit'));
            }
        }

        $totalPicked = 0;
        foreach ($items as $item) {
            // Baris bebas (spec delivery-note-sales-invoice-off-source-items): tanpa
            // sumber SO/IO -> tidak menyentuh delivered_quantity maupun reservasi stok.
            $isFree = blank($item->referenceable_id);

            // update delivered quantity dari Sales Order Item
            if (! $isFree && ! $item->referenceable) {
                throw new \RuntimeException("DeliveryNoteItem {$item->id} has no referenceable (type: {$item->referenceable_type}, id: {$item->referenceable_id})");
            }

            // Asset rental/jual-putus (Requirement 1, spec asset-rental-migration) — TIDAK PERNAH
            // menyentuh logic Stock/StockLedgerEntry apapun, di-skip total dari loop lama.
            if ($item->asset_id) {
                if (! $isFree) {
                    $item->referenceable->increment('delivered_quantity', $item->quantity);
                }

                try {
                    $this->handleAssetDeliveryItem($item, $deliveryNote, (bool) $returnAgainst);
                } catch (LogicException $e) {
                    DB::rollBack();

                    throw $e;
                }

                continue;
            }

            // Requirement 8.4, spec asset-service-billing: baris jasa AssetService
            // (bukan part/consumed item) TIDAK PERNAH menyentuh Stock/StockLedgerEntry
            // — murni dokumentasi serah-terima, mirip pola is_fixed_asset di atas.
            // Requirement 3.2, spec asset-service-internal-order: diperluas ke
            // InternalOrderItem — baris jasa dari InternalOrder juga harus skip.
            if (($item->referenceable instanceof SalesOrderItem || $item->referenceable instanceof InternalOrderItem)
                && $item->referenceable->referenceable_type === AssetService::class) {
                $item->referenceable->increment('delivered_quantity', $item->quantity);

                continue;
            }

            // Requirement 1.4, spec asset-rental-migration: gate rental lama
            // ($item->item->type == 'vehicle') dihapus total — kelayakan rental
            // sekarang murni ditentukan Item.is_fixed_asset (branch di atas).
            if (! $isFree) {
                if ($returnAgainst) {
                    $item->referenceable->decrement('delivered_quantity', $item->quantity);
                } else {
                    $item->referenceable->increment('delivered_quantity', $item->quantity);
                }
            }
            if (! $item->item->is_stock_item) {
                continue;
            }

            // update stock
            $stockKey = "{$item->item_id}-{$item->source_warehouse_id}";
            /** @var Stock|null $stock */
            $stock = $stocks->get($stockKey);

            // Keberadaan baris stok dan kecukupan jumlah sudah dijamin collectStockErrors() di atas.
            $quantity        = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $rentedQuantity  = $stock->rented_quantity ?? 0;
            $quantityRequest = $quantity;

            $queue          = $stock->stock_queue;
            $remainingQueue = [];
            $picked         = [];
            $amountPicked   = 0;

            $offset = $rentedQuantity;

            if ($returnAgainst) {
                $valuationRates = $item->returnAgainstItem->valuation_rates;
                $remainingQueue = [
                    ...$queue,
                    ...$valuationRates ?? [],
                ];
                $amountPicked = \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $valuationRates ?? []));
                $totalPicked += $amountPicked;
                // Lock returnAgainstItem sebelum baca-modifikasi-tulis (Req 1.7)
                $returnAgainstItem = $item->returnAgainstItem()->lockForUpdate()->first();
                $returnAgainstItem->update([
                    'returned_quantity' => $returnAgainstItem->returned_quantity + $quantity,
                ]);
                $stock->fill([
                    'quantity'    => $stock->quantity + $quantity,
                    'stock_queue' => $remainingQueue,
                ]);
                if ($isFree) {
                    // updateDetails() juga menyimpan fill() di atas; baris bebas tidak punya reservasi SO.
                    $stock->save();
                } else {
                    $stock->updateDetails('increment', 'reservations', $toReference->code, $quantity);
                }
                $stock->refresh();
                StockLedgerEntry::create([
                    'item_id'                    => $item->item_id,
                    'warehouse_id'               => $item->source_warehouse_id,
                    'item_unit_id'               => $stock->item_unit_id,
                    'conversion_factor'          => $stock->conversion_factor,
                    'quantity_change'            => $quantity,
                    'quantity_after_transaction' => $stock->actual_quantity,
                    'valuation_rate'             => $stock->valuation_rate,
                    'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stock->stock_queue)),
                    'change_in_stock_value'      => $amountPicked,
                    'stock_queue'                => $stock->stock_queue,
                    'referenceable_type'         => DeliveryNote::class,
                    'referenceable_id'           => $deliveryNote->id,
                    'transaction_date'           => $deliveryNote->delivery_date,
                ]);
            } else {
                foreach ($queue as $q) {
                    // belum sampai batch target
                    if ($offset >= $q['quantity']) {
                        $offset -= $q['quantity'];

                        // batch tetap ada
                        if ($q['quantity'] > 0) {
                            $remainingQueue[] = $q;
                        }

                        continue;
                    }

                    // batch target
                    if ($offset >= 0) {
                        // ambil dari batch ini
                        $picked[] = [
                            'quantity' => $quantityRequest,
                            'rate'     => $q['rate'],
                        ];

                        $amountPicked += $quantityRequest * $q['rate'];

                        // kurangi qty
                        $q['quantity'] -= $quantityRequest;

                        // hanya masukkan jika masih ada sisa
                        if ($q['quantity'] > 0) {
                            $remainingQueue[] = $q;
                        }

                        // setelah batch target, sisanya copy apa adanya
                        $offset = -1;

                        continue;
                    }

                    // batch setelah target
                    if ($q['quantity'] > 0) {
                        $remainingQueue[] = $q;
                    }
                }
                $totalPicked += $amountPicked;
                $item->update([
                    'valuation_rates' => $picked,
                ]);
                $stock->fill([
                    'quantity'    => $stock->quantity - $quantity,
                    'stock_queue' => $remainingQueue,
                ]);
                if ($isFree) {
                    // updateDetails() juga menyimpan fill() di atas; baris bebas tidak punya reservasi SO.
                    $stock->save();
                } else {
                    $stock->updateDetails('decrement', 'reservations', $toReference->code, $quantity);
                }
                $stock->refresh();
                StockLedgerEntry::create([
                    'item_id'                    => $item->item_id,
                    'warehouse_id'               => $item->source_warehouse_id,
                    'item_unit_id'               => $stock->item_unit_id,
                    'conversion_factor'          => $stock->conversion_factor,
                    'quantity_change'            => -$quantity,
                    'quantity_after_transaction' => $stock->actual_quantity,
                    'valuation_rate'             => $stock->valuation_rate,
                    'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stock->stock_queue)),
                    'change_in_stock_value'      => -$amountPicked,
                    'stock_queue'                => $stock->stock_queue,
                    'referenceable_type'         => DeliveryNote::class,
                    'referenceable_id'           => $deliveryNote->id,
                    'transaction_date'           => $deliveryNote->delivery_date,
                ]);
            }
        }

        event(new DocumentDeliveryStatusRecalculationRequested($toReference));

        if ($totalPicked > 0) {
            // Relasi `items` bisa sudah ter-load dari sebelum `valuation_rates` diisi di atas; muat ulang supaya nilai per
            // baris untuk jurnal dan catatan akun (Task 12.1) tidak kosong.
            $deliveryNote->load('items.item', 'items.returnAgainstItem');
            GlPostingStatus::create([
                'referenceable_type' => DeliveryNote::class,
                'referenceable_id'   => $deliveryNote->id,
                'status'             => FormStatus::PENDING,
            ]);
            event(new DeliveryNoteGeneralLedgerPostingRequested(
                $deliveryNote,
                $totalPicked,
                (bool) $returnAgainst,
                $bookingDate,
                Auth::id() === null ? null : (string) Auth::id(),
            ));
        }

        DB::commit();

        return $deliveryNote;
    }

    /**
     * Kumpulkan pesan error stok untuk semua baris stok. Baris asset, jasa AssetService, dan non-stok dilewati
     * (sama seperti loop mutasi). Pengiriman maju: stok harus ada dan cukup (akumulatif untuk baris yang berbagi stok
     * yang sama). Retur menambah stok, jadi tidak ada pemeriksaan stok (baris stok yang belum ada dibuat otomatis).
     *
     * @param  Collection<int, DeliveryNoteItem>  $items
     * @param  Collection<string, Stock>  $stocks
     * @return list<string>
     */
    private function collectStockErrors(Collection $items, Collection $stocks, bool $isReturn): array {
        $errors   = [];
        $required = [];

        foreach ($items as $item) {
            if (! $this->isStockMutatingLine($item)) {
                continue;
            }

            $stockKey  = "{$item->item_id}-{$item->source_warehouse_id}";
            $stock     = $stocks->get($stockKey);
            $itemLabel = "{$item->item->code} - {$item->item->item_name}";

            if ($isReturn) {
                // Retur menambah stok: baris stok yang belum ada dibuat otomatis (butuh satuan default barang).
                if (! $stock && ! $item->item->defaultUom) {
                    $errors[$stockKey] = "Item {$itemLabel} tidak memiliki satuan default, sehingga baris stok di {$item->sourceWarehouse?->name} tidak dapat dibuat";
                }

                continue;
            }
            if (! $stock) {
                $errors[] = "Item {$itemLabel} is not in {$item->sourceWarehouse?->name} stock";

                continue;
            }

            $quantity            = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $required[$stockKey] = ($required[$stockKey] ?? 0) + $quantity;
            if ($stock->actual_quantity < $required[$stockKey]) {
                $stockUnitName = $stock->unit?->name;
                $orderUnitName = $item->unit?->name;
                $errors[]      = "Item {$itemLabel} in {$item->sourceWarehouse?->name} stock is {$stock->actual_quantity} {$stockUnitName} but you need {$required[$stockKey]} {$stockUnitName} ({$item->quantity} {$orderUnitName})";
            }
        }

        return array_values($errors);
    }

    /**
     * Baris yang memutasi stok: bukan asset, bukan jasa AssetService (SO/IO), dan barangnya barang stok.
     * Baris lain dilewati di validasi, pembuatan baris stok, dan loop mutasi.
     */
    private function isStockMutatingLine(DeliveryNoteItem $item): bool {
        if ($item->asset_id) {
            return false;
        }
        if (($item->referenceable instanceof SalesOrderItem || $item->referenceable instanceof InternalOrderItem)
            && $item->referenceable->referenceable_type === AssetService::class) {
            return false;
        }

        return (bool) $item->item->is_stock_item;
    }

    /** Cek ulang di bawah lock: Asset bebas harus masih `active` saat approve (bisa berubah sejak validasi). */
    private function assertFreeAssetStillActive(string $assetId): void {
        $active = Asset::where('id', $assetId)->whereJsonContains('status', FormStatus::ACTIVE->value)->lockForUpdate()->exists();
        if (! $active) {
            throw new LogicException(__('sales/offSource.asset_not_active'));
        }
    }

    /** Dispatch the asset transition once for this document row. */
    private function handleAssetDeliveryItem(DeliveryNoteItem $item, DeliveryNote $deliveryNote, bool $returnAgainst): void {
        $isRentSo = $item->referenceable instanceof SalesOrderItem
            ? (bool) ($item->referenceable->salesOrder?->is_rent ?? false)
            : false;

        // Baris Asset bebas (tanpa sumber SO) dijual: tidak perlu rentable, tidak dapat diretur.
        if (blank($item->referenceable_id)) {
            if ($returnAgainst) {
                throw new LogicException(__('inventory/deliveryNote.free_asset_cannot_be_returned'));
            }

            $this->assertFreeAssetStillActive($item->asset_id);
            event(new AssetSoldViaDelivery($item));

            return;
        }

        // Hanya alur sewa (SO rental / retur) yang mewajibkan rentable; SO penjualan menjual Asset.
        if (($isRentSo || $returnAgainst) && ! $item->asset?->is_rentable) {
            throw new LogicException(__('asset/asset.asset_not_rentable'));
        }

        if ($returnAgainst) {
            event(new AssetRentalReturnApproved($item));
        } elseif ($isRentSo) {
            event(new AssetRentalDeliveryApproved($item));
        } else {
            event(new AssetSoldViaDelivery($item));
        }
    }

    public function onRejected(Model $deliveryNote): mixed {
        $deliveryNote->update([
            'status' => FormStatus::REJECTED,
        ]);

        return $deliveryNote;
    }

    public function cancel(Model $deliveryNote): mixed {
        DB::transaction(function () use ($deliveryNote) {
            ApprovalInstance::lockForDocument($deliveryNote);
            $deliveryNote->update([
                'status' => FormStatus::CANCELED,
            ]);

            $this->reverseAssetSales($deliveryNote);
        });

        return $deliveryNote;
    }

    /**
     * Balik efek penjualan aset (MarkAssetSoldFromDelivery) saat DN penjualan dibatalkan: kurangi sold_quantity, pulihkan
     * status/jadwal penyusutan, dan batalkan asset movement SELL (status canceled, bukan dihapus, agar jejak tetap ada).
     * Hanya baris yang benar-benar terkirim (processed_at terisi); processed_at dikosongkan sehingga cancel ulang idempoten.
     * Retur DN dan baris sewa tidak diubah: efeknya dibalik lewat alur retur sewa, bukan lewat cancel DN.
     */
    private function reverseAssetSales(DeliveryNote $deliveryNote): void {
        if ($deliveryNote->return_against_id) {
            return;
        }

        $lines = $deliveryNote->items()
            ->whereNotNull('asset_id')
            ->whereNotNull('processed_at')
            ->get()
            ->reject(fn (DeliveryNoteItem $line) => $line->referenceable instanceof SalesOrderItem
                && (bool) ($line->referenceable->salesOrder?->is_rent ?? false));

        foreach ($lines as $line) {
            $asset = Asset::query()->whereKey($line->asset_id)->lockForUpdate()->first();
            $line->update(['processed_at' => null]);

            if (! $asset) {
                continue;
            }

            $asset->reduceSoldQuantity((float) $line->quantity);

            $movement = AssetMovement::query()
                ->where('reference_type', DeliveryNote::class)
                ->where('reference_id', $deliveryNote->id)
                ->where('purpose', AssetMovementPurpose::SELL->value)
                ->whereJsonDoesntContain('status', FormStatus::CANCELED->value)
                ->whereHas('items', fn ($q) => $q->where('asset_id', $line->asset_id))
                ->first();
            $movement?->update(['status' => [FormStatus::CANCELED]]);
        }
    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
