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
use App\Services\Asset\AssetServiceService;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\EffectiveLines;
use App\Services\Core\Setting\SettingsService;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\LineProgress;
use App\Services\Finances\PaymentTermAmounts;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Tax\InvoiceItemTaxLines;
use App\Services\Finances\Tax\ItemTaxSelection;
use App\Services\Finances\Tax\OrderTaxApplier;
use App\Services\Inventory\OrderStockHold;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
     * Simpan form menolak PR yang sudah batal; pengajuan dan persetujuan (`$mustBeInEffect`) juga menolak PR yang
     * tidak berlaku lagi.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function lockSourceRequests(array $items, bool $mustBeInEffect = false): void {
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
        $inactive = [FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CLOSED, FormStatus::INACTIVE];
        if ($mustBeInEffect && $requests->contains(fn (PurchaseRequest $request) => $request->trashed()
            || array_filter($inactive, fn (FormStatus $status) => \in_array($status, (array) $request->status, true)) !== [])) {
            throw ValidationException::withMessages(['items' => __('purchase/purchaseOrder.source_request_not_in_effect')]);
        }
    }

    /** Baris PO tersimpan sebagai masukan `lockSourceRequests()`. */
    private function sourceRows(PurchaseOrder $purchaseOrder): array {
        return $purchaseOrder->items()->get()->map(fn (PurchaseOrderItem $item) => $item->only(['referenceable_type', 'referenceable_id']))->all();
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

        app(AssetServiceService::class)->markWaitingPartsForConsumedItems(
            $purchaseOrder->items()->where('referenceable_type', AssetServiceConsumedItem::class)->pluck('referenceable_id')->all(),
        );

        PaymentTermAmounts::sync($purchaseOrder);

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

        if (isset($data['payment_schedules'])) {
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
        } else {
            // Total dapat berubah; jumlah termin mengikutinya.
            foreach ($purchaseOrder->paymentSchedules()->get() as $schedule) {
                $schedule->update([
                    'payment_amount'     => $purchaseOrder->amount * ($schedule->invoice_portion / 100),
                    'currency_code'      => $purchaseOrder->currency_code,
                    'base_currency_code' => $purchaseOrder->base_currency_code,
                    'exchange_rate'      => $purchaseOrder->exchange_rate,
                ]);
            }
        }

        app(AssetServiceService::class)->markWaitingPartsForConsumedItems(
            $purchaseOrder->items()->where('referenceable_type', AssetServiceConsumedItem::class)->pluck('referenceable_id')->all(),
        );

        PaymentTermAmounts::sync($purchaseOrder);

        return $purchaseOrder;
    }

    public function submit(Model $purchaseOrder): mixed {
        PaymentTermAmounts::assertDueDates($purchaseOrder);
        DB::beginTransaction();

        // Lebih dulu dari tulisan apa pun: urutan kunci PR lalu barisnya sama dengan pembatalan PR.
        try {
            $this->lockSourceRequests($this->sourceRows($purchaseOrder), true);
            SourceDocumentGuard::assertLineSourcesNotVoided(PurchaseOrder::class, $purchaseOrder->id);
        } catch (ValidationException $exception) {
            DB::rollBack();

            throw $exception;
        }

        // ensure payment schedule portions valid when provided
        if ($purchaseOrder->paymentSchedules()->exists()) {
            $totalInvoicePortion = $purchaseOrder->paymentSchedules()->sum('invoice_portion');
            if ($totalInvoicePortion != 100) {
                DB::rollBack();
                throw ValidationException::withMessages([
                    'invoice_portion' => __('core/errors.invoice_portion_total'),
                ]);
            }
        }

        $purchaseOrder->update([
            'code' => FormatingSeries::generate(PurchaseOrder::class, $purchaseOrder),
        ]);

        $items = $purchaseOrder->items()
            ->with(['item'])
            ->get();
        // Revisi amend dan baris yang ditambah saat ubah belum tercatat menutup Item Request.
        $items->each($this->recordItemRequestCoverage(...));

        /** @var Collection<string, Stock> $stocks */
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('target_warehouse_id'))
            ->orderBy('id')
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
            $this->lockSourceRequests($this->sourceRows($purchaseOrder), true);

            $purchaseOrder->update([
                'status' => [FormStatus::TO_RECEIVE, FormStatus::TO_BILL],
            ]);

            $items = $purchaseOrder->items()
                ->whereNotNull('referenceable_type')
                ->whereNotNull('referenceable_id')
                ->with([
                    // Suku cadang servis aset tidak punya `referenceable`, jadi sumber kedua dimuat per jenis.
                    'referenceable' => fn (MorphTo $morph) => $morph->morphWith(array_fill_keys(
                        [PurchaseRequestItem::class, WorkOrderItem::class, SalesOrderItem::class, InternalOrderItem::class],
                        ['referenceable.parentRelation'],
                    )),
                    'referenceable.parentRelation',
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
                if ($reference instanceof WorkOrderItem || $reference instanceof PurchaseRequestItem) {
                    return; // dihitung dari PO yang masih berlaku saja, di bawah
                }

                $sumOrderedQty = $connections->sum('data.ordered_quantity');
                $reference->update([
                    'ordered_quantity' => $sumOrderedQty,
                ]);
            });

            $this->syncWorkOrderOrderedQuantity($items);
            $this->syncRequestOrderedQuantity($purchaseOrder);

            return $purchaseOrder;
        });
    }

    /**
     * Keputusan 31: `ordered_quantity` baris Work Order = PO langsung + PR turunannya yang sudah menjadi PO.
     * Jumlah PR dibaca dari koneksi PR-PO, bukan dari koneksi WO-PR (baris itu ditimpa tiap PO baru).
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
     * `ordered_quantity` baris PR = jumlah dari PO yang masih berlaku, jadi PO batal atau ditolak melepasnya. Dihitung
     * sesudah commit, dalam transaksi sendiri yang lebih dulu mengunci header PR (pola
     * `PurchaseRequestService::updatePurchaseRequestReceiveStatus()`).
     */
    private function syncRequestOrderedQuantity(PurchaseOrder $purchaseOrder): void {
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
                    $quantity = PurchaseRequestItem::whereKey($prItemId)->value('quantity');
                    PurchaseRequestItem::whereKey($prItemId)->update([
                        'ordered_quantity' => DerivedQuantity::normalize(
                            $this->orderedByActiveOrders(PurchaseRequestItem::class, $prItemId),
                            $quantity === null ? null : (float) $quantity,
                        ),
                    ]);
                }
            }, 3);
        }));
    }

    /**
     * Kuantitas yang dipesan dari satu baris sumber lewat PO yang sudah disetujui dan masih berlaku.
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
                ->whereJsonDoesntContain('status', FormStatus::DRAFT->value)
                ->whereJsonDoesntContain('status', FormStatus::NEED_APPROVAL->value)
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
            ->orderBy('id')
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
        $this->syncRequestOrderedQuantity($purchaseOrder);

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
        $this->syncRequestOrderedQuantity($purchaseOrder);

        DB::commit();

        return $purchaseOrder;
    }

    public function updatePurchaseOrderBillStatus(PurchaseOrder $purchaseOrder, $returnAgainst): void {
        // Header dibaca ulang berkunci, lebih dulu dari baris: status dari instance lama bisa menimpa tulisan transaksi lain.
        $purchaseOrder  = PurchaseOrder::where('id', $purchaseOrder->id)->lockForUpdate()->firstOrFail();
        $unbilledItems  = $purchaseOrder->items()->select(['id', 'unbilled_quantity', 'quantity', 'billed_quantity'])->lockForUpdate()->get();
        $newStatus      = LineProgress::status($unbilledItems, 'billed_quantity', FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED, FormStatus::OVER_BILLED);
        $removeStatuses = array_values(array_filter(
            [FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED, FormStatus::OVER_BILLED],
            fn (FormStatus $status): bool => $status !== $newStatus,
        ));

        $purchaseOrder->update([
            'status' => Utils::replaceStatus($purchaseOrder->status, $removeStatuses, $newStatus),
        ]);
    }

    public function updatePurchaseOrderReceiveStatus(PurchaseOrder $purchaseOrder): void {
        // Header dibaca ulang berkunci, lebih dulu dari baris: status dari instance lama bisa menimpa tulisan transaksi lain.
        $purchaseOrder  = PurchaseOrder::where('id', $purchaseOrder->id)->lockForUpdate()->firstOrFail();
        $items          = $purchaseOrder->items()->select('quantity', 'received_quantity')->lockForUpdate()->get();
        $newStatus      = LineProgress::status($items, 'received_quantity', FormStatus::TO_RECEIVE, FormStatus::PARTIALLY_RECEIVED, FormStatus::RECEIVED, FormStatus::OVER_RECEIVED);
        $removeStatuses = array_values(array_filter(
            [FormStatus::TO_RECEIVE, FormStatus::PARTIALLY_RECEIVED, FormStatus::RECEIVED, FormStatus::OVER_RECEIVED],
            fn (FormStatus $status): bool => $status !== $newStatus,
        ));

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
        PaymentTermAmounts::sync($purchaseOrder);
    }

    /** Kuantitas baris faktur atau penerimaan dalam satuan PO Item. */
    private function inOrderUnit(Model $row, PurchaseOrderItem $poItem): float {
        return (float) $row->quantity * (float) ($row->conversion_factor ?: 1) / (float) ($poItem->conversion_factor ?: 1);
    }

    /**
     * Harga faktur berlaku yang berbeda dari harga pesanan, per satuan baris pesanan. Hanya untuk ditampilkan; harga
     * pesanan tidak diubah. Faktur bermata uang lain tidak dibandingkan.
     *
     * @return array<string, list<float>> id baris pesanan => harga
     */
    public function invoicePriceDifferences(PurchaseOrder $purchaseOrder): array {
        // Harga faktur hanya untuk pembaca faktur, dengan aturan daftar faktur (hanya milik sendiri dan cabang).
        $onlyCreator = FinancePermission::onlyCreator(PurchaseInvoice::class, 'read');
        if ($onlyCreator === null) {
            return [];
        }

        $invoices = PurchaseInvoice::query()
            ->whereIn('id', ModelConnection::where('model_type', PurchaseOrder::class)
                ->where('model_id', $purchaseOrder->id)
                ->where('reference_type', PurchaseInvoice::class)
                ->pluck('reference_id'))
            ->when($onlyCreator, fn ($query) => $query->where('created_by_id', Auth::id()));
        PurchaseInvoice::constrainFinanceBranch($invoices);

        $rows = EffectiveLines::of(
            PurchaseInvoiceItem::whereIn('purchase_invoice_id', $invoices->pluck('id'))->whereIn('purchase_order_item_id', $purchaseOrder->items->modelKeys()),
            'purchaseInvoice',
        )->groupBy('purchase_order_item_id');

        return $purchaseOrder->items->mapWithKeys(fn (Model $item): array => [
            $item->id => $rows->get($item->id, collect())
                ->reject(fn (Model $row): bool => ($row->purchaseInvoice->currency_code ?? $purchaseOrder->currency_code) !== $purchaseOrder->currency_code)
                ->map(fn (Model $row): float => round((float) $row->rate * (float) ($item->conversion_factor ?: 1) / (float) ($row->conversion_factor ?: 1), 6))
                ->filter(fn (float $value): bool => abs($value - (float) $item->rate) >= 0.0001)
                ->unique()->values()->all(),
        ])->filter()->all();
    }

    public function syncItems(PurchaseOrder $purchaseOrder): array {
        return DB::transaction(function () use ($purchaseOrder) {
            // Header dulu, baru baris: urutan yang sama dengan approve dokumen turunan.
            SourceDocumentGuard::assertOrderInEffect(PurchaseOrder::where('id', $purchaseOrder->id)->lockForUpdate()->firstOrFail());
            // Kunci baris dulu: sisa qty untuk `incomings` dibaca dari baris ini (NFR2).
            $purchaseOrder->items()->lockForUpdate()->get();
            $purchaseOrder->load('items', 'items.taxLines');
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

                // Qty dan harga pesanan tidak diubah, baris tidak dipecah (keputusan pemilik produk 30 Desember 2026).
                // Pajak dan gudang mengikuti dokumen hanya bila semua dokumennya sama.
                $taxSets = $invItems
                    ->map(fn (Model $row): array => [
                        'ids'      => array_column(InvoiceItemTaxLines::of($row), 'tax_id'),
                        'tax_id'   => $row->tax_id,
                        'tax_rate' => $row->tax_rate,
                    ])
                    ->unique(fn (array $set): string => implode(',', $set['ids']) . "|{$set['tax_rate']}");
                $warehouses = $recItems->map(fn (Model $row) => $row->target_warehouse_id ?? $poItem->target_warehouse_id)->unique();

                $taxSet  = $taxSets->count() === 1 ? $taxSets->first() : null;
                $changes = $taxSet ? ['tax_id' => $taxSet['tax_id'], 'tax_rate' => $taxSet['tax_rate']] : [];
                if ($warehouses->count() === 1) {
                    $changes['target_warehouse_id'] = $warehouses->first();
                }
                if ($changes === []) {
                    continue;
                }

                $oldTaxIds       = array_column(InvoiceItemTaxLines::of($poItem), 'tax_id');
                $fromWarehouseId = $poItem->target_warehouse_id;
                $poItem->update($changes);
                OrderStockHold::move($purchaseOrder, $poItem, 'incomings', 'target_warehouse_id', $fromWarehouseId, 'received_quantity', $recItems, 'incoming_released');
                if ($taxSet) {
                    // Item yang pajaknya tidak berubah tidak dihitung ulang (Q-MT-12: dokumen lama tetap pada angka tersimpan).
                    if ($poItem->wasChanged(['tax_id', 'tax_rate']) || $oldTaxIds !== $taxSet['ids']) {
                        $changedItemIds[] = (string) $poItem->id;
                    }
                    $poItem->refresh();
                    app(OrderTaxApplier::class)->setItemTaxSet($poItem, $taxSet['ids']);
                }
                $syncLog[] = ['action' => 'update', 'po_item_id' => $poItem->id, ...$changes];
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
                } elseif ($purchaseOrder->isDirty(['discount_type', 'discount_rate', 'discount_amount'])) {
                    $purchaseOrder->save();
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
                    'items'     => $syncLog,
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
            // Header dulu, baru baris; status akhirnya dihitung dari header yang terkunci.
            $purchaseOrder = PurchaseOrder::where('id', $purchaseOrder->id)->lockForUpdate()->firstOrFail();
            $purchaseOrder->items()->lockForUpdate()->get();

            SourceDocumentGuard::assertOrderInEffect($purchaseOrder);
            SourceDocumentGuard::assertNoOpenDocuments('purchase', (string) $purchaseOrder->id);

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
                // Barang pengganti memenuhi baris PO yang digantikan (porsi `replaced_quantity`, satuan baris PO, dikurangi retur).
                $receivedQty += EffectiveLines::of(PurchaseReceiptItem::whereIn('purchase_receipt_id', $receiptIds)
                    ->where('replaces_purchase_order_item_id', $poItem->id), 'purchaseReceipt')
                    ->sum(fn ($row) => (float) $row->replaced_quantity * (float) $row->quantity / (float) $row->getRawOriginal('quantity'));

                $billedQty = EffectiveLines::of(PurchaseInvoiceItem::whereIn('purchase_invoice_id', $invoiceIds)
                    ->where('purchase_order_item_id', $poItem->id), 'purchaseInvoice')
                    ->sum(fn ($row) => $this->inOrderUnit($row, $poItem));

                if (abs($receivedQty - $billedQty) >= 0.0001) {
                    // `purchase_order_items.item_name` tidak terisi: nama diambil dari barang, juga yang sudah dihapus.
                    $variant      = $poItem->item()->withTrashed()->first();
                    $mismatches[] = [
                        'item_name'    => $variant ? "{$variant->code} - {$variant->item_name}" : $poItem->item_name,
                        'received_qty' => $receivedQty,
                        'billed_qty'   => $billedQty,
                    ];
                }
            }

            // Barang di luar PO, per barang dalam satuan dasar: diterima (berdiri sendiri) tidak boleh melebihi difaktur; barang
            // stok dan aset tetap juga tidak boleh difaktur melebihi diterima. Jasa/ongkir yang difaktur tidak perlu penerimaan
            // (keputusan pemilik produk 30 Desember 2026). Dihitung dari dokumen: `allocated_qty` tidak turun saat retur.
            // Kedua sisi menurut header, sama dengan penautan faktur ke penerimaan.
            // Barang atau induknya yang sudah dihapus tetap dinilai menurut jenisnya.
            $withItem = ['item' => fn ($query) => $query->withTrashed(), 'item.item' => fn ($query) => $query->withTrashed(), 'item.defaultUom'];
            $offOrder = [
                'received_qty' => EffectiveLines::of(PurchaseReceiptItem::with($withItem)->whereIn('purchase_receipt_id', DB::table('purchase_receipts')->where('purchase_order_id', $purchaseOrder->id)->select('id'))
                    ->whereNull('purchase_order_item_id')
                    ->whereNull('replaces_purchase_order_item_id'), 'purchaseReceipt'),
                'billed_qty' => EffectiveLines::of(PurchaseInvoiceItem::with($withItem)
                    ->whereIn('purchase_invoice_id', DB::table('purchase_invoices')->where('purchase_order_id', $purchaseOrder->id)->select('id'))
                    ->whereNull('purchase_order_item_id'), 'purchaseInvoice'),
            ];
            $byItem     = [];
            $stockItems = [];
            foreach ($offOrder as $side => $rows) {
                foreach ($rows as $row) {
                    $stockItems[$row->item_id] = $row->item->is_stock_item || $row->item->item->is_fixed_asset;
                    $byItem[$row->item_id] ??= ['item_name' => "{$row->item->code} - {$row->item->item_name}", 'received_qty' => 0.0, 'billed_qty' => 0.0];
                    $byItem[$row->item_id][$side] += (float) $row->quantity * (float) ($row->conversion_factor ?: 1) / (float) ($row->item->defaultUom?->conversion_factor ?: 1);
                }
            }
            foreach ($byItem as $itemId => $totals) {
                $difference = $totals['received_qty'] - $totals['billed_qty'];
                if (($stockItems[$itemId] ? abs($difference) : $difference) >= 0.0001) {
                    $mismatches[] = $totals;
                }
            }

            if (! empty($mismatches)) {
                // Inertia hanya mengirim pesan pertama tiap key: daftar dikirim sebagai satu string JSON, dan `status`
                // (pesan terbaca untuk toast) harus di urutan pertama.
                throw ValidationException::withMessages([
                    'status'     => __('core/reconcile.mismatch'),
                    'mismatches' => json_encode($mismatches),
                ]);
            }

            $syncLog = $this->syncItems($purchaseOrder);
            // Sinkron menulis status lewat instance lain; tanpa muat ulang, status lama yang ditulis balik.
            $purchaseOrder->refresh();
            // Sesudah sinkron: gudang baris (dan `incomings`-nya) bisa baru saja pindah.
            $this->resetIncomings($purchaseOrder, false);

            $purchaseOrder->update([
                'status' => Utils::replaceStatus(
                    $purchaseOrder->status,
                    [FormStatus::TO_RECEIVE, FormStatus::PARTIALLY_RECEIVED, FormStatus::RECEIVED, FormStatus::OVER_RECEIVED,
                        FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED, FormStatus::OVER_BILLED],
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
     * Membuka kembali PO "Selesai" (pola Re-open ERPNext): status dihitung ulang dari qty diterima dan ditagih baris PO.
     * Pajak, gudang, total, dan termin hasil sinkron saat Tandai Selesai mengikuti dokumen yang berlaku dan tidak
     * dikembalikan (pilihan implementasi: nilai lama tidak disimpan utuh).
     */
    public function reopen(PurchaseOrder $purchaseOrder): void {
        DB::transaction(function () use ($purchaseOrder): void {
            $purchaseOrder = PurchaseOrder::where('id', $purchaseOrder->id)->lockForUpdate()->firstOrFail();
            if (! \in_array(FormStatus::COMPLETED, (array) $purchaseOrder->status, true)) {
                throw ValidationException::withMessages(['status' => __('core/reconcile.reopen_not_completed')]);
            }

            $purchaseOrder->update([
                'status' => Utils::replaceStatus($purchaseOrder->status, FormStatus::COMPLETED, [FormStatus::TO_RECEIVE, FormStatus::TO_BILL]),
            ]);
            $this->updatePurchaseOrderStatus($purchaseOrder);
            $this->resetIncomings($purchaseOrder, true);

            ModelConnection::create([
                'model_type'     => PurchaseOrder::class,
                'model_id'       => $purchaseOrder->id,
                'reference_type' => 'reopen',
                'reference_id'   => (string) Str::ulid(),
                'data'           => ['type' => 'reopen', 'timestamp' => now()->toISOString()],
            ]);
        });
    }

    /**
     * `incomings` pesanan disetel ke sisa terima tiap barang dan gudang (`$hold`), atau dilepas seluruhnya. Tandai
     * Selesai melepasnya (pola Closed ERPNext) dan Buka Kembali memegangnya lagi, sama dengan reservasi Sales Order.
     */
    private function resetIncomings(PurchaseOrder $purchaseOrder, bool $hold): void {
        $items  = $purchaseOrder->items()->with(['item' => fn ($query) => $query->withTrashed()])->get();
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id')->filter()->unique()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($stocks as $stock) {
            $remaining = ! $hold ? 0.0 : $items
                ->where('item_id', $stock->item_variant_id)
                ->where('target_warehouse_id', $stock->warehouse_id)
                ->filter(fn (PurchaseOrderItem $row): bool => (bool) $row->item?->is_stock_item)
                ->sum(fn (PurchaseOrderItem $row): float => max(0.0, (float) $row->quantity - (float) $row->received_quantity) * (float) ($row->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1));
            $delta = round($remaining - (float) (((array) ($stock->details['incomings'] ?? []))[$purchaseOrder->code] ?? 0), 6);
            if ($delta != 0.0) {
                $stock->updateDetails($delta > 0 ? 'increment' : 'decrement', 'incomings', $purchaseOrder->code, abs($delta));
            }
        }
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
