<?php

namespace App\Services\Inventory;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\DocumentSubmitted;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\FormatingSeries;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryItem;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Model;
use App\Models\Service\WorkOrder;
use App\Rules\UsableWarehouse;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalVoidGuard;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Inventory\Accounting\StockEntryPostingContextFactory;
use App\Services\Inventory\Cancellation\StockEntryCancellation;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class StockEntryService implements SubmitableService {
    use HasDefaultDelete;

    private function getStockKey(string $itemVariantId, ?string $warehouseId): string {
        return "{$itemVariantId}-{$warehouseId}";
    }

    private function fillRelations(array $data) {
        // Akun tidak diterima dari input (Q-P2-23, 2026-11-22): engine yang menentukan akun, kolom dokumen dikosongkan
        // pada create dan update draft sampai engine mencatatnya (Task 12.1).
        $data['difference_account_id'] = null;

        return $data;
    }

    private function fillItemRelations(array $data, StockEntry $stockEntry, array &$stockSourceCache = [], array $units = [], array $defaultUnits = []) {
        // Akun baris tidak diterima dari input: dikosongkan pada create dan update draft sampai engine mencatatnya
        // (Q-P2-24, Task 12.1).
        $data['posted_account_id']   = null;
        $data['item_id']             = $data['item']['id'];
        $data['item_unit_id']        = $data['unit']['id'];
        $data['source_warehouse_id'] = $data['source_warehouse']['id'] ?? null;
        $data['target_warehouse_id'] = $data['target_warehouse']['id'] ?? null;

        $unit                               = $units[$data['unit']['id']] ?? null;
        $defaultUnit                        = $defaultUnits[$data['item']['id']] ?? null;
        $defaultConvertionFactor            = $defaultUnit?->conversion_factor ?? 1;
        $data['conversion_factor']          = $unit?->conversion_factor ?? 1;
        $data['qty_needed_in_default_unit'] = $data['quantity'] * ($data['conversion_factor'] / $defaultConvertionFactor ?: 1);
        if ($stockEntry->type != 'item_receipt') {
            $stockKey = $this->getStockKey($data['item_id'], $data['source_warehouse_id']);
            if (! isset($stockSourceCache[$stockKey])) {
                $stockSourceCache[$stockKey] = Stock::lockForUpdate()->firstOrCreate([
                    'item_variant_id' => $data['item_id'],
                    'warehouse_id'    => $data['source_warehouse_id'],
                ], [
                    'conversion_factor' => $defaultConvertionFactor,
                    'item_unit_id'      => $defaultUnit?->id ?? $data['item_unit_id'],
                    'stock_queue'       => [],
                ]);
            }
            $stockSource = $stockSourceCache[$stockKey];
            // Nilai draf hanya taksiran; nilai akhir dan jurnalnya dihitung ulang saat disetujui.
            [, $picked, $shortage] = StockQueue::pick((array) $stockSource->stock_queue, (float) $data['qty_needed_in_default_unit'], (float) $stockSource->rented_quantity);
            $pickedQuantity        = $data['qty_needed_in_default_unit'] - $shortage;
            $data['basic_amount']  = StockQueue::value($picked);
            // `basic_rate` per satuan dokumen: `basic_amount` = `basic_rate` x `quantity`.
            $data['basic_rate'] = $pickedQuantity > 0 ? $data['basic_amount'] * $data['qty_needed_in_default_unit'] / ($pickedQuantity * $data['quantity']) : 0;
        } else {
            $data['basic_amount'] = $data['basic_rate'] * $data['quantity'];
        }

        return $data;
    }

    private function fillAdditionalCostRelations(array $data) {
        // Sama dengan akun selisih: akun biaya tidak diterima dari input, diisi engine (Q-P2-23, 2026-11-22).
        $data['expense_account_id'] = null;

        return $data;
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    private function batchLoadDefaultUnits(array $data): array {
        $itemIds = collect($data['items'])->pluck('item.id')->filter()->unique()->values();

        // Baris dikirim dengan id varian, sedangkan satuan menempel pada barang induknya.
        return ItemVariant::query()->with('defaultUom')->whereIn('id', $itemIds)->get()
            ->mapWithKeys(fn (ItemVariant $variant): array => [$variant->id => $variant->defaultUom])->filter()->all();
    }

    private function preloadStockSourceCache(array $data, StockEntry $stockEntry): array {
        if ($stockEntry->type === 'item_receipt') {
            return [];
        }

        $sourceItemIds      = collect($data['items'])->pluck('item.id')->filter()->values();
        $sourceWarehouseIds = collect($data['items'])->pluck('source_warehouse.id')->filter()->values();

        if ($sourceItemIds->isEmpty() || $sourceWarehouseIds->isEmpty()) {
            return [];
        }

        return Stock::whereIn('item_variant_id', $sourceItemIds)
            ->whereIn('warehouse_id', $sourceWarehouseIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => $this->getStockKey($stock->item_variant_id, $stock->warehouse_id))
            ->all();
    }

    /**
     * Bagian biaya tambahan satu baris: menurut nilai dasar; bila seluruh nilai dasar 0, menurut kuantitas. Jurnal
     * selalu memposting biayanya ke akun persediaan, jadi nilai stok harus ikut menerimanya.
     */
    private function additionalCostShare(float $basicAmount, float $totalBasicAmount, float $quantity, float $totalQuantity, float $totalCost): float {
        if ($totalBasicAmount != 0) {
            return ($basicAmount / $totalBasicAmount) * $totalCost;
        }

        return $totalQuantity > 0 ? ($quantity / $totalQuantity) * $totalCost : 0.0;
    }

    public function create(array $data): Model {
        $data['code'] = FormatingSeries::generate(StockEntry::class, $data, true);
        $stockEntry   = StockEntry::create($this->fillRelations($data));

        if (\in_array($stockEntry->type, ['item_receipt', 'item_transfer'])) {
            foreach ($data['additional_costs'] ?? [] as $additional_cost) {
                $stockEntry->additionalCosts()->create($this->fillAdditionalCostRelations($additional_cost));
            }
        }
        $units            = $this->batchLoadUnits($data);
        $defaultUnits     = $this->batchLoadDefaultUnits($data);
        $stockSourceCache = $this->preloadStockSourceCache($data, $stockEntry);

        $data['items'] = Utils::numberRows($data['items']);
        $data['items'] = array_map(fn ($item) => $this->fillItemRelations($item, $stockEntry, $stockSourceCache, $units, $defaultUnits), $data['items']);

        $totalAdditionalCost  = \array_sum(array_column($data['additional_costs'] ?? [], 'amount'));
        $totalBasicAmountItem = \array_sum(array_column($data['items'], 'basic_amount'));
        $totalQuantity        = \array_sum(array_column($data['items'], 'qty_needed_in_default_unit'));

        foreach ($data['items'] as &$item) {
            $additionalCost = $this->additionalCostShare((float) $item['basic_amount'], (float) $totalBasicAmountItem, (float) $item['qty_needed_in_default_unit'], (float) $totalQuantity, (float) $totalAdditionalCost);

            $valuation_rate = $item['qty_needed_in_default_unit'] <= 0 ? 0 : ($additionalCost + $item['basic_amount']) / ($item['qty_needed_in_default_unit']);

            $item['additional_cost'] = $additionalCost;
            $item['valuation_rate']  = $valuation_rate;

            unset($item['basic_amount']);
            $stockEntry->items()->create($item);
        }

        return $stockEntry;
    }

    public function update(Model $stockEntry, array $data): Model {
        $stockEntry->fillForUpdate($this->fillRelations($data));

        // additional cost update
        if (\in_array($stockEntry->type, ['item_receipt', 'item_transfer'])) {
            $stockEntry->additionalCosts()
                ->whereNotIn('id', array_column($data['additional_costs'] ?? [], 'id'))
                ->update(['deleted_at' => now()]);
            $additionalCostIds = collect($data['additional_costs'] ?? [])
                ->pluck('id')
                ->filter(fn ($id) => Ulid::isValid((string) $id))
                ->values()
                ->all();
            $existingAdditionalCosts = $stockEntry->additionalCosts()
                ->whereIn('id', $additionalCostIds)
                ->get()
                ->keyBy('id');

            foreach ($data['additional_costs'] ?? [] as $additional_cost) {
                if (Ulid::isValid($additional_cost['id'])) {
                    $existingAdditionalCosts->get($additional_cost['id'])?->update($this->fillAdditionalCostRelations($additional_cost));

                    continue;
                }
                $stockEntry->additionalCosts()->create($this->fillAdditionalCostRelations($additional_cost));
            }
        } else {
            $stockEntry->additionalCosts()->delete();
        }

        $units            = $this->batchLoadUnits($data);
        $defaultUnits     = $this->batchLoadDefaultUnits($data);
        $stockSourceCache = $this->preloadStockSourceCache($data, $stockEntry);

        $data['items'] = Utils::numberRows($data['items']);
        $data['items'] = array_map(fn ($item) => $this->fillItemRelations($item, $stockEntry, $stockSourceCache, $units, $defaultUnits), $data['items']);

        $totalAdditionalCost  = \array_sum(array_column($data['additional_costs'] ?? [], 'amount'));
        $totalBasicAmountItem = \array_sum(array_column($data['items'], 'basic_amount'));
        $totalQuantity        = \array_sum(array_column($data['items'], 'qty_needed_in_default_unit'));

        $stockEntry->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->update(['deleted_at' => now()]);
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $stockEntry->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');
        foreach ($data['items'] as &$item) {
            $additionalCost = $this->additionalCostShare((float) $item['basic_amount'], (float) $totalBasicAmountItem, (float) $item['qty_needed_in_default_unit'], (float) $totalQuantity, (float) $totalAdditionalCost);

            $valuation_rate = $item['qty_needed_in_default_unit'] <= 0 ? 0 : ($additionalCost + $item['basic_amount']) / ($item['qty_needed_in_default_unit']);

            $item['additional_cost'] = $additionalCost;
            $item['valuation_rate']  = $valuation_rate;
            unset($item['basic_amount']);
            if (Ulid::isValid($item['id'])) {
                $existingItems->get($item['id'])?->update($item);

                continue;
            }
            $stockEntry->items()->create($item);
        }

        return $stockEntry;
    }

    /** Kunci cadangan dokumen di `stocks.details.reservations`: id, karena kode berubah saat diajukan. */
    private function reservationKey(Model $stockEntry): string {
        return "SE:{$stockEntry->getKey()}";
    }

    private function rolllbackItems(StockEntry $stockEntry) {
        $items  = $stockEntry->items()->get();
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('source_warehouse_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Cadangan dihitung ulang dari `details`, jadi cadangan lama tanpa kunci ikut lepas tanpa pernah minus.
        foreach ($stocks as $stock) {
            $stock->updateDetails('remove', 'reservations', $this->reservationKey($stockEntry));
        }
    }

    /** Transfer ke gudang yang sama ditolak juga di sini: draf lama tidak melewati aturan request lagi. */
    private function assertDistinctWarehouses(Model $stockEntry): void {
        if ($stockEntry->type === 'item_transfer' && $stockEntry->items()->whereColumn('source_warehouse_id', 'target_warehouse_id')->exists()) {
            throw ValidationException::withMessages(['items' => __('inventory/stockEntry.same_warehouse')]);
        }
    }

    /** Barang stok dan satuan miliknya, diperiksa lagi di sini: draf lama tidak melewati aturan request. */
    private function assertStockRows(Model $stockEntry): void {
        $errors = [];
        foreach ($stockEntry->items()->with(['item', 'item.item', 'unit'])->get() as $row) {
            if ($row->item && (! $row->item->is_stock_item || $row->item->item?->is_fixed_asset)) {
                $errors[] = "{$row->item->code}: " . __('inventory/stockEntry.not_stock_item');
            } elseif ($row->item && $row->unit && strcasecmp((string) $row->unit->item_id, (string) $row->item->item_id) !== 0) {
                $errors[] = "{$row->item->code}: " . __('validation.exists', ['attribute' => 'unit']);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
    }

    public function submit(Model $stockEntry): mixed {
        UsableWarehouse::usableBranchIds();

        // Submit dan persetujuan otomatis satu transaksi: persetujuan yang gagal tidak meninggalkan draft bernomor resmi
        // atau cadangan (QA PUR-7, SAL-18).
        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            // Status dibaca di bawah kunci dokumen. `toBase`: tanpa eager load, supaya tidak ada pembacaan biasa sebelum
            // dokumen sumber terkunci.
            $locked = StockEntry::withoutGlobalScopes()->whereKey($stockEntry->getKey())->toBase()->lockForUpdate()->first();
            if ($locked === null || ! \in_array(FormStatus::DRAFT->value, (array) json_decode((string) $locked->status, true), true)) {
                throw ValidationException::withMessages(['status' => __('core/errors.submit_not_draft')]);
            }
            $stockEntry->setRawAttributes((array) $locked, true)->unsetRelations();
            UsableWarehouse::assertDocument($stockEntry, locked: true);
            $this->assertWorkOrderNotVoided($stockEntry);

            // Pemeriksaan dengan pembacaan biasa: sesudah dokumen sumber terkunci.
            $this->assertDistinctWarehouses($stockEntry);
            $this->assertStockRows($stockEntry);
            // Pra-pemeriksaan periode juga di awal submit, supaya dokumen yang akan menunggu persetujuan langsung ditolak.
            // Task 11.1, review 12 Desember 2026.
            $periods = app(FiscalPeriodService::class);
            $periods->assertDocumentDateCanBeSubmitted($periods->bookingDate($stockEntry->date ?? now()), Auth::user(), $stockEntry);

            $stockEntry->update([
                'code' => FormatingSeries::generate(StockEntry::class, $stockEntry),
            ]);
            if ($stockEntry->referenceable_type && $stockEntry->referenceable_id) {
                event(new DocumentSubmitted($stockEntry, $stockEntry->referenceable));
            }
            if (\in_array($stockEntry->type, ['item_issue', 'item_transfer', 'item_consumption'])) {
                $items = $stockEntry->items()
                    ->with(['item', 'item.item', 'sourceWarehouse', 'unit'])
                    ->get();
                $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
                    ->whereIn('warehouse_id', $items->pluck('source_warehouse_id'))
                    ->with(['unit'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy(fn ($stock) => $this->getStockKey($stock->item_variant_id, $stock->warehouse_id));
                $errorItems = [];
                // Akumulasi permintaan per stok dalam satu dokumen: ready_quantity di model tidak ikut berubah setelah update
                // cadangan (kolom turunan), sehingga baris kedua untuk item dan gudang yang sama lolos tanpa ini (temuan 48).
                $requestedByStock = [];
                foreach ($items as $item) {
                    $stockKey  = $this->getStockKey($item->item_id, $item->source_warehouse_id);
                    $stock     = $stocks->get($stockKey);
                    $itemLabel = "{$item->item->code} - {$item->item->item_name}";

                    if (! $stock) {
                        $errorItems[] = __('inventory/stock.not_in_warehouse', ['item' => $itemLabel, 'warehouse' => $item->sourceWarehouse->name]);

                        continue;
                    }
                    $quantity = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
                    $readyNow = $stock->ready_quantity - ($requestedByStock[$stockKey] ?? 0);
                    if ($readyNow < $quantity) {
                        $stockUnitName = $stock->unit?->name;
                        $orderUnitName = $item->unit?->name;
                        $errorItems[]  = __('inventory/stockEntry.insufficient_stock', [
                            'item'       => $itemLabel,
                            'warehouse'  => $item->sourceWarehouse->name,
                            'ready'      => $readyNow,
                            'needed'     => $quantity,
                            'stock_unit' => $stockUnitName,
                            'quantity'   => $item->quantity,
                            'order_unit' => $orderUnitName,
                        ]);

                        continue;
                    }
                    $requestedByStock[$stockKey] = ($requestedByStock[$stockKey] ?? 0) + $quantity;
                    $stock->updateDetails('increment', 'reservations', $this->reservationKey($stockEntry), $quantity);
                }
                if (\count($errorItems) > 0) {
                    throw ValidationException::withMessages([
                        'items' => $errorItems,
                    ]);
                }
            }

            $stockEntry->checkApproval();
            // `checkApproval` dapat sudah meng-commit tingkat ini.
            while (DB::transactionLevel() > $level) {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack($level);

            throw $e;
        }

        return $stockEntry;
    }

    /**
     * Seluruh approval (status, stok, saldo akun, dan posting jurnal) berjalan dalam satu `DB::transaction`: exception
     * dari posting jurnal (mis. akun grup/nonaktif, Requirement 2.4) menggulung semuanya dan tidak meninggalkan
     * transaksi menggantung. `DB::transaction` bersarang aman dengan transaksi pemanggil (savepoint).
     */
    public function onApproved(Model $stockEntry): mixed {
        $this->assertDistinctWarehouses($stockEntry);
        $this->assertStockRows($stockEntry);
        // Tanggal pembukuan = tanggal dokumen (D-21, diperluas ke titik posting lain pada 12 Desember 2026, Task 11.1).
        // Periode tertutup atau tak terdefinisi menolak approve sebelum efek apa pun (hanya bila penegakan periode aktif).
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate($stockEntry->date ?? now());
        $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());

        return DB::transaction(fn () => $this->completeApproval($stockEntry, $bookingDate));
    }

    /**
     * Pasangan penahan batal Work Order: baris Work Order dikunci, yang sudah batal atau ditolak tidak menerima Stock Entry.
     * Dikunci sesudah Stock Entry; aman karena batal Work Order hanya membaca Stock Entry, tidak menguncinya.
     */
    private function assertWorkOrderNotVoided(Model $stockEntry): void {
        if ($stockEntry->referenceable_type === WorkOrder::class) {
            SourceDocumentGuard::assertNotVoided('work_orders', [$stockEntry->referenceable_id]);
        }
    }

    private function completeApproval(Model $stockEntry, CarbonInterface $bookingDate): mixed {
        $this->assertWorkOrderNotVoided($stockEntry);
        $stockEntry->update([
            'status' => FormStatus::COMPLETED,
        ]);

        $items           = $stockEntry->items()->with('item', 'item.item', 'item.defaultUom', 'unit', 'sourceWarehouse', 'targetWarehouse')->get();
        $additionalCosts = $stockEntry->additionalCosts()
            ->with([
                'expenseAccount' => function ($q) {
                    $q->lockForUpdate();
                },
            ])
            ->get();

        $totalAdditionalCost = $additionalCosts->sum('amount');
        $movesOut            = \in_array($stockEntry->type, ['item_issue', 'item_transfer', 'item_consumption']);
        $movesIn             = \in_array($stockEntry->type, ['item_receipt', 'item_transfer']);

        // Satu objek per baris stok untuk gudang asal dan tujuan: dua objek untuk baris yang sama saling menimpa saat disimpan.
        $warehouseIds = $items->pluck('source_warehouse_id')->merge($items->pluck('target_warehouse_id'))->filter()->unique();
        $stocks       = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $warehouseIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => $this->getStockKey($stock->item_variant_id, $stock->warehouse_id));

        $stockFor = function (StockEntryItem $item, string $warehouseId) use ($stocks): Stock {
            $key = $this->getStockKey($item->item_id, $warehouseId);
            if (! $stocks->has($key)) {
                $defaultUom = $item->item->defaultUom;
                $stocks->put($key, Stock::lockForUpdate()->firstOrCreate([
                    'item_variant_id' => $item->item_id,
                    'warehouse_id'    => $warehouseId,
                ], [
                    'conversion_factor' => $defaultUom->conversion_factor,
                    'item_unit_id'      => $defaultUom->id,
                    'stock_queue'       => [],
                ]));
            }

            return $stocks->get($key);
        };

        // Semua barang keluar dulu: nilai jurnal dan alokasi biaya tambahan memakai layer yang benar-benar diambil saat ini,
        // bukan taksiran waktu draf.
        $pickedValues = [];
        foreach ($movesOut ? $items : [] as $item) {
            $defaultUom              = $item->item->defaultUom;
            $defaultConvertionFactor = $defaultUom->conversion_factor;
            $qtyNeeded               = $item->quantity * ($item->conversion_factor / $defaultConvertionFactor);
            $stockSource             = $stockFor($item, $item->source_warehouse_id);
            // Pengambilan FIFO boleh melintasi beberapa layer; unit yang disewakan dilewati.
            [$remainingQueue, $picked, $shortage] = StockQueue::pick((array) $stockSource->stock_queue, (float) $qtyNeeded, (float) $stockSource->rented_quantity);
            // Antrean yang kurang membuat stok keluar tanpa nilai; ditolak, transaksi approve dibatalkan seluruhnya.
            if ($shortage > 0.000001) {
                throw ValidationException::withMessages(['items' => __('inventory/stockEntry.fifo_shortage', [
                    'item'     => $item->item->item_name ?? $item->item_id,
                    'quantity' => round($shortage, 4),
                    'unit'     => $defaultUom->unit?->name ?? '',
                ])]);
            }
            app(StockReturnApplications::class)->record($stockEntry, $item->id, null, $stockSource->id, $qtyNeeded, 0, 0, $picked);

            $stockSource->fill([
                'quantity'    => $stockSource->quantity - $qtyNeeded,
                'stock_queue' => $remainingQueue,
            ]);
            // Cadangan yang dipasang submit() dilepas saat stok keluar benar-benar dikurangi (temuan 47, 19 Desember
            // 2026); `updateDetails` sekaligus menyimpan isian di atas.
            $stockSource->updateDetails('remove', 'reservations', $this->reservationKey($stockEntry));

            $stockSource->refresh();
            StockLedgerEntry::create([
                'item_id'                    => $item->item_id,
                'warehouse_id'               => $item->source_warehouse_id,
                'item_unit_id'               => $defaultUom->id,
                'conversion_factor'          => $defaultConvertionFactor,
                'quantity_change'            => -$qtyNeeded,
                'quantity_after_transaction' => $stockSource->actual_quantity,
                'valuation_rate'             => $stockSource->valuation_rate,
                'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stockSource->stock_queue)),
                'change_in_stock_value'      => -\array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $picked)),
                'stock_queue'                => $stockSource->stock_queue,
                'referenceable_type'         => StockEntry::class,
                'referenceable_id'           => $stockEntry->id,
                'transaction_date'           => $stockEntry->date ?? now(),
            ]);

            $pickedValues[$item->id] = StockQueue::value($picked);
            $item->update(['basic_rate' => $pickedValues[$item->id] / $item->quantity]);
            $item->refresh();
        }

        $totalBasicAmount   = $items->sum('basic_amount');
        $totalQuantity      = $items->sum(fn (StockEntryItem $item): float => $item->quantity * ($item->conversion_factor / $item->item->defaultUom->conversion_factor));
        $totalIncomingValue = 0.0;

        foreach ($items as $item) {
            $defaultUom              = $item->item->defaultUom;
            $defaultConvertionFactor = $defaultUom->conversion_factor;
            $qtyNeeded               = $item->quantity * ($item->conversion_factor / $defaultConvertionFactor);
            $basicAmount             = $movesOut ? $pickedValues[$item->id] : $item->basic_amount;
            $additionalCost          = $this->additionalCostShare((float) $basicAmount, (float) $totalBasicAmount, (float) $qtyNeeded, (float) $totalQuantity, (float) $totalAdditionalCost);
            $valuationRate           = ($additionalCost + $basicAmount) / $qtyNeeded;
            $item->update(['additional_cost' => $additionalCost, 'valuation_rate' => $valuationRate]);
            if (! $movesIn) {
                continue;
            }
            $totalIncomingValue += $basicAmount + $additionalCost;

            $stockTarget = $stockFor($item, $item->target_warehouse_id);
            $queue       = (array) $stockTarget->stock_queue;
            $queue[]     = [
                'rate'     => $valuationRate,
                'quantity' => $qtyNeeded,
            ];

            $stockTarget->update([
                'quantity'    => $stockTarget->quantity + $qtyNeeded,
                'stock_queue' => $queue,
            ]);
            $stockTarget->refresh();
            StockLedgerEntry::create([
                'item_id'                    => $item->item_id,
                'warehouse_id'               => $item->target_warehouse_id,
                'item_unit_id'               => $defaultUom->id,
                'conversion_factor'          => $defaultConvertionFactor,
                'quantity_change'            => $qtyNeeded,
                'quantity_after_transaction' => $stockTarget->actual_quantity,
                'valuation_rate'             => $stockTarget->valuation_rate,
                'balance_stock_value'        => \array_sum(array_map(fn ($q) => $q['rate'] * $q['quantity'], $stockTarget->stock_queue)),
                'change_in_stock_value'      => $basicAmount + $additionalCost,
                'stock_queue'                => $stockTarget->stock_queue,
                'referenceable_type'         => StockEntry::class,
                'referenceable_id'           => $stockEntry->id,
                'transaction_date'           => $stockEntry->date ?? now(),
            ]);
        }

        $stockEntry->update([
            'total_outgoing_value' => array_sum($pickedValues),
            'total_incoming_value' => $totalIncomingValue,
        ]);

        // Gateway Posting Engine (Finance Fase 2, Task 8.3; closure legacy dihapus Task 14.1).
        // `UnresolvedAccountRoleException` dan sejenisnya menggulung seluruh approve.
        try {
            $outcome = app(PostingGateway::class)->post(
                app(StockEntryPostingContextFactory::class)->forApproval($stockEntry, $items, $additionalCosts, (float) $totalBasicAmount, $bookingDate),
            );
        } catch (UnresolvedAccountRoleException $e) {
            // Requirement 13.7: galat validasi (bukan 500); `onApproved` membungkus seluruhnya dalam transaksi sehingga
            // status, stok, dan SLE tergulung.
            throw $e->toValidationException();
        }

        // Approve hanya terjadi sekali, jadi jurnal yang ternyata sudah ada adalah inkonsistensi yang menggulung
        // transaksi (Q-P2-12b; mutasi SLE dan stok di atas non-idempoten dan tidak boleh diulang).
        if ($outcome->isAlreadyPosted()) {
            $existing = $outcome->journals[0];

            throw new DuplicatePostingException((string) $existing->getKey(), (string) $existing->posting_key);
        }

        // `accounts.balance_amount` tidak dimutasi di sini (Finance Fase 5, Requirement 10.1): cermin saldonya diperbarui
        // `AccountBalanceProjector` di dalam transaksi posting jurnal, sehingga ikut tergulung bersama approve.
        // Penanda `have_transactions` tetap diisi di sini seperti sebelumnya (mekanisme generik tidak menandainya pada
        // jurnal engine di lingkungan uji), tanpa menyentuh saldo.
        if ($outcome->isPosted()) {
            $accountIds = [];
            foreach ($outcome->journals as $journal) {
                foreach ($journal->lines as $line) {
                    $accountIds[$line->account_id] = true;
                }
            }

            if ($accountIds !== []) {
                DB::table('accounts')->whereIn('id', array_keys($accountIds))->update(['have_transactions' => true]);
            }
        }

        return $stockEntry;
    }

    public function onRejected(Model $stockEntry): mixed {
        DB::transaction(function () use ($stockEntry): void {
            $stockEntry->update([
                'status' => [
                    FormStatus::REJECTED,
                ],
            ]);

            $this->rolllbackItems($stockEntry);
        });

        return $stockEntry;
    }

    public function cancel(Model $stockEntry): mixed {
        // Transaksi tertutup agar penolakan penjaga periode (saat status diubah) membatalkan semuanya, bukan meninggalkan transaksi terbuka.
        DB::transaction(function () use ($stockEntry): void {
            ApprovalInstance::lockForDocument($stockEntry);
            // Baris dikunci lalu dibaca ulang: persetujuan atau pembatalan lain bisa selesai sejak dokumen dimuat.
            StockEntry::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($stockEntry->getKey());
            $stockEntry->refresh();
            if (\in_array(FormStatus::CANCELED, (array) $stockEntry->status, true)) {
                return;
            }
            // Transfer tidak punya jurnal, jadi penjaga pada hook pembatalan jurnal tidak pernah memeriksanya.
            if (\in_array(FormStatus::COMPLETED, (array) $stockEntry->status, true)) {
                app(JournalVoidGuard::class)->assertDocumentMayBeCanceled(app(FiscalPeriodService::class)->bookingDate($stockEntry->date ?? now()));
            }
            $status = (array) $stockEntry->status;
            // Stok dibalik sebelum status disimpan: hook `Submitable` menghapus Stock Ledger Entry yang dibaca pembalikan.
            if (\in_array(FormStatus::COMPLETED, $status, true)) {
                app(StockEntryCancellation::class)->reverseEffects($stockEntry);
            } elseif (! \in_array(FormStatus::DRAFT, $status, true) && ! \in_array(FormStatus::REJECTED, $status, true)) {
                // Cadangan hanya ada selama dokumen menunggu persetujuan.
                $this->rolllbackItems($stockEntry);
            }
            $stockEntry->update([
                'status' => [
                    FormStatus::CANCELED,
                ],
            ]);
        });

        return $stockEntry;

    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
