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
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\EffectiveLines;
use App\Services\Core\LocaleNumberFormat;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\PriceCorrections;
use App\Services\Inventory\Cancellation\DeliveryNoteCancellation;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
        $data['items']      = Utils::numberRows($data['items']);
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
        $data['items']      = Utils::numberRows($data['items']);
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
        // sehingga penolakan di sana tidak lagi membatalkan efek submit (kode, cadangan stok).
        // Task 11.1, review 12 Desember 2026.
        $periods = app(FiscalPeriodService::class);
        $periods->assertDocumentDateCanBeSubmitted($periods->bookingDate($deliveryNote->delivery_date ?? now()), Auth::user(), $deliveryNote);

        DB::beginTransaction();

        // Pesanan bisa dibatalkan selagi Delivery Note masih draft: ditolak di bawah kunci barisnya. Retur tidak diperiksa.
        if ($deliveryNote->return_against_id === null) {
            $orderTable = $deliveryNote->referenceable_type === SalesOrder::class ? 'sales_orders' : 'internal_orders';
            try {
                SourceDocumentGuard::assertLineSourcesNotVoided(DeliveryNote::class, $deliveryNote->id, [$orderTable => [$deliveryNote->referenceable_id]]);
            } catch (ValidationException) {
                DB::rollBack();

                throw ValidationException::withMessages(['status' => __('inventory/deliveryNote.source_order_not_active')]);
            }
        }

        if ($deliveryNote->return_against_id === null && $deliveryNote->referenceable_type === SalesOrder::class
            && SourceDocumentGuard::hasCompletedOrder('sales_orders', [$deliveryNote->referenceable_id], lock: true)) {
            DB::rollBack();

            throw SourceDocumentGuard::completedOrderError();
        }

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

        DB::commit();
        $deliveryNote->checkApproval();

        return $deliveryNote;
    }

    /**
     * Pengiriman melebihi baris pesanan sumber. Toleransi kosong = tidak boleh lebih (29 Desember 2026), kecuali baris sewa:
     * retur sewa juga menaikkan `delivered_quantity`, jadi pengiriman ulang akan selalu dianggap lebih. Baris sumber
     * dikunci; dipanggil di dalam transaksi ajukan dan setujui.
     *
     * @param  Collection<int, DeliveryNoteItem>  $items
     * @return list<string>
     */
    public function overDeliveryErrors(Collection $items): array {
        $configured = SalesSetting::current()->over_delivery_tolerance_percent;
        $tolerance  = $configured ?? 0;
        $calculator = app(ToleranceCalculator::class);
        $errors     = [];
        $sourceRows = $items
            ->filter(fn (DeliveryNoteItem $item): bool => $item->referenceable instanceof SalesOrderItem || $item->referenceable instanceof InternalOrderItem)
            ->reject(fn (DeliveryNoteItem $item): bool => $configured === null && $this->isRentalLine($item))
            ->groupBy(fn (DeliveryNoteItem $item): string => $item->referenceable::class . '|' . $item->referenceable_id)
            ->sortKeys(); // urutan kunci baris sumber tetap
        foreach ($sourceRows as $group) {
            $sourceClass = $group->first()->referenceable::class;
            $source      = $sourceClass::whereKey($group->first()->referenceable_id)->lockForUpdate()->first();
            $requested   = $source ? (float) $group->sum(fn (DeliveryNoteItem $item): float => $item->quantityInSourceUnit($source)) : 0.0;
            if (! $source) {
                continue;
            }
            // Baris sewa: retur juga menaikkan `delivered_quantity`, jadi yang dihitung adalah unit yang sedang di luar.
            $used = $this->isRentalLine($group->first())
                ? $this->rentedOutQuantity($source, (string) $group->first()->delivery_note_id) + $this->concurrentlyDelivered($source)
                : (float) $source->delivered_quantity;
            if (! $calculator->exceeds($requested, (float) $source->quantity, $used, $tolerance)) {
                continue;
            }

            $errors[] = __('inventory/deliveryNote.over_delivery_tolerance_exceeded', [
                'remaining' => max(0, (float) $source->quantity - $used),
                'limit'     => $calculator->allowed((float) $source->quantity, $used, $tolerance),
            ]);
        }

        return $errors;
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
        // Pesanan bisa dibatalkan selagi Delivery Note menunggu persetujuan.
        $orderTable = $deliveryNote->referenceable_type === SalesOrder::class ? 'sales_orders' : 'internal_orders';
        // Header dikunci juga untuk retur (urutan kunci: header, baris, stok); hanya pengiriman yang ditolak.
        $problem = SourceDocumentGuard::problem($orderTable, $deliveryNote->referenceable_id, blocked: SourceDocumentGuard::VOIDED, lock: true);
        if (! $returnAgainst && $problem !== null) {
            DB::rollBack();

            throw ValidationException::withMessages(['status' => __('inventory/deliveryNote.source_order_not_active')]);
        }
        if (! $returnAgainst && $orderTable === 'sales_orders' && SourceDocumentGuard::hasCompletedOrder($orderTable, [$deliveryNote->referenceable_id], lock: true)) {
            DB::rollBack();

            throw SourceDocumentGuard::completedOrderError();
        }
        // Dibaca dari baris yang terkunci: pesanan bisa ditandai Selesai selagi retur menunggu kuncinya.
        $orderClosed = $problem !== null || SourceDocumentGuard::hasCompletedOrder($orderTable, [$deliveryNote->referenceable_id], lock: true);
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

        $toleranceErrors = $returnAgainst ? [] : $this->overDeliveryErrors($items);
        if ($toleranceErrors !== []) {
            DB::rollBack();

            throw ValidationException::withMessages(['items' => $toleranceErrors]);
        }

        // Retur: dokumen asal harus sudah disetujui dan masih berlaku, tiap baris menunjuk baris asalnya, dan kuantitas retur
        // (satuan baris asal) tidak melebihi sisa yang dapat diretur, dihitung ulang di bawah kunci baris asal. Dilakukan sebelum
        // mutasi apa pun supaya penolakan tidak meninggalkan efek samping, dan sebelum kunci stok: urutan kunci (baris asal lalu stok) sama dengan
        // pembatalan dokumen (`DeliveryNoteCancellation::lockSources` lalu stok) sehingga tidak saling tunggu.
        if ($returnAgainst) {
            $returnErrors = $this->collectReturnErrors($deliveryNote, $returnAgainst, $items);
            if ($returnErrors !== []) {
                DB::rollBack();

                throw ValidationException::withMessages(['items' => $returnErrors]);
            }
        }

        // Preload all needed stocks in one query to avoid N+1
        /** @var Collection<string, Stock> $stocks */
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            // Retur: gudang baris pesanan ikut dikunci, reservasinya dipulihkan di sana.
            ->whereIn('warehouse_id', $items->pluck('source_warehouse_id')
                ->merge($returnAgainst ? $items->pluck('referenceable.source_warehouse_id') : [])
                ->filter()->unique()->values())
            ->with(['unit'])
            ->orderBy('id')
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

        $totalPicked  = 0;
        $applications = app(StockReturnApplications::class);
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
                    DerivedQuantity::add($item->referenceable, 'delivered_quantity', $item->quantityInSourceUnit($item->referenceable));
                }

                // Retur sewa: baris asal mencatat yang sudah diretur (sudah diperiksa `collectReturnErrors`).
                if ($returnAgainst && $this->isRentalLine($item)) {
                    $origin = $item->returnAgainstItem()->lockForUpdate()->first();
                    DerivedQuantity::add($origin, 'returned_quantity', $item->quantityInSourceUnit($origin));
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
                DerivedQuantity::add($item->referenceable, 'delivered_quantity', $item->quantityInSourceUnit($item->referenceable));

                continue;
            }

            // Requirement 1.4, spec asset-rental-migration: gate rental lama
            // ($item->item->type == 'vehicle') dihapus total — kelayakan rental
            // sekarang murni ditentukan Item.is_fixed_asset (branch di atas).
            if (! $isFree) {
                if ($returnAgainst) {
                    DerivedQuantity::add($item->referenceable, 'delivered_quantity', -$item->quantityInSourceUnit($item->referenceable));
                } else {
                    DerivedQuantity::add($item->referenceable, 'delivered_quantity', $item->quantityInSourceUnit($item->referenceable));
                }
            }

            // Retur: `returned_quantity` baris asal bertambah dalam satuan baris asal (bukan satuan stok, sama dengan
            // `unreturned_quantity`), di bawah kunci baris itu (Req 1.7). Berlaku untuk baris stok maupun non-stok.
            $returnAgainstItem = null;
            $originQuantity    = 0.0;
            if ($returnAgainst) {
                $returnAgainstItem = $item->returnAgainstItem()->lockForUpdate()->first();
                $originQuantity    = $item->quantityInSourceUnit($returnAgainstItem);
                $returnAgainstItem->update([
                    'returned_quantity' => DerivedQuantity::normalize($returnAgainstItem->returned_quantity + $originQuantity, (float) $returnAgainstItem->quantity),
                ]);
            }

            if (! $item->item->is_stock_item) {
                if ($returnAgainst) {
                    $applications->record($deliveryNote, $item->id, $returnAgainstItem->id, null, 0.0, $originQuantity, $isFree ? 0.0 : $item->quantityInSourceUnit($item->referenceable));
                }

                continue;
            }

            // update stock
            $stockKey = "{$item->item_id}-{$item->source_warehouse_id}";
            /** @var Stock|null $stock */
            $stock = $stocks->get($stockKey);

            // Keberadaan baris stok dan kecukupan jumlah sudah dijamin collectStockErrors() di atas.
            $quantity       = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $rentedQuantity = $stock->rented_quantity ?? 0;
            $queue          = $stock->stock_queue;

            if ($returnAgainst) {
                // Layer yang kembali ke queue hanya porsi yang diretur dari layer baris asal (bukan seluruh layer asal),
                // dan hanya sebesar kapasitas yang belum dipakai retur aktif lain atas baris asal yang sama.
                $layers = $this->returnLayers($returnAgainstItem, (float) $quantity, $applications);
                // Faktur yang menilai barang ini batal sesudah barang keluar: kembali pada harga koreksinya. Jurnal retur
                // memakai harga layer, jadi porsi HPP ikut terbalik tanpa jurnal koreksi tersendiri.
                [$layers] = app(PriceCorrections::class)->repriceIssued(
                    $layers,
                    (string) $item->source_warehouse_id,
                    (string) StockLedgerEntry::query()->where('referenceable_type', DeliveryNote::class)->where('referenceable_id', $returnAgainst->getKey())->min('id'),
                );
                $amountPicked = StockQueue::value($layers);
                $totalPicked += $amountPicked;
                $item->update(['valuation_rates' => $layers]);
                $stock->fill([
                    'quantity'    => $stock->quantity + $quantity,
                    'stock_queue' => [
                        ...$queue,
                        ...array_map(static function (array $layer): array {
                            unset($layer['origin_index']);

                            return $layer;
                        }, $layers),
                    ],
                ]);
                $stock->save();
                // Baris bebas tidak punya reservasi; pesanan batal atau Selesai tidak mencadangkan lagi. Nol tetap dicatat:
                // pembatalan retur membaca nilai kosong sebagai dokumen lama.
                if (! $isFree) {
                    $item->update(['reservation_released' => $orderClosed ? 0.0 : $this->restoreReturnedReservation($toReference, $item, $stock, $stocks, (float) $quantity)]);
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
                    'balance_stock_value'        => StockQueue::value($stock->stock_queue),
                    'change_in_stock_value'      => $amountPicked,
                    'stock_queue'                => $stock->stock_queue,
                    'referenceable_type'         => DeliveryNote::class,
                    'referenceable_id'           => $deliveryNote->id,
                    'transaction_date'           => $deliveryNote->delivery_date,
                ]);
                $applications->record($deliveryNote, $item->id, $returnAgainstItem->id, $stock->id, (float) $quantity, $originQuantity, $isFree ? 0.0 : $item->quantityInSourceUnit($item->referenceable), $layers);
            } else {
                // FIFO melintasi batas layer: pengambilan melebihi satu layer dilanjutkan ke layer berikutnya.
                [$remainingQueue, $picked] = StockQueue::pick($queue, (float) $quantity, (float) $rentedQuantity);
                $amountPicked              = StockQueue::value($picked);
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
                    // Pengurangan reservasi terpotong di nol; jumlah yang benar-benar dilepas dicatat di baris agar
                    // pembatalan mengembalikan persis itu (bukan seluruh kuantitas baris).
                    $held     = (float) (((array) ($stock->details['reservations'] ?? []))[$toReference->code] ?? 0);
                    $released = min((float) $quantity, $held);
                    $item->update(['reservation_released' => $released]);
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
                    'balance_stock_value'        => StockQueue::value($stock->stock_queue),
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
                $errors[] = __('inventory/stock.not_in_warehouse', ['item' => $itemLabel, 'warehouse' => $item->sourceWarehouse?->name]);

                continue;
            }

            $quantity            = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $required[$stockKey] = ($required[$stockKey] ?? 0) + $quantity;
            if ($stock->actual_quantity < $required[$stockKey]) {
                $stockUnitName = $stock->unit?->name;
                $orderUnitName = $item->unit?->name;
                $errors[]      = __('inventory/stock.insufficient', [
                    'item'      => $itemLabel,
                    'warehouse' => $item->sourceWarehouse?->name,
                    'available' => LocaleNumberFormat::format((float) $stock->actual_quantity, 2) . " {$stockUnitName}",
                    'needed'    => LocaleNumberFormat::format((float) $required[$stockKey], 2) . " {$stockUnitName}",
                    'ordered'   => LocaleNumberFormat::format((float) $item->quantity, 2) . " {$orderUnitName}",
                ]);
            }
        }

        return array_values($errors);
    }

    /**
     * Kumpulkan pesan error retur: dokumen asal tidak boleh dibatalkan dan bukan retur; tiap
     * baris yang menyentuh `returned_quantity` (sewa aset, atau bukan asset dan bukan jasa AssetService) wajib menunjuk baris asal dengan barang
     * yang sama; total retur per baris asal (satuan baris asal) tidak boleh melebihi sisa `quantity - returned_quantity`.
     * Baris asal dikunci (urut id) sebelum dibaca.
     *
     * @param  Collection<int, DeliveryNoteItem>  $items
     * @return list<string>
     */
    private function collectReturnErrors(DeliveryNote $deliveryNote, DeliveryNote $returnAgainst, Collection $items): array {
        $errors = [];

        $origin       = DB::table('delivery_notes')->where('id', $returnAgainst->getKey())->lockForUpdate()->first(['status', 'return_against_id']);
        $originStatus = \is_string($origin?->status) ? (array) json_decode($origin->status, true) : [];
        if ($origin === null
            || $origin->return_against_id !== null
            || ! \in_array(FormStatus::DELIVERED->value, $originStatus, true)
            || \in_array(FormStatus::CANCELED->value, $originStatus, true)) {
            $errors[] = __('inventory/deliveryNote.return_origin_not_returnable');
        }

        if ($items->contains(fn (DeliveryNoteItem $item): bool => $this->isAssetServiceLine($item))) {
            $errors[] = __('inventory/deliveryNote.service_line_cannot_be_returned');
        }

        $tracked = $items->filter(fn (DeliveryNoteItem $item): bool => $this->isRentalLine($item) || (! $item->asset_id && ! $this->isAssetServiceLine($item)));
        $sources = DeliveryNoteItem::query()
            ->whereIn('id', $tracked->pluck('return_against_item_id')->filter()->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $requested = [];
        foreach ($tracked as $item) {
            $source = $item->return_against_item_id ? $sources->get($item->return_against_item_id) : null;
            if (! $item->return_against_item_id) {
                $errors[] = __('finances/returnAgainst.source_required');

                continue;
            }
            if (! $source || $source->delivery_note_id !== $returnAgainst->getKey() || $source->item_id !== $item->item_id || $source->asset_id !== $item->asset_id
                || strcasecmp((string) $source->referenceable_id, (string) $item->referenceable_id) !== 0) {
                $errors[] = __('inventory/deliveryNote.return_source_invalid');

                continue;
            }

            $requested[$source->id] = ($requested[$source->id] ?? 0.0) + $item->quantityInSourceUnit($source);
            $remaining              = (float) $source->quantity - (float) $source->returned_quantity;
            if ($requested[$source->id] > $remaining + 0.0001) {
                $errors[] = __('finances/returnAgainst.quantity_exceeds_remaining', ['max' => max(0.0, $remaining)]);
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Sisa yang masih bisa dikirim per baris aset SO sewa: qty pesanan dikurangi yang sedang di luar (pengiriman yang
     * berlaku, bersih dari retur). `undelivered_quantity` tidak bisa dipakai: retur sewa juga menaikkan `delivered_quantity`.
     *
     * @return array<string, float> id baris SO => sisa (satuan baris SO)
     */
    public function redeliverableQuantities(SalesOrder $salesOrder): array {
        if (! $salesOrder->is_rent) {
            return [];
        }

        $remaining = [];
        foreach ($salesOrder->items()->whereNotNull('asset_id')->get() as $soItem) {
            $remaining[$soItem->id] = max(0.0, round((float) $soItem->quantity - $this->rentedOutQuantity($soItem), 6));
        }

        return $remaining;
    }

    /**
     * Unit aset sewa baris SO yang sedang di luar (satuan baris SO): pengiriman yang berlaku, bersih dari retur.
     * `$exceptNoteId` = Delivery Note yang sedang disimpan atau disetujui.
     */
    public function rentedOutQuantity(SalesOrderItem $soItem, ?string $exceptNoteId = null): float {
        return (float) EffectiveLines::of(DeliveryNoteItem::where('referenceable_type', SalesOrderItem::class)
            ->where('referenceable_id', $soItem->id)
            ->when($exceptNoteId !== null, fn ($query) => $query->where('delivery_note_id', '!=', $exceptNoteId)), 'deliveryNote')
            ->sum(fn (DeliveryNoteItem $row) => $row->quantityInSourceUnit($soItem));
    }

    /**
     * Pengiriman atau retur yang selesai selagi transaksi ini menunggu kunci baris pesanan: `rentedOutQuantity()` membaca
     * keadaan awal transaksi, sedangkan `$lockedLine` memuat nilai terkini. Retur ikut terhitung sebagai terkirim (menolak,
     * bukan meloloskan); pengguna cukup mengulang.
     */
    private function concurrentlyDelivered(SalesOrderItem $lockedLine): float {
        return max(0.0, (float) $lockedLine->delivered_quantity - (float) SalesOrderItem::whereKey($lockedLine->id)->value('delivered_quantity'));
    }

    /**
     * Reservasi retur dipulihkan di gudang baris pesanan (barang boleh masuk gudang lain; sejalan `incomings` PO, W10A-2),
     * paling banyak sebesar sisa pesanan yang belum dicadangkan di gudang itu.
     *
     * @param  Collection<string, Stock>  $stocks  stok terkunci, termasuk gudang baris pesanan
     * @return float jumlah yang dipulihkan, satuan stok gudang baris pesanan
     */
    private function restoreReturnedReservation(Model $order, DeliveryNoteItem $item, Stock $returnStock, Collection $stocks, float $quantity): float {
        $warehouseId = $item->referenceable->source_warehouse_id ?: $item->source_warehouse_id;
        $stock       = $stocks->get("{$item->item_id}-{$warehouseId}");
        if (! $stock) {
            return 0.0;
        }

        $remaining = self::undelivered($order, $stock);
        $held      = (float) (((array) ($stock->details['reservations'] ?? []))[$order->code] ?? 0);
        $restored  = max(0.0, min($quantity * (float) ($returnStock->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1), round($remaining - $held, 6)));
        if ($restored > 0) {
            $stock->updateDetails('increment', 'reservations', $order->code, $restored);
        }

        return $restored;
    }

    /** Sisa kirim pesanan untuk barang dan gudang `$stock`, dalam satuan stok: batas reservasi yang boleh dipegangnya. */
    public static function undelivered(Model $order, Stock $stock): float {
        return (float) $order->items()->where('item_id', $stock->item_variant_id)->get()
            ->filter(fn (Model $row): bool => blank($row->getAttributes()['asset_id'] ?? null)
                && ($row->source_warehouse_id ?: $stock->warehouse_id) === $stock->warehouse_id)
            ->sum(fn (Model $row): float => max(0.0, (float) $row->quantity - (float) $row->delivered_quantity) * (float) ($row->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1));
    }

    /** Baris sewa aset (SO rental). */
    private function isRentalLine(DeliveryNoteItem $item): bool {
        return $item->asset_id
            && $item->referenceable instanceof SalesOrderItem
            && (bool) ($item->referenceable->salesOrder?->is_rent ?? false);
    }

    /**
     * Layer yang kembali ke queue pada retur: dari layer `valuation_rates` baris asal sesuai urutan, sebesar `$quantity`
     * (satuan stok), dibatasi kapasitas tiap layer yang belum dipakai retur aktif lain atas baris asal yang sama. Tiap layer
     * membawa `origin_index` (posisinya di baris asal) agar kapasitasnya dapat dihitung dari jejak penerapan. Kuantitas yang
     * baris asalnya tidak punya layer (mis. antrean kosong saat dikirim) kembali tanpa layer, seperti pengiriman maju.
     *
     * @return list<array<string, mixed>>
     */
    private function returnLayers(DeliveryNoteItem $origin, float $quantity, StockReturnApplications $applications): array {
        $used   = $applications->usedLayerQuantities(DeliveryNote::class, (string) $origin->id);
        $need   = $quantity;
        $layers = [];
        foreach (array_values((array) ($origin->valuation_rates ?? [])) as $index => $layer) {
            if ($need <= 0.000001) {
                break;
            }
            $capacity = (float) $layer['quantity'] - ($used[$index] ?? 0.0);
            if ($capacity <= 0.000001) {
                continue;
            }

            $take     = min($capacity, $need);
            $layers[] = [...$layer, 'quantity' => $take, 'origin_index' => $index];
            $need -= $take;
        }

        return $layers;
    }

    private function isAssetServiceLine(DeliveryNoteItem $item): bool {
        return ($item->referenceable instanceof SalesOrderItem || $item->referenceable instanceof InternalOrderItem)
            && $item->referenceable->referenceable_type === AssetService::class;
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
        $active = Asset::withoutGlobalScope('branch')->where('id', $assetId)->whereJsonContains('status', FormStatus::ACTIVE->value)->lockForUpdate()->exists();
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

        if ($returnAgainst && ! $isRentSo) {
            throw new LogicException(__('inventory/deliveryNote.sold_asset_cannot_be_returned'));
        }

        // Hanya alur sewa (SO rental / retur) yang mewajibkan rentable; SO penjualan menjual Asset. Tanpa scope cabang: aset
        // bisa pindah cabang sesudah dipesan atau selama disewa.
        if (($isRentSo || $returnAgainst) && ! Asset::withoutGlobalScope('branch')->whereKey($item->asset_id)->value('is_rentable')) {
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

    /** Header pesanan dikunci `Controller::cancel` sebelum baris dokumen (urutan yang sama dengan persetujuan). */
    public function cancelLockQuery(DeliveryNote $deliveryNote): QueryBuilder {
        return SourceDocumentGuard::orderLockQuery($deliveryNote->referenceable_type === SalesOrder::class ? 'sales_orders' : 'internal_orders', [$deliveryNote->referenceable_id]);
    }

    public function cancel(Model $deliveryNote): mixed {
        DB::transaction(function () use ($deliveryNote) {
            ApprovalInstance::lockForDocument($deliveryNote);
            // Dokumen yang sudah disetujui dibatalkan beserta seluruh efeknya (keputusan pemilik produk 13 Desember 2026):
            // penolakan (faktur/retur aktif, stok terpakai, periode tertutup) terjadi sebelum penulisan apa pun.
            app(DeliveryNoteCancellation::class)->reverseEffects($deliveryNote);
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
            $asset = Asset::withoutGlobalScope('branch')->whereKey($line->asset_id)->lockForUpdate()->firstOrFail();
            $line->update(['processed_at' => null]);

            // Unit yang sudah dipulihkan retur faktur tidak dikurangi dua kali.
            $asset->reduceSoldQuantity((float) $line->quantity - (float) $line->returned_quantity);

            $movement = AssetMovement::withoutGlobalScope('branch')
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
