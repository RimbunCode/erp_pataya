<?php

namespace App\Services\Purchase;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Events\Core\DocumentSubmitted;
use App\Events\Purchase\Order\PurchaseOrderReceiveStatusRecalculationRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Events\Purchase\Request\PurchaseRequestReceiveStatusRecalculationRequested;
use App\Jobs\Asset\RecalculateAssetPurchaseValuationJob;
use App\Models\Asset\Asset;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Core\ModelConnection;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseSetting;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Returns\ReturnedQuantityRestorer;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use App\Services\Purchase\Cancellation\PurchaseReceiptCancellation;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class PurchaseReceiptService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data) {
        $data['purchase_order_id'] = $data['purchase_order']['id'];
        $data['supplier_id']       = $data['supplier']['id'];
        $data['return_against_id'] = $data['return_against']['id'] ?? null;

        return $data;
    }

    private function fillItemRelations(array $data, array $units = [], array $purchaseOrderItems = []) {
        $unit                = $units[$data['unit']['id']] ?? null;
        $purchaseOrderItemId = $data['purchase_order_item_id'] ?? null;
        $isOffPo             = ! $purchaseOrderItemId;

        // Akun baris tidak diterima dari input: dikosongkan pada create dan update draft sampai engine mencatatnya
        // (Q-P2-24, Task 12.1).
        $data['posted_account_id'] = null;
        // Nilai GL per baris juga hanya dicatat service saat approve, tidak pernah dari input klien.
        $data['gl_value'] = null;

        // Baris di luar PO (spec purchase-receipt-off-po-items): item_id dari input
        // `item.id`; kolom substitusi hanya berlaku di baris tanpa PO Item.
        $data['purchase_order_item_id']          = $purchaseOrderItemId;
        $data['item_id']                         = $isOffPo ? $data['item']['id'] : $purchaseOrderItems[$purchaseOrderItemId]->item_id;
        $data['replaces_purchase_order_item_id'] = $isOffPo ? ($data['replaces_purchase_order_item_id'] ?? null) : null;
        $data['replaced_quantity']               = $data['replaces_purchase_order_item_id'] ? ($data['replaced_quantity'] ?? null) : null;
        $data['item_unit_id']                    = $data['unit']['id'];
        $data['conversion_factor']               = $unit?->conversion_factor ?? 1;
        $data['target_warehouse_id']             = $data['target_warehouse']['id'] ?? ($isOffPo ? null : $purchaseOrderItems[$purchaseOrderItemId]->target_warehouse_id);

        return $data;
    }

    private function batchLoadPurchaseOrderItems(array $data): array {
        $ids = collect($data['items'])->pluck('purchase_order_item_id')->filter()->unique()->values();

        return PurchaseOrderItem::whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    public function create(array $data): Model {
        $data['code']       = FormatingSeries::generate(PurchaseReceipt::class, $data, true);
        $purchaseReceipt    = PurchaseReceipt::create($this->fillRelations($data));
        $units              = $this->batchLoadUnits($data);
        $purchaseOrderItems = $this->batchLoadPurchaseOrderItems($data);
        $data['items']      = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item                      = $this->fillItemRelations($item, $units, $purchaseOrderItems);
            $item['purchase_order_id'] = $purchaseReceipt->purchase_order_id;
            $purchaseReceipt->items()->create($item);
        }

        return $purchaseReceipt;
    }

    public function update(Model $purchaseReceipt, array $data): Model {
        $purchaseReceipt->fillForUpdate($this->fillRelations($data));

        $purchaseReceipt->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $purchaseReceipt->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');
        $units              = $this->batchLoadUnits($data);
        $purchaseOrderItems = $this->batchLoadPurchaseOrderItems($data);
        $data['items']      = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item                      = $this->fillItemRelations($item, $units, $purchaseOrderItems);
            $item['purchase_order_id'] = $purchaseReceipt->purchase_order_id;

            if (Ulid::isValid($item['id'])) {
                $existingItems->get($item['id'])?->update($item);

                continue;
            }

            $purchaseReceipt->items()->create($item);
        }

        return $purchaseReceipt;
    }

    public function submit(Model $purchaseReceipt): mixed {
        // Pra-pemeriksaan periode juga di awal submit: dengan auto-approve, `onApproved` berjalan sesudah submit ter-commit,
        // sehingga penolakan di sana tidak lagi membatalkan efek submit (kode, cadangan stok, pembatalan draft lain).
        // Task 11.1, review 12 Desember 2026.
        $periods = app(FiscalPeriodService::class);
        $periods->assertDocumentDateCanBeSubmitted($periods->bookingDate($purchaseReceipt->date ?? now()), Auth::user(), $purchaseReceipt);

        if ($purchaseReceipt->return_against_id !== null) {
            $returned = [];
            foreach ($purchaseReceipt->items()->with('returnAgainstItem')->get() as $item) {
                if ($item->returnAgainstItem) {
                    $returned[$item->return_against_item_id] = ($returned[$item->return_against_item_id] ?? 0.0)
                        + $this->quantityInOriginUnit($item, $item->returnAgainstItem);
                }
            }
            $assetErrors = app(AssetPurchaseReturn::class)->returnErrors($returned);
            if ($assetErrors !== []) {
                throw ValidationException::withMessages(['items' => $assetErrors]);
            }
        }

        DB::beginTransaction();

        // PO bisa dibatalkan selagi Purchase Receipt masih draft: ditolak di bawah kunci barisnya. Retur tidak diperiksa.
        if ($purchaseReceipt->return_against_id === null) {
            // Pesanan di header dan yang dirujuk baris (termasuk baris yang digantikan) dikunci sekali, urut id, supaya dua
            // penerimaan yang saling silang tidak saling menunggu.
            $lineIds = $purchaseReceipt->items()->get(['purchase_order_item_id', 'replaces_purchase_order_item_id'])
                ->flatMap(fn (PurchaseReceiptItem $item): array => [$item->purchase_order_item_id, $item->replaces_purchase_order_item_id])
                ->filter();

            try {
                SourceDocumentGuard::assertNotVoided('purchase_orders', DB::table('purchase_order_items')->whereIn('id', $lineIds)
                    ->pluck('purchase_order_id')->push($purchaseReceipt->purchase_order_id));
            } catch (ValidationException) {
                DB::rollBack();

                throw ValidationException::withMessages(['status' => __('purchase/purchaseReceipt.validation.source_order_not_active')]);
            }
        }

        if ($purchaseReceipt->return_against_id === null && SourceDocumentGuard::hasCompletedOrder('purchase_orders', [$purchaseReceipt->purchase_order_id], lock: true)) {
            DB::rollBack();

            throw SourceDocumentGuard::completedOrderError();
        }

        $purchaseReceipt->update([
            'code' => FormatingSeries::generate(PurchaseReceipt::class, $purchaseReceipt),
        ]);
        event(new DocumentSubmitted($purchaseReceipt, $purchaseReceipt->purchaseOrder));

        // Requirement FR3 (spec document-connection-coverage): retur tercatat ke receipt
        // yang diretur. Arah mengikuti DocumentSubmitted: model = asal, reference = retur.
        $returnAgainst = $purchaseReceipt->returnAgainst;
        if ($returnAgainst) {
            ModelConnection::createConnection([
                'model'     => $returnAgainst,
                'reference' => $purchaseReceipt,
            ]);
        }
        DB::commit();
        $purchaseReceipt->checkApproval();

        return $purchaseReceipt;
    }

    public function amend(Model $model): mixed {
        return $model;
    }

    public function onApproved(Model $purchaseReceipt): mixed {
        // Tanggal pembukuan = tanggal dokumen (D-21, diperluas ke titik posting lain pada 12 Desember 2026, Task 11.1).
        // Periode tertutup atau tak terdefinisi menolak approve sebelum efek apa pun (hanya bila penegakan periode aktif).
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate($purchaseReceipt->date ?? now());
        $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());

        DB::beginTransaction();
        $returnAgainst = $purchaseReceipt->returnAgainst;
        // PO bisa dibatalkan selagi Purchase Receipt menunggu persetujuan.
        // Header dikunci juga untuk retur (urutan kunci: header, baris, stok); hanya penerimaan yang ditolak.
        $problem = SourceDocumentGuard::problem('purchase_orders', $purchaseReceipt->purchase_order_id, blocked: SourceDocumentGuard::VOIDED, lock: true);
        // Retur: header penerimaan asal dikunci sebelum baris PO, sama dengan batal dan amend aset (header, baris pesanan,
        // baris penerimaan, aset).
        if ($returnAgainst) {
            DB::table('purchase_receipts')->where('id', $returnAgainst->getKey())->lockForUpdate()->first(['id']);
        }
        if (! $returnAgainst && $problem !== null) {
            DB::rollBack();

            throw ValidationException::withMessages(['status' => __('purchase/purchaseReceipt.validation.source_order_not_active')]);
        }
        if (! $returnAgainst && SourceDocumentGuard::hasCompletedOrder('purchase_orders', [$purchaseReceipt->purchase_order_id], lock: true)) {
            DB::rollBack();

            throw SourceDocumentGuard::completedOrderError();
        }
        $purchaseReceipt->update([
            'status' => $returnAgainst ? FormStatus::RETURNED : FormStatus::RECEIVED,
        ]);

        // Dibaca ulang dengan kunci: PO bisa ditandai Selesai selagi penerimaan atau retur ini menunggu kuncinya.
        $purchaseOrder = $purchaseReceipt->purchaseOrder()->lockForUpdate()->first();
        $purchaseReceipt->setRelation('purchaseOrder', $purchaseOrder);

        $items = $purchaseReceipt->items()
            ->with([
                'item',
                'item.item',
                'item.defaultUom',
                'purchaseOrderItem',
                'replacesPurchaseOrderItem.item',
                'targetWarehouse',
                'returnAgainstItem',
            ])->get();

        // Guard: defaultUom (ItemVariant::defaultUom(), hasOne via join ke ItemUnit
        // yg unit_id-nya cocok default_unit_id) bisa null -- default_unit_id nullable,
        // atau ItemUnit konversi utk unit itu belum didaftarkan. Validasi di sini
        // (sebelum item dipakai di 2 loop bawah) supaya gagal jelas via error bag,
        // bukan ErrorException null property access di tengah proses approve.
        $missingDefaultUomItems = [];
        foreach ($items as $item) {
            if (! $item->item->defaultUom) {
                $missingDefaultUomItems[] = "Item {$item->item->code} tidak memiliki unit konversi default (defaultUom) terdaftar.";
            }
        }
        if (\count($missingDefaultUomItems) > 0) {
            DB::rollBack();
            throw ValidationException::withMessages([
                'items' => $missingDefaultUomItems,
            ]);
        }

        // Urutan kunci sama dengan faktur: baris PO (urut id), baru baris receipt dan stok.
        PurchaseOrderItem::query()
            ->whereIn('id', $items->flatMap(static fn (PurchaseReceiptItem $row): array => [
                $row->purchase_order_item_id,
                $row->replaces_purchase_order_item_id,
                $row->returnAgainstItem?->purchase_order_item_id,
                $row->returnAgainstItem?->replaces_purchase_order_item_id,
            ])->filter()->unique()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        // Guard sisa PO Item yang digantikan: dihitung ulang di bawah lock (validasi
        // request hanya melihat snapshot saat simpan). Gagal jelas via error bag.
        $replacedByItem = $returnAgainst
            ? collect()
            : $items->filter(fn ($row) => $row->replaces_purchase_order_item_id)
                ->groupBy('replaces_purchase_order_item_id');
        $replacedErrors  = [];
        $replacedFlagged = [];
        // Toleransi kosong = tidak boleh lebih dari pesanan (keputusan pemilik produk 29 Desember 2026).
        $receiptTolerance    = PurchaseSetting::current()->over_receipt_tolerance_percent ?? 0.0;
        $toleranceCalculator = app(ToleranceCalculator::class);
        foreach ($replacedByItem as $replacedId => $rows) {
            $locked    = PurchaseOrderItem::where('id', $replacedId)->lockForUpdate()->first();
            $requested = (float) $rows->sum('replaced_quantity');
            $remaining = $locked
                ? $toleranceCalculator->allowed((float) $locked->quantity, (float) $locked->received_quantity, $receiptTolerance)
                : 0;
            if (! $locked || $requested - $remaining > 0.0001) {
                $replacedFlagged[$replacedId] = true;
                $replacedErrors[]             = __('purchase/purchaseReceipt.validation.replaced_exceeds_remaining_on_approve', [
                    'item'      => $locked?->item?->code ?? $replacedId,
                    'remaining' => $remaining,
                    'quantity'  => $requested,
                ]);
            }
        }

        // Faktur mengikuti barang PO dan penerimaan mengikuti barang pengganti: bila jenisnya berbeda, biaya tercatat di akun
        // yang salah dan akun "diterima belum ditagih" tidak pernah kembali nol.
        foreach ($replacedByItem->flatten(1) as $row) {
            if ($row->replacesPurchaseOrderItem && ! $row->replacesPurchaseOrderItem->hasSameStockKind($row->item)) {
                $replacedErrors[] = __('purchase/purchaseReceipt.validation.replaced_other_stock_kind', ['item' => $row->item?->code ?? $row->item_id]);
            }
        }

        // Kuantitas baris normal + porsi yang digantikan baris pengganti dijumlahkan per PO Item
        // dalam satu batas (lock PO Item diambil di dalam guard). PO Item yang sudah ditolak
        // pemeriksaan sisa di atas dilewati agar tak ada pesan ganda.
        if (! $returnAgainst) {
            $guardRows = $items->map(fn ($row) => [
                'purchase_order_item_id'          => $row->purchase_order_item_id,
                'quantity'                        => $row->quantity,
                'conversion_factor'               => $row->conversion_factor,
                'replaces_purchase_order_item_id' => $row->replaces_purchase_order_item_id,
                'replaced_quantity'               => $row->replaced_quantity,
            ])->all();
            foreach (app(PurchaseReceiptToleranceGuard::class)->violations($guardRows, $receiptTolerance, $replacedFlagged, lock: true) as $violation) {
                $replacedErrors[] = __('purchase/purchaseReceipt.validation.over_receipt_tolerance_exceeded', [
                    'remaining' => $violation['remaining'],
                    'limit'     => $violation['limit'],
                ]);
            }
        }
        if (\count($replacedErrors) > 0) {
            DB::rollBack();
            throw ValidationException::withMessages(['items' => $replacedErrors]);
        }

        // Retur: dokumen asal harus sudah disetujui dan masih berlaku, tiap baris menunjuk baris asalnya, dan kuantitas retur
        // (satuan baris asal) tidak melebihi sisa yang dapat diretur, dihitung ulang di bawah kunci baris asal.
        if ($returnAgainst) {
            $returnErrors = $this->collectReturnErrors($purchaseReceipt, $returnAgainst, $items);
            if ($returnErrors !== []) {
                DB::rollBack();
                throw ValidationException::withMessages(['items' => $returnErrors]);
            }
        }

        // Gudang baris PO ikut dikunci (urut id): `incomings` dilepas di sana.
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('target_warehouse_id')->merge($items->map(fn ($row) => $row->purchaseOrderItem?->target_warehouse_id))->filter()->unique()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");
        $nonStockIds   = $this->nonStockItemIds($items, $returnAgainst);
        $missingStocks = [];
        foreach ($items as $item) {
            $stockKey = "{$item->item_id}-{$item->target_warehouse_id}";
            if ($stocks->has($stockKey) || isset($missingStocks[$stockKey]) || \in_array($item->item_id, $nonStockIds, true)) {
                continue;
            }

            $defaultUom               = $item->item->defaultUom;
            $missingStocks[$stockKey] = [
                'item_variant_id'   => $item->item_id,
                'warehouse_id'      => $item->target_warehouse_id,
                'conversion_factor' => $defaultUom->conversion_factor,
                'item_unit_id'      => $defaultUom->id,
                'stock_queue'       => [],
            ];
        }

        foreach ($missingStocks as $stockKey => $missingStock) {
            $stock = Stock::lockForUpdate()->firstOrCreate([
                'item_variant_id' => $missingStock['item_variant_id'],
                'warehouse_id'    => $missingStock['warehouse_id'],
            ], [
                'conversion_factor' => $missingStock['conversion_factor'],
                'item_unit_id'      => $missingStock['item_unit_id'],
                'stock_queue'       => $missingStock['stock_queue'],
            ]);

            $stocks->put($stockKey, $stock);
        }

        // Total nilai untuk GL (hanya ALUR-2 yang mengisi ini)
        $totalRatesForGL = 0;
        // Total nilai retur untuk GL: dihitung di dalam loop supaya baris tanpa
        // PO Item (di luar PO) tidak bergantung pada purchaseOrderItem->rate.
        $returnTotalForGL = 0;
        $applications     = app(StockReturnApplications::class);
        // Nilai GL per baris receipt (id baris => nilai), untuk jurnal stock per baris dan catatan akun (Task 12.1).
        $lineAmountsForGL = [];

        foreach ($items as $item) {
            if (\in_array($item->item_id, $nonStockIds, true)) {
                $returnAgainst
                    ? $this->returnNonStockItem($purchaseReceipt, $item, $purchaseOrder, $applications, $stocks)
                    : $this->receiveNonStockItem($item, $purchaseOrder, $stocks);

                continue;
            }

            $defaultUom              = $item->item->defaultUom;
            $defaultConvertionFactor = $defaultUom->conversion_factor;
            $stockKey                = "{$item->item_id}-{$item->target_warehouse_id}";
            $stock                   = $stocks->get($stockKey);
            if (! $stock) {
                continue;
            }

            $quantity = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $queue    = $stock->stock_queue;
            $poItem   = $item->purchaseOrderItem;

            // === RETURN HANDLING ===
            if ($returnAgainst) {
                // Lock returnAgainstItem sebelum baca-modifikasi-tulis (Req 1.3)
                $returnAgainstItem = $item->returnAgainstItem()->lockForUpdate()->first();
                // Layer queue yang dikurangi retur ini, dicatat di jejak penerapan agar pembatalan retur mengembalikannya persis.
                $taken = [];

                if ($poItem) {
                    // Entri queue dicari lewat baris receipt asal (`receipt_item_id`) dan dinilai dari rate entri itu:
                    // sejak diskon baris stok masuk nilai persediaan (22 November 2026, Req 14.3) rate entri yang
                    // sudah ditagih berupa rate bersih, tidak lagi sama dengan `rate` PO Item. Sisa yang layer asalnya
                    // sudah habis (mis. dikonsumsi FIFO oleh Delivery Note) diambil dari entri lain, terbaru lebih
                    // dulu, berapa pun rate-nya dan dinilai pada rate entri itu, agar queue tetap berkurang sebesar
                    // kuantitas retur. Entri valued (`is_valuated` true) diambil lebih dulu; entri pending (ALUR-1,
                    // bernilai harga PO kotor dan belum pernah didebit ke GL stok) baru disentuh bila entri valued
                    // tak mencukupi. Hanya bila queue tak cukup, sisanya dinilai pada rate PO Item tanpa
                    // mengurangi queue (kuantitas stok yang tak punya layer).
                    [$totalRate, $remainingReturn] = $this->takeFromQueue($queue, (float) $quantity, $item->return_against_item_id, null, $taken);
                    foreach ([true, false] as $valuated) {
                        if ($remainingReturn <= 0) {
                            break;
                        }
                        [$fallbackRate, $remainingReturn] = $this->takeFromQueue($queue, $remainingReturn, null, $valuated, $taken);
                        $totalRate += $fallbackRate;
                    }
                    if ($remainingReturn > 0) {
                        $totalRate += $this->baseStockRate($purchaseOrder, $poItem, $stock) * $remainingReturn;
                    }
                } else {
                    // Baris di luar PO: tarif dari entri queue milik baris receipt asal
                    // (receipt_item_id), bukan dari rate PO Item yang memang tak ada.
                    $totalRate       = 0;
                    $remainingReturn = $quantity;
                    for ($i = \count($queue) - 1; $i >= 0 && $remainingReturn > 0; $i--) {
                        if (($queue[$i]['receipt_item_id'] ?? null) !== $item->return_against_item_id) {
                            continue;
                        }
                        $take    = min($queue[$i]['quantity'], $remainingReturn);
                        $taken[] = [...$queue[$i], 'quantity' => $take];
                        $queue[$i]['quantity'] -= $take;
                        $totalRate += $queue[$i]['rate'] * $take;
                        $remainingReturn -= $take;
                    }
                    if ($remainingReturn > 0) {
                        $totalRate += $remainingReturn * ($stock->valuation_rate ?? 0);
                    }
                }
                // Jurnal dan kartu stok hanya membalik nilai yang pernah dibukukan: layer yang belum ditagih (`is_valuated`
                // false) tidak pernah berjurnal saat diterima. Sisa tanpa layer dianggap bernilai.
                $unbookedValue = StockQueue::value(array_filter($taken, static fn (array $layer): bool => ! ($layer['is_valuated'] ?? true)));
                $bookedValue   = round($totalRate - $unbookedValue, 6);
                $returnTotalForGL += $bookedValue;
                if ($bookedValue > 0) {
                    $lineAmountsForGL[$item->id] = ($lineAmountsForGL[$item->id] ?? 0) + $bookedValue;
                }

                $stock->update([
                    'stock_queue' => $queue,
                    'quantity'    => $stock->quantity - $quantity,
                ]);
                if ($poItem) {
                    $this->adjustIncoming($poItem, $this->toOrderUnit($poItem, $quantity, $stock->conversion_factor), 'increment', $purchaseOrder, $stocks);
                }
                // `returned_quantity` bertambah dalam satuan baris asal (bukan satuan stok, sama dengan `unreturned_quantity`).
                $originQuantity = $this->quantityInOriginUnit($item, $returnAgainstItem);
                DerivedQuantity::add($returnAgainstItem, 'returned_quantity', $originQuantity);
                $substitution  = null;
                $orderQuantity = $poItem ? $this->toOrderUnit($poItem, $quantity, $stock->conversion_factor) : 0.0;
                if ($poItem) {
                    DerivedQuantity::add($poItem, 'received_quantity', -$orderQuantity);
                } else {
                    $substitution = $this->reverseSubstitution($returnAgainstItem, $item, $purchaseOrder, $stocks);
                }
                $stock->refresh();

                StockLedgerEntry::create([
                    'item_id'                    => $item->item_id,
                    'warehouse_id'               => $item->target_warehouse_id,
                    'item_unit_id'               => $defaultUom->id,
                    'conversion_factor'          => $defaultConvertionFactor,
                    'quantity_change'            => -$quantity,
                    'quantity_after_transaction' => $stock->actual_quantity,
                    'valuation_rate'             => $stock->valuation_rate,
                    'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stock->stock_queue)),
                    'change_in_stock_value'      => -$bookedValue,
                    'stock_queue'                => $stock->stock_queue,
                    'referenceable_type'         => PurchaseReceipt::class,
                    'referenceable_id'           => $purchaseReceipt->id,
                    'is_valuated'                => true,
                    // Tanggal dokumen (bukan saat approve), sejajar dengan Delivery Note.
                    'transaction_date' => $purchaseReceipt->date ?? now(),
                ]);

                $applications->record($purchaseReceipt, $item->id, $returnAgainstItem->id, $stock->id, (float) $quantity, $originQuantity, $orderQuantity, $taken, [
                    'po_item_id'   => $poItem?->id,
                    'po_code'      => $purchaseOrder->code,
                    'substitution' => $substitution,
                ]);

                continue;
            }

            // === DUAL FLOW: cek apakah Invoice sudah ada duluan ===
            // Lock PO Item untuk mencegah race condition pada billed_quantity (Req 1.1).
            // Sumber nilai/ALUR = PO Item baris (normal), atau PO Item yang digantikan
            // (substitusi); baris berdiri sendiri tak punya sumber -> selalu ALUR-1.
            $valuationItem = $poItem ?? $item->replacesPurchaseOrderItem;
            if ($valuationItem) {
                $valuationItem = PurchaseOrderItem::where('id', $valuationItem->id)->lockForUpdate()->first();
            }
            $replacedItem = $poItem ? null : $valuationItem;
            $poItem       = $poItem ? $valuationItem : null;
            $isStandalone = ! $valuationItem;

            // Baris berdiri sendiri: invoice item bebas (spec purchase-invoice-off-po-items)
            // yang sudah di-approve duluan = ALUR-2 tanpa PO Item. `billed_quantity` saja tidak cukup: faktur yang sudah
            // dibatalkan tidak boleh menilai penerimaan susulan.
            $invoiceItems = match (true) {
                $isStandalone                       => $this->findFreeInvoiceItems($item, $purchaseOrder),
                $valuationItem->billed_quantity > 0 => $this->findInvoiceItemsForPoItem($valuationItem, $purchaseOrder),
                default                             => collect(),
            };

            if ($invoiceItems->isNotEmpty()) {
                // === ALUR-2: Invoice approve duluan → Receipt kemudian ===
                $remainingQty = $quantity;
                // Substitusi: yang dinilai dari invoice hanya porsi yang menggantikan
                // PO Item (replaced_quantity); kelebihannya masuk SLE pending di bawah.
                $budget = $replacedItem ? min($quantity, (float) $item->replaced_quantity) : $quantity;

                foreach ($invoiceItems as $invoiceItem) {
                    if ($remainingQty <= 0 || $budget <= 0) {
                        break;
                    }

                    // Kuantitas/rate invoice dan `allocated_qty` dalam satuan invoice; `$quantity` receipt dalam satuan stok.
                    // Substitusi belum dikonversi: `replaced_quantity` bersatuan PO Item, stoknya milik barang lain.
                    $toStock = $replacedItem
                        ? 1.0
                        : (float) ($invoiceItem->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1);
                    $rate         = $invoiceItem->baseNetRate() / $toStock;
                    $availableQty = round(($invoiceItem->quantity - $invoiceItem->allocated_qty) * $toStock, 6);
                    if ($availableQty <= 0) {
                        continue;
                    }

                    $allocateQty = min($remainingQty, $availableQty, $budget);

                    // 1. Update Stock queue dulu (sle_id null sementara)
                    $queue[] = [
                        'rate'            => $rate,
                        'quantity'        => $allocateQty,
                        'is_valuated'     => true,
                        'sle_id'          => null,
                        'receipt_item_id' => $item->id,
                    ];
                    $stock->update([
                        'stock_queue' => $queue,
                        'quantity'    => $stock->quantity + $allocateQty,
                    ]);
                    $stock->refresh();

                    // 2. Buat SLE dengan data Stock yang sudah final
                    $sle = StockLedgerEntry::create([
                        'item_id'                    => $item->item_id,
                        'warehouse_id'               => $item->target_warehouse_id,
                        'item_unit_id'               => $defaultUom->id,
                        'conversion_factor'          => $defaultConvertionFactor,
                        'quantity_change'            => $allocateQty,
                        'quantity_after_transaction' => $stock->actual_quantity,
                        'valuation_rate'             => $rate,
                        'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stock->stock_queue)),
                        'change_in_stock_value'      => $rate * $allocateQty,
                        'stock_queue'                => $stock->stock_queue,
                        'referenceable_type'         => PurchaseReceipt::class,
                        'referenceable_id'           => $purchaseReceipt->id,
                        'is_valuated'                => true,
                        'transaction_date'           => $purchaseReceipt->date ?? now(),
                    ]);

                    // 3. Patch queue entry terakhir dengan sle_id
                    $queue[array_key_last($queue)]['sle_id'] = $sle->id;
                    $stock->update(['stock_queue' => $queue]);

                    // Jejak untuk pembatalan faktur: harga pesanan yang dipakai koreksi (hanya barang ber-PO Item).
                    if ($poItem) {
                        app(StockReturnApplications::class)->record($invoiceItem->purchaseInvoice, $sle->id, $sle->id, $stock->id, (float) $allocateQty, 0, 0, [], [
                            'sle_id'     => $sle->id,
                            'rate'       => $rate,
                            'in_queue'   => (float) $allocateQty,
                            'order_rate' => $this->baseStockRate($purchaseOrder, $poItem, $stock, net: true),
                        ]);
                    }

                    $invoiceItem->increment('allocated_qty', $allocateQty / $toStock);
                    if ($isStandalone) {
                        // porsi baris receipt yang sudah ditagih invoice item bebas (satuan baris receipt)
                        $this->billReceiptRow($invoiceItem, $item, $allocateQty * (float) ($stock->conversion_factor ?: 1) / (float) ($item->conversion_factor ?: 1));
                    }
                    $totalRatesForGL += $rate * $allocateQty;
                    $lineAmountsForGL[$item->id] = ($lineAmountsForGL[$item->id] ?? 0) + $rate * $allocateQty;
                    $remainingQty                = round($remainingQty - $allocateQty, 6);
                    $budget -= $allocateQty;
                }

                // Sisa yang melebihi faktur: baris PO dinilai dan dijurnal dengan harga PO (keputusan pemilik produk
                // 26 Desember 2026, no. 30). Kelebihan barang pengganti dan baris berdiri sendiri tidak punya harga PO: tetap pending.
                if ($remainingQty > 0) {
                    $rate     = $this->baseStockRate($purchaseOrder, $valuationItem, $stock, convert: $poItem !== null, net: true);
                    $valuated = $poItem !== null;

                    // 1. Update Stock queue dulu
                    $queue[] = [
                        'rate'            => $rate,
                        'quantity'        => $remainingQty,
                        'is_valuated'     => $valuated,
                        'sle_id'          => null,
                        'receipt_item_id' => $item->id,
                    ];
                    $stock->update([
                        'stock_queue' => $queue,
                        'quantity'    => $stock->quantity + $remainingQty,
                    ]);
                    $stock->refresh();

                    // 2. Buat SLE dengan data Stock final
                    $sle = StockLedgerEntry::create([
                        'item_id'                    => $item->item_id,
                        'warehouse_id'               => $item->target_warehouse_id,
                        'item_unit_id'               => $defaultUom->id,
                        'conversion_factor'          => $defaultConvertionFactor,
                        'quantity_change'            => $remainingQty,
                        'quantity_after_transaction' => $stock->actual_quantity,
                        'valuation_rate'             => $valuated ? $rate : 0,
                        'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stock->stock_queue)),
                        'change_in_stock_value'      => $valuated ? $rate * $remainingQty : 0,
                        'stock_queue'                => $stock->stock_queue,
                        'referenceable_type'         => PurchaseReceipt::class,
                        'referenceable_id'           => $purchaseReceipt->id,
                        'is_valuated'                => $valuated,
                        'transaction_date'           => $purchaseReceipt->date ?? now(),
                    ]);

                    // 3. Patch queue entry terakhir dengan sle_id
                    $queue[array_key_last($queue)]['sle_id'] = $sle->id;
                    $stock->update(['stock_queue' => $queue]);

                    if ($valuated) {
                        $totalRatesForGL += $rate * $remainingQty;
                        $lineAmountsForGL[$item->id] = ($lineAmountsForGL[$item->id] ?? 0) + $rate * $remainingQty;
                    }
                }

                $this->recordFulfilment($item, $poItem, $replacedItem, $stock, $quantity, $purchaseOrder, $stocks);

            } else {
                // === ALUR-1: Receipt duluan, belum ada Invoice ===

                // 1. Update Stock queue dulu (sle_id null sementara)
                $queue[] = [
                    'rate'            => $this->baseStockRate($purchaseOrder, $valuationItem, $stock, convert: $poItem !== null),
                    'quantity'        => $quantity,
                    'is_valuated'     => false,
                    'sle_id'          => null,
                    'receipt_item_id' => $item->id,
                ];
                $stock->update([
                    'stock_queue' => $queue,
                    'quantity'    => $stock->quantity + $quantity,
                ]);
                $this->recordFulfilment($item, $poItem, $replacedItem, $stock, $quantity, $purchaseOrder, $stocks);
                $stock->refresh();

                // 2. Buat SLE dengan data Stock yang sudah final
                $sle = StockLedgerEntry::create([
                    'item_id'                    => $item->item_id,
                    'warehouse_id'               => $item->target_warehouse_id,
                    'item_unit_id'               => $defaultUom->id,
                    'conversion_factor'          => $defaultConvertionFactor,
                    'quantity_change'            => $quantity,
                    'quantity_after_transaction' => $stock->actual_quantity,
                    'valuation_rate'             => 0,
                    'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stock->stock_queue)),
                    'change_in_stock_value'      => 0,
                    'stock_queue'                => $stock->stock_queue,
                    'referenceable_type'         => PurchaseReceipt::class,
                    'referenceable_id'           => $purchaseReceipt->id,
                    'is_valuated'                => false,
                    'transaction_date'           => $purchaseReceipt->date ?? now(),
                ]);

                // 3. Patch queue entry terakhir dengan sle_id
                $queue[array_key_last($queue)]['sle_id'] = $sle->id;
                $stock->update(['stock_queue' => $queue]);
            }
        }

        // === UPDATE STATUS PO ===
        event(new PurchaseOrderReceiveStatusRecalculationRequested($purchaseOrder));
        event(new PurchaseRequestReceiveStatusRecalculationRequested($purchaseOrder));

        // Simpan nilai GL per baris agar retry posting menghasilkan nilai yang identik dengan posting ini
        // (satu transaksi dengan approve). Query builder: tidak memicu event model.
        foreach ($lineAmountsForGL as $lineId => $lineAmount) {
            PurchaseReceiptItem::whereKey($lineId)->update(['gl_value' => $lineAmount]);
        }

        if ($returnAgainst) {
            $this->reduceReturnedAssets($purchaseReceipt, $items);
        }

        // === GL Stock/SRNB: dipindah ke queued Job ===
        // Retur yang seluruh barisnya barang non-stok tidak punya nilai persediaan untuk dijurnal.
        if (($returnAgainst && $returnTotalForGL > 0) || $totalRatesForGL > 0) {
            GlPostingStatus::create([
                'referenceable_type' => PurchaseReceipt::class,
                'referenceable_id'   => $purchaseReceipt->id,
                'status'             => FormStatus::PENDING,
            ]);
            event(new PurchaseReceiptGeneralLedgerPostingRequested(
                $purchaseReceipt,
                $returnAgainst ? $returnTotalForGL : $totalRatesForGL,
                (bool) $returnAgainst,
                $bookingDate,
                $lineAmountsForGL,
                Auth::id() === null ? null : (string) Auth::id(),
            ));
        }

        DB::commit();

        // Dispatch FixedAssetItemApproved for each fixed-asset item (retur tidak membuat aset baru)
        foreach ($returnAgainst ? [] : $items as $item) {
            $variant = $item->item;
            if (! $variant || ! $variant->item || ! $variant->item->is_fixed_asset) {
                continue;
            }
            FixedAssetItemApproved::dispatch($purchaseReceipt, $item, $variant->item);
        }

        return $purchaseReceipt;
    }

    /**
     * Barang non-stok (aset tetap dan jasa) pada dokumen ini: diterima tanpa menyentuh stok, kartu stok, dan jurnal Persediaan;
     * biayanya dicatat faktur pembelian pada akun aset tetap atau beban (keputusan pemilik produk 24 Desember 2026). Retur atas
     * penerimaan lama yang sudah terlanjur masuk stok tetap mengeluarkan stoknya, dikenali dari kartu stok dokumen asal.
     *
     * @param  Collection<int, PurchaseReceiptItem>  $items
     * @return list<string>
     */
    private function nonStockItemIds(Collection $items, ?PurchaseReceipt $returnAgainst): array {
        $ids = $items->filter(fn (PurchaseReceiptItem $item): bool => $item->item->is_stock_item === false)->pluck('item_id')->unique();
        if ($returnAgainst && $ids->isNotEmpty()) {
            $ids = $ids->diff($returnAgainst->stockLedgerItemIds());
        }

        return $ids->values()->all();
    }

    /** Kuantitas baris dalam satuan dasar barang (satuan stok). */
    private function nonStockQuantity(PurchaseReceiptItem $item): float {
        return (float) $item->quantity * (float) ($item->conversion_factor ?: 1) / (float) ($item->item->defaultUom->conversion_factor ?: 1);
    }

    /** Penerimaan baris non-stok: hanya pemenuhan PO dan, untuk baris berdiri sendiri, alokasi faktur yang datang lebih dulu. */
    private function receiveNonStockItem(PurchaseReceiptItem $item, PurchaseOrder $purchaseOrder, Collection $stocks): void {
        $poItemId = $item->purchase_order_item_id ?? $item->replaces_purchase_order_item_id;
        if ($poItemId) {
            $poItem = PurchaseOrderItem::where('id', $poItemId)->lockForUpdate()->first();
            $this->recordFulfilment(
                $item,
                $item->purchase_order_item_id ? $poItem : null,
                $item->purchase_order_item_id ? null : $poItem,
                null,
                $this->nonStockQuantity($item),
                $purchaseOrder,
                $stocks,
            );

            return;
        }

        $rowFactor = (float) ($item->conversion_factor ?: 1);
        $remaining = (float) $item->quantity * $rowFactor;
        foreach ($this->findFreeInvoiceItems($item, $purchaseOrder) as $invoiceItem) {
            $invoiceFactor = (float) ($invoiceItem->conversion_factor ?: 1);
            $allocate      = min($remaining, ((float) $invoiceItem->quantity - (float) $invoiceItem->allocated_qty) * $invoiceFactor);
            if ($allocate <= 0) {
                break;
            }
            $invoiceItem->increment('allocated_qty', $allocate / $invoiceFactor);
            $this->billReceiptRow($invoiceItem, $item, $allocate / $rowFactor);
            $remaining -= $allocate;
        }
    }

    /** Baris receipt ditagih faktur item bebas yang datang lebih dulu; dicatat di jejak faktur itu. */
    private function billReceiptRow(PurchaseInvoiceItem $invoiceItem, PurchaseReceiptItem $row, float $quantity): void {
        DerivedQuantity::add($row, 'billed_quantity', $quantity);
        app(ReturnedQuantityRestorer::class)->appendApplication($invoiceItem->purchaseInvoice, $invoiceItem->id, 'receipt_item', $row->id, $quantity);
    }

    /** Retur baris non-stok: kuantitas retur baris asal dan pemenuhan PO dibalik, dengan jejak yang sama untuk pembatalannya. */
    private function returnNonStockItem(PurchaseReceipt $purchaseReceipt, PurchaseReceiptItem $item, PurchaseOrder $purchaseOrder, StockReturnApplications $applications, Collection $stocks): void {
        $origin         = $item->returnAgainstItem()->lockForUpdate()->first();
        $originQuantity = $this->quantityInOriginUnit($item, $origin);
        DerivedQuantity::add($origin, 'returned_quantity', $originQuantity);

        $poItem       = $item->purchaseOrderItem;
        $quantity     = $poItem ? $this->toOrderUnit($poItem, $this->nonStockQuantity($item), $item->item->defaultUom?->conversion_factor) : 0.0;
        $substitution = null;
        if ($poItem) {
            DerivedQuantity::add($poItem, 'received_quantity', -$quantity);
        } else {
            $substitution = $this->reverseSubstitution($origin, $item, $purchaseOrder, $stocks);
        }

        $applications->record($purchaseReceipt, $item->id, $origin->id, null, 0.0, $originQuantity, $quantity, [], [
            'po_item_id'   => $poItem?->id,
            'po_code'      => $purchaseOrder->code,
            'substitution' => $substitution,
        ]);
    }

    /**
     * Kumpulkan pesan error retur: dokumen asal tidak boleh dibatalkan dan bukan retur; tiap
     * baris wajib menunjuk baris asal dengan barang dan baris PO yang sama, di bawah PO dan pemasok yang sama; total retur
     * per baris asal (satuan baris asal) tidak boleh
     * melebihi sisa `quantity - returned_quantity`. Baris asal dikunci (urut id) sebelum dibaca.
     *
     * @param  Collection<int, PurchaseReceiptItem>  $items
     * @return list<string>
     */
    private function collectReturnErrors(Model $return, PurchaseReceipt $returnAgainst, Collection $items): array {
        $errors = [];

        $origin       = DB::table('purchase_receipts')->where('id', $returnAgainst->getKey())->lockForUpdate()->first(['status', 'return_against_id', 'purchase_order_id', 'supplier_id']);
        $originStatus = \is_string($origin?->status) ? (array) json_decode($origin->status, true) : [];
        if ($origin === null
            || $origin->return_against_id !== null
            || ! \in_array(FormStatus::RECEIVED->value, $originStatus, true)
            || \in_array(FormStatus::CANCELED->value, $originStatus, true)) {
            $errors[] = __('purchase/purchaseReceipt.validation.return_origin_not_returnable');
        }
        foreach (['purchase_order_id', 'supplier_id'] as $column) {
            if (($origin->{$column} ?? null) !== null && strcasecmp($origin->{$column}, (string) $return->getAttribute($column)) !== 0) {
                $errors[] = __('purchase/purchaseReceipt.validation.return_header_mismatch');
            }
        }

        $sources = PurchaseReceiptItem::query()
            ->whereIn('id', $items->pluck('return_against_item_id')->filter()->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $requested = [];
        foreach ($items as $item) {
            if (! $item->return_against_item_id) {
                $errors[] = __('finances/returnAgainst.source_required');

                continue;
            }

            $source = $sources->get($item->return_against_item_id);
            if (! $source || $source->purchase_receipt_id !== $returnAgainst->getKey() || $source->item_id !== $item->item_id
                || strcasecmp((string) $source->purchase_order_item_id, (string) $item->purchase_order_item_id) !== 0) {
                $errors[] = __('purchase/purchaseReceipt.validation.return_source_invalid');

                continue;
            }

            $requested[$source->id] = ($requested[$source->id] ?? 0.0) + $this->quantityInOriginUnit($item, $source);
            $remaining              = (float) $source->quantity - (float) $source->returned_quantity;
            if ($requested[$source->id] > $remaining + 0.0001) {
                $errors[] = __('finances/returnAgainst.quantity_exceeds_remaining', ['max' => max(0.0, $remaining)]);
            }
        }
        // Unit aset yang sudah diajukan tidak boleh ikut diretur; diulang di bawah kunci aset.
        array_push($errors, ...app(AssetPurchaseReturn::class)->returnErrors($requested, lock: true));

        return array_values(array_unique($errors));
    }

    /**
     * Aset draft mengikuti unit bersih diterima (spec asset-cancel-and-purchase-return 2.2); jejaknya disimpan untuk
     * pembatalan retur, lalu nilainya dihitung ulang sesudah commit.
     *
     * @param  Collection<int, PurchaseReceiptItem>  $items
     */
    private function reduceReturnedAssets(PurchaseReceipt $purchaseReceipt, Collection $items): void {
        foreach ($items->sortBy('return_against_item_id')->unique('return_against_item_id') as $item) {
            $origin = $item->return_against_item_id ? PurchaseReceiptItem::query()->lockForUpdate()->find($item->return_against_item_id) : null;
            if ($origin === null || ! Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $origin->id)->lockForUpdate()->exists()) {
                continue;
            }
            $reduced = app(AssetPurchaseReturn::class)->reduceDrafts($origin);
            if ($reduced !== []) {
                app(StockReturnApplications::class)->addEffects($purchaseReceipt, $item->id, ['assets' => $reduced]);
            }
            RecalculateAssetPurchaseValuationJob::dispatch(receiptItemId: $origin->id)->afterCommit();
        }
    }

    /** Kuantitas baris retur dalam satuan baris asal (satuan `returned_quantity` dan `unreturned_quantity`). */
    private function quantityInOriginUnit(PurchaseReceiptItem $item, PurchaseReceiptItem $origin): float {
        return (float) $item->quantity * (float) ($item->conversion_factor ?: 1) / (float) ($origin->conversion_factor ?: 1);
    }

    /**
     * Ambil `$quantity` dari `stock_queue` mulai entri terbaru (arah sama dengan pengambilan retur lainnya), mengurangi
     * kuantitas entri dan menilai yang diambil pada rate entri itu. `$receiptItemId` non-null membatasi pada entri milik
     * baris receipt tersebut; null = entri mana pun yang masih berkuantitas. `$valuated` non-null membatasi pada entri
     * berstatus `is_valuated` yang sama (entri tanpa penanda dianggap valued, data lama); null = tanpa pembatasan.
     *
     * `$taken` (bila diberikan) menampung potongan entri yang diambil (entri asal dengan `quantity` = jumlah yang diambil),
     * untuk jejak penerapan retur.
     *
     * @param  list<array<string, mixed>>  $queue
     * @param  list<array<string, mixed>>|null  $taken
     * @return array{0: float, 1: float} [nilai yang diambil, sisa kuantitas yang tak ditemukan di queue]
     */
    private function takeFromQueue(array &$queue, float $quantity, ?string $receiptItemId = null, ?bool $valuated = null, ?array &$taken = null): array {
        $value     = 0.0;
        $remaining = $quantity;
        for ($i = \count($queue) - 1; $i >= 0 && $remaining > 0; $i--) {
            if ($receiptItemId !== null && ($queue[$i]['receipt_item_id'] ?? null) !== $receiptItemId) {
                continue;
            }
            if ($valuated !== null && (bool) ($queue[$i]['is_valuated'] ?? true) !== $valuated) {
                continue;
            }
            if ($queue[$i]['quantity'] <= 0) {
                continue;
            }
            $take = min($queue[$i]['quantity'], $remaining);
            if ($taken !== null) {
                $taken[] = [...$queue[$i], 'quantity' => $take];
            }
            $queue[$i]['quantity'] -= $take;
            $value += $queue[$i]['rate'] * $take;
            $remaining -= $take;
        }

        return [$value, $remaining];
    }

    /**
     * Harga PO per satuan stok dalam mata uang dasar. `$convert` false untuk baris pengganti: satuan PO Item yang
     * digantikan milik barang lain. `$net` memotong diskon baris PO, sama dengan cara faktur menilai stok (`baseNetRate`):
     * dipakai untuk kelebihan terima yang langsung bernilai (keputusan pemilik produk 26 Desember 2026, temuan I-8).
     */
    private function baseStockRate(PurchaseOrder $purchaseOrder, ?PurchaseOrderItem $poItem, Stock $stock, bool $convert = true, bool $net = false): float {
        $rate  = (float) ($poItem?->rate ?? 0);
        $basic = (float) ($poItem?->basic_amount ?? 0);
        if ($net && $basic > 0) {
            $rate *= max(0.0, $basic - (float) $poItem->discount_amount) / $basic;
        }
        $rate = $this->baseRate($purchaseOrder, $rate);

        return $convert && $poItem
            ? $rate * (float) ($stock->conversion_factor ?: 1) / (float) ($poItem->conversion_factor ?: 1)
            : $rate;
    }

    /**
     * Rate PO Item dalam mata uang DASAR (taksiran layer yang belum ditagih): PO valas dikalikan kurs tersimpan PO, PO
     * mata uang dasar apa adanya (keputusan pemilik produk 13 Desember 2026: nilai persediaan selalu mata uang dasar).
     */
    private function baseRate(PurchaseOrder $purchaseOrder, float $rate): float {
        $fx = DocumentFxScaler::fromDocument($purchaseOrder);

        return $fx === null ? $rate : $fx->raw($rate);
    }

    /** Kuantitas satuan stok menjadi satuan PO Item, satuan `quantity` dan `received_quantity` baris PO. */
    private function toOrderUnit(PurchaseOrderItem $poItem, float $stockQuantity, ?float $stockFactor): float {
        return $stockQuantity * (float) ($stockFactor ?: 1) / (float) ($poItem->conversion_factor ?: 1);
    }

    /**
     * Catat pemenuhan PO oleh satu baris receipt:
     *  - normal: reservasi `incomings` PO dilepas + received_quantity PO Item naik;
     *  - substitusi: PO Item yang digantikan dianggap terpenuhi sebesar
     *    `replaced_quantity` (received_quantity naik, `incomings` stok PO Item itu
     *    dilepas); `incomings` item pengganti tak disentuh (tak pernah direservasi);
     *  - berdiri sendiri: tidak menyentuh PO.
     */
    private function recordFulfilment(PurchaseReceiptItem $item, ?PurchaseOrderItem $poItem, ?PurchaseOrderItem $replacedItem, ?Stock $stock, float $quantity, PurchaseOrder $purchaseOrder, Collection $stocks): void {
        // Pengurangan `incomings` terpotong di nol; jumlah yang benar-benar dilepas dicatat di baris agar pembatalan
        // mengembalikan persis itu.
        if ($poItem && $stock === null) {
            DerivedQuantity::add($poItem, 'received_quantity', $this->toOrderUnit($poItem, $quantity, $item->item->defaultUom?->conversion_factor));

            return;
        }

        if ($poItem) {
            // `incomings` dipegang gudang baris PO, bukan gudang penerimaan.
            $orderQuantity = $this->toOrderUnit($poItem, $quantity, $stock->conversion_factor);
            $item->update(['incoming_released' => $this->adjustIncoming($poItem, $orderQuantity, 'decrement', $purchaseOrder, $stocks)]);
            DerivedQuantity::add($poItem, 'received_quantity', $orderQuantity);

            return;
        }

        if ($replacedItem) {
            $replacedQuantity = (float) $item->replaced_quantity;
            DerivedQuantity::add($replacedItem, 'received_quantity', $replacedQuantity);
            $item->update(['incoming_released' => $this->adjustIncoming($replacedItem, $replacedQuantity, 'decrement', $purchaseOrder, $stocks)]);
        }
    }

    /**
     * Retur baris substitusi: balik pemenuhan PO Item yang digantikan, proporsional
     * terhadap kuantitas yang diretur (`replaced_quantity × qty_retur ÷ qty_asal`).
     */
    private function reverseSubstitution(?PurchaseReceiptItem $returnAgainstItem, PurchaseReceiptItem $returnItem, PurchaseOrder $purchaseOrder, Collection $stocks): ?array {
        if (! $returnAgainstItem?->replaces_purchase_order_item_id) {
            return null;
        }
        $replacedQuantity = (float) $returnAgainstItem->replaced_quantity;
        $originalQuantity = (float) $returnAgainstItem->quantity;
        if ($replacedQuantity <= 0 || $originalQuantity <= 0) {
            return null;
        }

        $replacedItem = PurchaseOrderItem::where('id', $returnAgainstItem->replaces_purchase_order_item_id)->lockForUpdate()->first();
        if (! $replacedItem) {
            return null;
        }

        $back     = $replacedQuantity * ((float) $returnItem->quantity / $originalQuantity);
        $received = (float) $replacedItem->received_quantity;
        $replacedItem->update(['received_quantity' => DerivedQuantity::normalize($received - $back, (float) $replacedItem->quantity)]);
        $this->adjustIncoming($replacedItem, $back, 'increment', $purchaseOrder, $stocks);

        // Dicatat di jejak penerapan: pembatalan retur membalik persis selisih received_quantity yang benar-benar dikurangi
        // (terpotong di 0) dan reservasi `incomings` yang ditambahkan.
        return ['item_id' => $replacedItem->id, 'quantity' => $back, 'received_applied' => min($received, $back)];
    }

    /**
     * Ubah reservasi `incomings` stok milik PO Item (kuantitas dalam satuan PO Item,
     * dikonversi ke satuan dasar stok seperti saat PO di-approve). `$stocks` = baris stok terkunci milik pemanggil: satu
     * instance per baris stok, supaya `details` lama di memori tidak menimpa tulisan sebelumnya.
     */
    private function adjustIncoming(PurchaseOrderItem $poItem, float $quantity, string $operator, PurchaseOrder $purchaseOrder, Collection $stocks): float {
        // PO Selesai tidak memegang `incomings` baru; Buka Kembali menghitungnya lagi.
        if ($operator === 'increment' && \in_array(FormStatus::COMPLETED, (array) $purchaseOrder->status, true)) {
            return 0.0;
        }

        $key   = "{$poItem->item_id}-{$poItem->target_warehouse_id}";
        $stock = $stocks->get($key) ?? Stock::where('item_variant_id', $poItem->item_id)
            ->where('warehouse_id', $poItem->target_warehouse_id)
            ->lockForUpdate()
            ->first();
        if ($stock) {
            $stocks->put($key, $stock);
        }
        if (! $stock) {
            return 0.0;
        }

        $base = $quantity * ($poItem->conversion_factor ?: 1) / ($stock->conversion_factor ?: 1);
        $held = (float) (((array) ($stock->details['incomings'] ?? []))[$purchaseOrder->code] ?? 0);
        $stock->updateDetails($operator, 'incomings', $purchaseOrder->code, $base);

        return $operator === 'decrement' ? min($base, $held) : $base;
    }

    /**
     * Invoice item bebas (tanpa PO Item & tanpa baris receipt) yang sudah di-approve pada
     * PO yang sama untuk item baris receipt berdiri sendiri ini, urut tanggal invoice,
     * dengan sisa `quantity − allocated_qty` > 0.
     */
    private function findFreeInvoiceItems(PurchaseReceiptItem $item, PurchaseOrder $purchaseOrder): Collection {
        return PurchaseInvoiceItem::whereNull('purchase_order_item_id')
            ->whereNull('purchase_receipt_item_id')
            ->where('item_id', $item->item_id)
            ->whereColumn('quantity', '>', 'allocated_qty')
            ->whereHas('purchaseInvoice', fn ($q) => $this->onlyApprovedInvoices($q->where('purchase_order_id', $purchaseOrder->id)))
            ->with('purchaseInvoice')
            ->lockForUpdate()
            ->get()
            ->sortBy('purchaseInvoice.date');
    }

    /** Faktur yang boleh menilai penerimaan susulan: sudah disetujui, belum dibatalkan, dan bukan retur. */
    private function onlyApprovedInvoices(Builder $query): Builder {
        return $query->whereNull('return_against_id')
            ->whereNull('canceled_at')
            ->where(fn (Builder $status) => $status->whereJsonContains('status', FormStatus::UNPAID->value)
                ->orWhereJsonContains('status', FormStatus::PARTIALLY_PAID->value)
                ->orWhereJsonContains('status', FormStatus::OVERDUE->value)
                ->orWhereJsonContains('status', FormStatus::PAID->value));
    }

    private function findInvoiceItemsForPoItem($poItem, PurchaseOrder $purchaseOrder): Collection {
        $invoiceIds = ModelConnection::where('model_type', PurchaseOrder::class)
            ->where('model_id', $purchaseOrder->id)
            ->where('reference_type', PurchaseInvoice::class)
            ->pluck('reference_id');

        return PurchaseInvoiceItem::whereIn('purchase_invoice_id', $invoiceIds)
            ->where('purchase_order_item_id', $poItem->id)
            ->whereHas('purchaseInvoice', fn ($q) => $this->onlyApprovedInvoices($q))
            ->with('purchaseInvoice')
            ->lockForUpdate()
            ->get()
            ->sortBy('purchaseInvoice.date');
    }

    public function onRejected(Model $purchaseReceipt): mixed {
        $purchaseReceipt->update([
            'status' => [
                FormStatus::REJECTED,
            ],
        ]);

        return $purchaseReceipt;
    }

    /** Header pesanan dikunci `Controller::cancel` sebelum baris dokumen (urutan yang sama dengan persetujuan). */
    public function cancelLockQuery(PurchaseReceipt $purchaseReceipt): QueryBuilder {
        return SourceDocumentGuard::orderLockQuery('purchase_orders', [$purchaseReceipt->purchase_order_id]);
    }

    public function cancel(Model $purchaseReceipt): mixed {
        DB::transaction(function () use ($purchaseReceipt): void {
            ApprovalInstance::lockForDocument($purchaseReceipt);
            // Dokumen yang sudah disetujui dibatalkan beserta seluruh efeknya (keputusan pemilik produk 13 Desember 2026):
            // penolakan (faktur/retur aktif, stok terpakai, periode tertutup) terjadi sebelum penulisan apa pun.
            app(PurchaseReceiptCancellation::class)->reverseEffects($purchaseReceipt);
            $purchaseReceipt->update([
                'status' => [
                    FormStatus::CANCELED,
                ],
            ]);
        });

        return $purchaseReceipt;
    }
}
