<?php

namespace App\Services\Purchase;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Inventory\StockReservationChanged;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Purchase\Supplier;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrderItem;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\EffectiveLines;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Tax\InvoiceItemTaxLines;
use App\Services\Finances\Tax\ItemTaxSelection;
use App\Services\Finances\Tax\OrderTaxApplier;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class PurchaseOrderService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data) {
        $data['supplier_id']   = $data['supplier']['id'];
        $data['supplier_name'] = Supplier::find($data['supplier']['id'])?->name;

        $defaultCurrency            = app(SettingsService::class)->get(CoreSetting::class)->default_currency_id;
        $data['currency_code']      = $data['currency']['code'] ?? $defaultCurrency;
        $data['base_currency_code'] = $defaultCurrency;

        if ($data['currency_code'] != $defaultCurrency && empty($data['exchange_rate'])) {
            throw ValidationException::withMessages(['exchange_rate' => __('finances/exchangeRate.errors.required')]);
        }

        $data['exchange_rate'] = $data['currency_code'] == $defaultCurrency ? 1 : $data['exchange_rate'];

        return $data;
    }

    /**
     * @param  array<string, TaxRuleVersion>  $taxRules  versi aturan berlaku pada tanggal dokumen per `tax_id` (`OrderTaxApplier::resolveRules()`)
     */
    private function fillItemRelations(array $data, PurchaseOrder $purchaseOrder, array $units = [], array $taxRules = []) {
        $unit = $units[$data['unit']['id']] ?? null;
        // Pajak majemuk: kolom lama mencerminkan Pajak Utama (pajak pertama); semua pajak ditulis ke pivot oleh `OrderTaxApplier`.
        $primaryTaxId                = ItemTaxSelection::rowTaxIds($data)[0] ?? null;
        $taxRule                     = $taxRules[$primaryTaxId ?? ''] ?? null;
        $data['item_id']             = $data['item']['id'];
        $data['item_unit_id']        = $data['unit']['id'];
        $data['conversion_factor']   = $unit?->conversion_factor ?? 1;
        $data['exchange_rate']       = $purchaseOrder->exchange_rate;
        $data['tax_id']              = $primaryTaxId;
        $data['tax_rate']            = $taxRule !== null ? (float) $taxRule->rate : 0;
        $data['target_warehouse_id'] = $data['target_warehouse']['id'];

        return $data;
    }

    /**
     * `basic_amount` KOTOR (quantity * rate). Diskon dokumen dialokasikan dan pajak tiap item (banyak pajak) dihitung
     * `TaxEngine` lewat `OrderTaxApplier` (Q-MT-12 Opsi A), sama dengan invoice.
     *
     * @param  Collection<int, PurchaseOrderItem>  $items
     * @param  array<string, Tax>  $taxes
     * @param  array<string, TaxRuleVersion>  $taxRules
     * @param  array<string, list<string>>  $itemTaxIds
     * @return array{basic_amount: float, tax_amount: float}
     */
    private function applyDiscountToItems(PurchaseOrder $purchaseOrder, Collection $items, array $taxes, array $taxRules, array $itemTaxIds, mixed $date): array {
        $totals = app(OrderTaxApplier::class)->apply($purchaseOrder, $items, $taxes, $taxRules, $itemTaxIds, $date, $purchaseOrder->currency_code);

        return ['basic_amount' => $totals['net'], 'tax_amount' => $totals['tax']];
    }

    /**
     * Kunci PR sumber dengan urutan yang sama dengan pembatalannya, supaya PO tidak lahir dari PR yang sedang dibatalkan.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function lockSourceRequests(array $items): void {
        $itemIds = collect($items)->where('referenceable_type', PurchaseRequestItem::class)->pluck('referenceable_id')->filter();
        if ($itemIds->isEmpty()) {
            return;
        }

        $requests = PurchaseRequest::withoutGlobalScopes()
            ->whereIn('id', PurchaseRequestItem::whereIn('id', $itemIds)->select('purchase_request_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        if ($requests->contains(fn (PurchaseRequest $request) => \in_array(FormStatus::CANCELED, (array) $request->status, true))) {
            throw ValidationException::withMessages(['items' => __('purchase/purchaseOrder.source_request_canceled')]);
        }
    }

    private function batchLoadUnits(array $data): array {
        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();

        return ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();
    }

    private function fillPaymentScheduleRelations(array $data, PurchaseOrder $purchaseOrder) {
        $data['payment_amount']     = $purchaseOrder->amount * ($data['invoice_portion'] / 100);
        $data['currency_code']      = $purchaseOrder->currency_code;
        $data['base_currency_code'] = $purchaseOrder->base_currency_code;
        $data['exchange_rate']      = $purchaseOrder->exchange_rate;
        $data['for_internal']       = true;
        $data['payment_method_id']  = $data['payment_method']['id'] ?? null;

        return $data;
    }

    public function create(array $data): Model {
        $this->lockSourceRequests($data['items']);
        $applier  = app(OrderTaxApplier::class);
        $taxes    = $applier->loadTaxes($data['items']);
        $taxRules = $applier->resolveRules($data['items'], $taxes, $data['date'] ?? null);

        $data['code']  = FormatingSeries::generate(PurchaseOrder::class, $data, true);
        $purchaseOrder = PurchaseOrder::create($this->fillRelations($data));

        $units = $this->batchLoadUnits($data);

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item      = $this->fillItemRelations($item, $purchaseOrder, $units, $taxRules);
            $itemModel = $purchaseOrder->items()->create($item);
            // basic_amount generated column (quantity * rate) -- belum terisi di object
            // sampai di-refresh dari DB.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $this->recordItemRequestCoverage($itemModel);
            $items->push($itemModel);
        }

        $totals = $this->applyDiscountToItems($purchaseOrder, $items, $taxes, $taxRules, $itemTaxIds, $data['date'] ?? null);
        $purchaseOrder->update([
            'amount'               => $totals['basic_amount'] + $totals['tax_amount'],
            'amount_base_currency' => ($totals['basic_amount'] + $totals['tax_amount']) * ($purchaseOrder->exchange_rate ?? 1),
        ]);

        foreach ($data['payment_schedules'] ?? [] as $payment_schedule) {
            $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $purchaseOrder);
            $purchaseOrder->paymentSchedules()->create([
                ...$payment_schedule,
            ]);
        }

        return $purchaseOrder;
    }

    /**
     * Kalau baris PO ini di-prefill dari halaman Item Request (referenceable
     * mengarah ke SalesOrderItem/InternalOrderItem/AssetServiceConsumedItem —
     * lihat ItemRequestService::buildPrefillItem()), catat coverage-nya supaya
     * baris shortage terkait berkurang/hilang dari daftar Item Request
     * (spec item-request-auto-detect, Requirement 4.1).
     */
    private function recordItemRequestCoverage(PurchaseOrderItem $itemModel): void {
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

    public function update(Model $purchaseOrder, array $data): Model {
        $this->lockSourceRequests($data['items']);
        $applier  = app(OrderTaxApplier::class);
        $taxes    = $applier->loadTaxes($data['items']);
        $taxRules = $applier->resolveRules($data['items'], $taxes, $data['date'] ?? null);

        $purchaseOrder->fillForUpdate($this->fillRelations($data));

        $purchaseOrder->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $purchaseOrder->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $units = $this->batchLoadUnits($data);

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $purchaseOrder, $units, $taxRules);

            if (Ulid::isValid($item['id'])) {
                $itemModel = $existingItems->get($item['id']);
                if ($itemModel) {
                    $itemModel->fill($item);
                    $itemModel->save();
                } else {
                    $itemModel = $purchaseOrder->items()->create($item);
                }
            } else {
                $itemModel = $purchaseOrder->items()->create($item);
            }

            // basic_amount generated column -- refresh supaya nilai terbaru (quantity/rate
            // baru) terbaca sebelum dialokasikan diskon.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $totals = $this->applyDiscountToItems($purchaseOrder, $items, $taxes, $taxRules, $itemTaxIds, $data['date'] ?? null);
        $purchaseOrder->update([
            'amount'               => $totals['basic_amount'] + $totals['tax_amount'],
            'amount_base_currency' => ($totals['basic_amount'] + $totals['tax_amount']) * ($purchaseOrder->exchange_rate ?? 1),
        ]);

        if (\array_key_exists('payment_schedules', $data)) {

            $purchaseOrder->paymentSchedules()
                ->whereNotIn('id', array_column($data['payment_schedules'], 'id'))
                ->delete();
            $paymentScheduleIds = collect($data['payment_schedules'])
                ->pluck('id')
                ->filter(fn ($id) => Ulid::isValid((string) $id))
                ->values()
                ->all();
            $existingPaymentSchedules = $purchaseOrder->paymentSchedules()
                ->whereIn('id', $paymentScheduleIds)
                ->get()
                ->keyBy('id');
            foreach ($data['payment_schedules'] as $payment_schedule) {
                $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $purchaseOrder);
                if (Ulid::isValid($payment_schedule['id'])) {
                    $existingPaymentSchedules->get($payment_schedule['id'])?->update([
                        ...$payment_schedule,
                    ]);

                    continue;
                }
                $purchaseOrder->paymentSchedules()->create([
                    ...$payment_schedule,
                ]);
            }
        }

        return $purchaseOrder;
    }

    public function submit(Model $purchaseOrder): mixed {
        DB::beginTransaction();

        // ensure payment schedule portions valid when provided
        if ($purchaseOrder->paymentSchedules()->exists()) {
            $totalInvoicePortion = $purchaseOrder->paymentSchedules()->sum('invoice_portion');
            if ($totalInvoicePortion != 100) {
                DB::rollBack();
                throw ValidationException::withMessages([
                    'invoice_portion' => 'Total invoice portion must be 100%',
                ]);
            }
        }

        $purchaseOrder->update([
            'code' => FormatingSeries::generate(PurchaseOrder::class, $purchaseOrder),
        ]);

        $items = $purchaseOrder->items()
            ->with(['item'])
            ->get();

        /** @var Collection<string, Stock> $stocks */
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('target_warehouse_id'))
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");

        $validatedItems = [];
        foreach ($items as $item) {
            if (! $item->item->is_stock_item) {
                continue;
            }

            $stockKey = "{$item->item_id}-{$item->target_warehouse_id}";
            /** @var Stock|null $stock */
            $stock = $stocks->get($stockKey);
            if (! $stock) {
                continue;
            }

            $quantity         = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $validatedItems[] = [
                'itemVariantId' => $item->item_id,
                'warehouseId'   => $item->target_warehouse_id,
                'quantity'      => $quantity,
            ];
        }

        if (\count($validatedItems) > 0) {
            event(new StockReservationChanged($purchaseOrder, 'increment', 'incomings', $validatedItems));
        }

        DB::commit();
        $purchaseOrder->checkApproval();

        return $purchaseOrder;
    }

    public function onApproved(Model $purchaseOrder): mixed {
        return DB::transaction(function () use ($purchaseOrder): Model {
            $purchaseOrder->update([
                'status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL],
            ]);

            $items = $purchaseOrder->items()
                ->whereNotNull('referenceable_type')
                ->whereNotNull('referenceable_id')
                ->with([
                    'referenceable',
                    'referenceable.parentRelation',
                    'referenceable.referenceable',
                    'referenceable.referenceable.parentRelation',
                ])
                ->get();

            foreach ($items as $item) {
                $mapData = $item->referenceable instanceof PurchaseRequestItem
                    ? static function (?array $data, Model $reference, Model $source): array {
                        $referenceFactor = (float) ($reference->conversion_factor ?? 1);
                        $sourceFactor    = (float) ($source->conversion_factor ?? 1);
                        if ($referenceFactor <= 0 || $sourceFactor <= 0) {
                            throw ValidationException::withMessages(['items' => __('The item conversion factor must be greater than zero.')]);
                        }

                        return ['ordered_quantity' => $data['ordered_quantity'] * $referenceFactor / $sourceFactor];
                    }
                : null;
                $purchaseOrder->attachConnections($item, [
                    'ordered_quantity' => $item->quantity,
                ], null, $mapData);
            }

            ModelConnection::getReferenceAttributes(PurchaseOrderItem::class, $items->pluck('id')->toArray(), function ($connections, $reference) {
                if ($reference instanceof WorkOrderItem) {
                    return; // dihitung syncWorkOrderOrderedQuantity(), termasuk jalur lewat PR
                }

                $sumOrderedQty = $connections->sum('data.ordered_quantity');
                $reference->update([
                    'ordered_quantity' => $sumOrderedQty,
                ]);
            });

            $this->syncWorkOrderOrderedQuantity($items);

            return $purchaseOrder;
        });
    }

    /**
     * Keputusan 31: `ordered_quantity` baris Work Order = PO langsung + PR turunannya yang sudah menjadi PO.
     * Jumlah PR dibaca dari `ordered_quantity`-nya, bukan dari koneksi WO-PR (baris itu ditimpa tiap PO baru).
     *
     * @param  Collection<int, PurchaseOrderItem>  $items
     */
    private function syncWorkOrderOrderedQuantity(Collection $items): void {
        $ids = $items->map(fn (PurchaseOrderItem $item) => match (true) {
            $item->referenceable_type === WorkOrderItem::class                 => $item->referenceable_id,
            $item->referenceable?->referenceable_type === WorkOrderItem::class => $item->referenceable->referenceable_id,
            default                                                            => null,
        })->filter()->unique();

        foreach (WorkOrderItem::whereIn('id', $ids)->get() as $workOrderItem) {
            $factor     = $workOrderItem->conversion_factor ?: 1;
            $direct     = $this->orderedByActiveOrders(WorkOrderItem::class, $workOrderItem->id);
            $viaRequest = PurchaseRequestItem::where('referenceable_type', WorkOrderItem::class)
                ->where('referenceable_id', $workOrderItem->id)
                ->get()
                ->sum(fn (PurchaseRequestItem $item) => $this->orderedByActiveOrders(PurchaseRequestItem::class, $item->id) * ($item->conversion_factor ?: 1) / $factor);

            $workOrderItem->update(['ordered_quantity' => $direct + $viaRequest]);
        }
    }

    /**
     * Kuantitas yang dipesan dari satu baris sumber lewat PO yang masih berlaku (tidak batal, ditolak, atau dihapus).
     * Dibaca dari koneksi, karena `ordered_quantity` baris PR tidak diturunkan saat PO dibatalkan.
     */
    private function orderedByActiveOrders(string $sourceType, string $sourceId): float {
        $connections = ModelConnection::where('model_type', $sourceType)
            ->where('model_id', $sourceId)
            ->where('reference_type', PurchaseOrderItem::class)
            ->get();
        $active = PurchaseOrderItem::whereIn('id', $connections->pluck('reference_id'))
            ->whereHas('purchaseOrder', fn ($query) => $query
                ->withoutGlobalScopes()
                ->whereNull('purchase_orders.deleted_at')
                ->whereJsonDoesntContain('status', FormStatus::CANCELED->value)
                ->whereJsonDoesntContain('status', FormStatus::REJECTED->value))
            ->pluck('id')
            ->flip();

        return (float) $connections->filter(fn ($connection) => $active->has($connection->reference_id))->sum('data.ordered_quantity');
    }

    private function rollbackItems(PurchaseOrder $purchaseOrder) {
        $items = $purchaseOrder->items()
            ->get();
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('target_warehouse_id'))
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");
        $validatedItems = [];
        foreach ($items as $item) {
            $stockKey = "{$item->item_id}-{$item->target_warehouse_id}";
            $stock    = $stocks->get($stockKey);
            if (! $stock) {
                continue;
            }

            $quantity         = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $validatedItems[] = [
                'itemVariantId' => $item->item_id,
                'warehouseId'   => $item->target_warehouse_id,
                'quantity'      => $quantity,
            ];
        }

        if (\count($validatedItems) > 0) {
            event(new StockReservationChanged($purchaseOrder, 'decrement', 'incomings', $validatedItems));
        }
    }

    public function onRejected(Model $purchaseOrder): mixed {
        DB::beginTransaction();
        $purchaseOrder->update([
            'status' => [
                FormStatus::REJECTED,
            ],
        ]);

        $this->rollbackItems($purchaseOrder);
        $this->syncWorkOrderOrderedQuantity($purchaseOrder->items()->with('referenceable')->get());

        DB::commit();

        return $purchaseOrder;
    }

    public function cancel(Model $purchaseOrder): mixed {
        DB::beginTransaction();
        ApprovalInstance::lockForDocument($purchaseOrder);
        $purchaseOrder->update([
            'status' => [
                FormStatus::CANCELED,
            ],
        ]);

        $this->rollbackItems($purchaseOrder);
        $this->syncWorkOrderOrderedQuantity($purchaseOrder->items()->with('referenceable')->get());

        DB::commit();

        return $purchaseOrder;
    }

    public function updatePurchaseOrderBillStatus(PurchaseOrder $purchaseOrder, $returnAgainst): void {
        $unbilledItems = $purchaseOrder->items()->select(['id', 'unbilled_quantity', 'quantity', 'billed_quantity'])->get();
        $totalQty      = $unbilledItems->sum('quantity');
        $totalBilled   = $unbilledItems->sum('billed_quantity');
        // Hasil konversi satuan tidak persis sama dengan kuantitas pesanan.
        if (abs($totalBilled - $totalQty) < 0.0001) {
            $totalBilled = $totalQty;
        }

        if ($totalBilled < 0.0001) {
            $newStatus      = FormStatus::TO_BILL;
            $removeStatuses = [FormStatus::BILLED, FormStatus::PARTIALLY_BILLED, FormStatus::OVER_BILLED];
        } elseif ($totalBilled > $totalQty) {
            $newStatus      = FormStatus::OVER_BILLED;
            $removeStatuses = [FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED];
        } elseif ($totalBilled < $totalQty) {
            $newStatus      = FormStatus::PARTIALLY_BILLED;
            $removeStatuses = [FormStatus::TO_BILL, FormStatus::BILLED, FormStatus::OVER_BILLED];
        } else {
            $newStatus      = FormStatus::BILLED;
            $removeStatuses = [FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::OVER_BILLED];
        }

        $purchaseOrder->update([
            'status' => Utils::replaceStatus($purchaseOrder->status, $removeStatuses, $newStatus),
        ]);
    }

    public function updatePurchaseOrderReceiveStatus(PurchaseOrder $purchaseOrder): void {
        $items         = $purchaseOrder->items()->select('quantity', 'received_quantity')->get();
        $totalQty      = $items->sum('quantity');
        $totalReceived = $items->sum('received_quantity');
        // Hasil konversi satuan (mis. 12 x 1/12) tidak persis sama dengan kuantitas pesanan.
        if (abs($totalReceived - $totalQty) < 0.0001) {
            $totalReceived = $totalQty;
        }

        if ($totalReceived < 0.0001) {
            $newStatus      = FormStatus::TO_RECEIVE;
            $removeStatuses = [FormStatus::RECEIVED, FormStatus::PARTIALLY_RECEIVED, FormStatus::OVER_RECEIVED];
        } elseif ($totalReceived > $totalQty) {
            $newStatus      = FormStatus::OVER_RECEIVED;
            $removeStatuses = [FormStatus::TO_RECEIVE, FormStatus::PARTIALLY_RECEIVED, FormStatus::RECEIVED];
        } elseif ($totalReceived < $totalQty) {
            $newStatus      = FormStatus::PARTIALLY_RECEIVED;
            $removeStatuses = [FormStatus::TO_RECEIVE, FormStatus::RECEIVED, FormStatus::OVER_RECEIVED];
        } else {
            $newStatus      = FormStatus::RECEIVED;
            $removeStatuses = [FormStatus::TO_RECEIVE, FormStatus::PARTIALLY_RECEIVED, FormStatus::OVER_RECEIVED];
        }

        $purchaseOrder->update([
            'status' => Utils::replaceStatus($purchaseOrder->status, $removeStatuses, $newStatus),
        ]);
    }

    public function amend(Model $model): mixed {
        return $model;
    }

    /**
     * Rekonsiliasi PO items berdasarkan data dari Invoice & Receipt terkait.
     * Group per [rate, tax_id, tax_rate, warehouse_id]. Jika >1 group → split item.
     */
    /**
     * Jumlah tiap termin pembayaran mengikuti total dokumen (`amount x invoice_portion / 100`), sama dengan
     * `fillPaymentScheduleRelations()`; dipanggil saat total berubah di luar simpan form (sinkronisasi dari invoice).
     */
    private function refreshPaymentScheduleAmounts(PurchaseOrder $purchaseOrder): void {
        foreach ($purchaseOrder->paymentSchedules()->get() as $schedule) {
            $schedule->update(['payment_amount' => $purchaseOrder->amount * ($schedule->invoice_portion / 100)]);
        }
    }

    /** Kuantitas baris faktur atau penerimaan dalam satuan PO Item. */
    private function inOrderUnit(Model $row, PurchaseOrderItem $poItem): float {
        return (float) $row->quantity * (float) ($row->conversion_factor ?: 1) / (float) ($poItem->conversion_factor ?: 1);
    }

    public function syncItems(PurchaseOrder $purchaseOrder): array {
        return DB::transaction(function () use ($purchaseOrder) {
            $purchaseOrder->loadMissing('items', 'items.taxLines');
            $changedItemIds = [];

            $receiptIds = ModelConnection::where('model_type', PurchaseOrder::class)
                ->where('model_id', $purchaseOrder->id)
                ->where('reference_type', PurchaseReceipt::class)
                ->pluck('reference_id');

            $invoiceIds = ModelConnection::where('model_type', PurchaseOrder::class)
                ->where('model_id', $purchaseOrder->id)
                ->where('reference_type', PurchaseInvoice::class)
                ->pluck('reference_id');

            $syncLog = [];

            foreach ($purchaseOrder->items as $poItem) {
                $invItems = EffectiveLines::of(PurchaseInvoiceItem::whereIn('purchase_invoice_id', $invoiceIds)
                    ->where('purchase_order_item_id', $poItem->id)
                    ->with('taxLines'), 'purchaseInvoice');

                $recItems = EffectiveLines::of(PurchaseReceiptItem::whereIn('purchase_receipt_id', $receiptIds)
                    ->where('purchase_order_item_id', $poItem->id), 'purchaseReceipt');

                if ($invItems->isEmpty() && $recItems->isEmpty()) {
                    continue;
                }

                // Build groups: key = "rate|himpunan terurut tax_id|tax_rate|warehouse_id" (pajak majemuk)
                $groups = collect();

                foreach ($invItems as $ii) {
                    $taxIds   = array_map(fn (array $line): string => $line['tax_id'], InvoiceItemTaxLines::of($ii));
                    $key      = "{$ii->rate}|" . implode(',', $taxIds) . "|{$ii->tax_rate}|{$poItem->target_warehouse_id}";
                    $existing = $groups->get($key, [
                        'qty'                     => 0,
                        'rate'                    => $ii->rate,
                        'tax_ids'                 => $taxIds,
                        'tax_id'                  => $ii->tax_id,
                        'tax_rate'                => $ii->tax_rate,
                        'warehouse_id'            => $poItem->target_warehouse_id,
                        'source_invoice_item_ids' => [],
                        'source_receipt_item_ids' => [],
                    ]);
                    $existing['qty'] += $this->inOrderUnit($ii, $poItem);
                    $existing['source_invoice_item_ids'][] = $ii->id;
                    $groups->put($key, $existing);
                }

                foreach ($recItems as $ri) {
                    $wh     = $ri->target_warehouse_id ?? $poItem->target_warehouse_id;
                    $taxIds = array_map(fn (array $line): string => $line['tax_id'], InvoiceItemTaxLines::of($poItem));
                    $key    = "{$poItem->rate}|" . implode(',', $taxIds) . "|{$poItem->tax_rate}|{$wh}";

                    if ($groups->has($key)) {
                        // Merge qty ke group yang sudah ada dari invoice
                        $existing                              = $groups->get($key);
                        $existing['source_receipt_item_ids'][] = $ri->id;
                        $groups->put($key, $existing);
                    } else {
                        $existing = $groups->get($key, [
                            'qty'                     => 0,
                            'rate'                    => $poItem->rate,
                            'tax_ids'                 => $taxIds,
                            'tax_id'                  => $poItem->tax_id,
                            'tax_rate'                => $poItem->tax_rate,
                            'warehouse_id'            => $wh,
                            'source_invoice_item_ids' => [],
                            'source_receipt_item_ids' => [],
                        ]);
                        $existing['qty'] += $this->inOrderUnit($ri, $poItem);
                        $existing['source_receipt_item_ids'][] = $ri->id;
                        $groups->put($key, $existing);
                    }
                }

                if ($groups->count() === 1) {
                    // Satu group → update PO item langsung
                    $g         = $groups->first();
                    $oldTaxIds = array_map(fn (array $line): string => $line['tax_id'], InvoiceItemTaxLines::of($poItem));
                    $poItem->update([
                        'rate'                => $g['rate'],
                        'tax_id'              => $g['tax_id'],
                        'tax_rate'            => $g['tax_rate'],
                        'target_warehouse_id' => $g['warehouse_id'],
                    ]);
                    // Item yang harga/pajaknya tidak berubah tidak dihitung ulang (Q-MT-12: dokumen lama tetap pada angka tersimpan).
                    if ($poItem->wasChanged(['rate', 'tax_id', 'tax_rate']) || $oldTaxIds !== $g['tax_ids']) {
                        $changedItemIds[] = (string) $poItem->id;
                    }
                    $poItem->refresh();
                    app(OrderTaxApplier::class)->setItemTaxSet($poItem, $g['tax_ids']);
                    $syncLog[] = ['action' => 'update', 'po_item_id' => $poItem->id, 'rate' => $g['rate']];
                } else {
                    // Banyak group → split: soft-delete item lama, buat item baru
                    $parentId = $poItem->id;
                    $poItem->delete();

                    foreach ($groups as $g) {
                        // Generated column tidak bisa di-INSERT; `deleted_at` baris lama (baru dihapus) tidak boleh ikut.
                        $generated = collect(Schema::getColumns($poItem->getTable()))->whereNotNull('generation')->pluck('name')->all();
                        $newItem   = $poItem->replicate([...$generated, 'deleted_at'])->fill([
                            'quantity'            => $g['qty'],
                            'rate'                => $g['rate'],
                            'tax_id'              => $g['tax_id'],
                            'tax_rate'            => $g['tax_rate'],
                            'target_warehouse_id' => $g['warehouse_id'],
                            'received_quantity'   => 0,
                            'billed_quantity'     => 0,
                            'parent_item_id'      => $parentId,
                        ]);
                        $newItem->id = (string) Str::ulid();
                        $newItem->save();
                        $newItem->refresh();
                        app(OrderTaxApplier::class)->setItemTaxSet($newItem, $g['tax_ids']);
                        $changedItemIds[] = (string) $newItem->id;

                        // Hitung qty proporsional dari source IDs group (FK tidak diubah)
                        $newReceived = empty($g['source_receipt_item_ids']) ? 0
                            : $recItems->whereIn('id', $g['source_receipt_item_ids'])->sum(fn ($row) => $this->inOrderUnit($row, $poItem));
                        $newBilled = empty($g['source_invoice_item_ids']) ? 0
                            : $invItems->whereIn('id', $g['source_invoice_item_ids'])->sum(fn ($row) => $this->inOrderUnit($row, $poItem));
                        $newItem->update([
                            'received_quantity' => DerivedQuantity::normalize((float) $newReceived, (float) $g['qty']),
                            'billed_quantity'   => DerivedQuantity::normalize((float) $newBilled, (float) $g['qty']),
                        ]);

                        // Jejak tagihan ikut pindah ke baris pecahannya, agar batal faktur mengurangi `billed_quantity` di sana.
                        DB::table('return_billing_applications')
                            ->where('target_type', 'order_item')
                            ->where('target_id', $parentId)
                            ->whereIn('return_item_id', [
                                ...$g['source_invoice_item_ids'],
                                ...$invItems->whereIn('id', $g['source_invoice_item_ids'])->pluck('return_row_ids')->flatten()->all(),
                            ])
                            ->update(['target_id' => $newItem->id]);

                        $syncLog[] = [
                            'action'              => 'split',
                            'original_po_item_id' => $parentId,
                            'new_po_item_id'      => $newItem->id,
                            'rate'                => $g['rate'],
                            'qty'                 => $g['qty'],
                        ];
                    }
                }
            }

            // Rekalkulasi hanya bila ada item yang berubah (semua item bila ada diskon dokumen, karena alokasinya lintas item).
            if ($changedItemIds !== []) {
                $purchaseOrder->load('items');
                $totals = app(OrderTaxApplier::class)->applyStored($purchaseOrder, $purchaseOrder->items, $purchaseOrder->date, $purchaseOrder->currency_code, $changedItemIds);
                $amount = $totals['net'] + $totals['tax'];
                if (abs($amount - (float) $purchaseOrder->amount) > 0.004) {
                    $purchaseOrder->update([
                        'amount'               => $amount,
                        'amount_base_currency' => $amount * ($purchaseOrder->exchange_rate ?? 1),
                    ]);
                    $this->refreshPaymentScheduleAmounts($purchaseOrder);
                }
            }

            // Update status receive/bill
            $this->updatePurchaseOrderStatus($purchaseOrder);

            // Audit trail
            ModelConnection::create([
                'model_type'     => PurchaseOrder::class,
                'model_id'       => $purchaseOrder->id,
                'reference_type' => 'sync',
                'reference_id'   => (string) Str::ulid(),
                'data'           => [
                    'type'      => 'items_sync',
                    'timestamp' => now()->toISOString(),
                    'splits'    => $syncLog,
                ],
            ]);

            return $syncLog;
        });
    }

    /**
     * Validasi receipt qty == invoice qty per item, lalu sync + status COMPLETED
     */
    public function markDone(PurchaseOrder $purchaseOrder): array {
        return DB::transaction(function () use ($purchaseOrder) {
            $purchaseOrder->items()->lockForUpdate()->get();

            $receiptIds = ModelConnection::where('model_type', PurchaseOrder::class)
                ->where('model_id', $purchaseOrder->id)
                ->where('reference_type', PurchaseReceipt::class)
                ->pluck('reference_id');

            $invoiceIds = ModelConnection::where('model_type', PurchaseOrder::class)
                ->where('model_id', $purchaseOrder->id)
                ->where('reference_type', PurchaseInvoice::class)
                ->pluck('reference_id');

            $mismatches = [];

            foreach ($purchaseOrder->items as $poItem) {
                $receivedQty = EffectiveLines::of(PurchaseReceiptItem::whereIn('purchase_receipt_id', $receiptIds)
                    ->where('purchase_order_item_id', $poItem->id), 'purchaseReceipt')
                    ->sum(fn ($row) => $this->inOrderUnit($row, $poItem));

                $billedQty = EffectiveLines::of(PurchaseInvoiceItem::whereIn('purchase_invoice_id', $invoiceIds)
                    ->where('purchase_order_item_id', $poItem->id), 'purchaseInvoice')
                    ->sum(fn ($row) => $this->inOrderUnit($row, $poItem));

                if (abs($receivedQty - $billedQty) >= 0.0001) {
                    $mismatches[] = [
                        'item_name'    => $poItem->item_name,
                        'received_qty' => $receivedQty,
                        'billed_qty'   => $billedQty,
                    ];
                }
            }

            if (! empty($mismatches)) {
                throw ValidationException::withMessages([
                    'mismatches' => $mismatches,
                ]);
            }

            $syncLog = $this->syncItems($purchaseOrder);

            $purchaseOrder->update([
                'status' => Utils::replaceStatus(
                    $purchaseOrder->fresh()->status,
                    [FormStatus::TO_RECEIVE, FormStatus::PARTIALLY_RECEIVED, FormStatus::RECEIVED,
                        FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED],
                    FormStatus::COMPLETED,
                ),
            ]);

            ModelConnection::create([
                'model_type'     => PurchaseOrder::class,
                'model_id'       => $purchaseOrder->id,
                'reference_type' => 'mark_done',
                'reference_id'   => (string) Str::ulid(),
                'data'           => [
                    'type'      => 'mark_done',
                    'timestamp' => now()->toISOString(),
                    'sync_log'  => $syncLog,
                ],
            ]);

            return ['success' => true, 'sync_log' => $syncLog];
        });
    }

    /**
     * Update kedua status receive & bill di PO setelah sync -- delegasi ke
     * updatePurchaseOrderReceiveStatus()/updatePurchaseOrderBillStatus() (dipakai juga
     * oleh RecalculatePurchaseOrderReceiveStatus/RecalculatePurchaseOrderBillStatus
     * listener) supaya rule status-transition tidak terduplikasi di dua tempat.
     */
    private function updatePurchaseOrderStatus(PurchaseOrder $purchaseOrder): void {
        $purchaseOrder->load('items');

        $this->updatePurchaseOrderReceiveStatus($purchaseOrder);
        $this->updatePurchaseOrderBillStatus($purchaseOrder, null);
    }
}
