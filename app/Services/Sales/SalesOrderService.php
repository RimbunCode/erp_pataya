<?php

namespace App\Services\Sales;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\DocumentSubmitted;
use App\Events\Inventory\StockReservationChanged;
use App\Models\Asset\Asset;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Model;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrder;
use App\Services\Core\EffectiveLines;
use App\Services\Core\LocaleNumberFormat;
use App\Services\Core\Setting\SettingsService;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\SourceQuantityGuard;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\LineProgress;
use App\Services\Finances\PaymentTermAmounts;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Tax\InvoiceItemTaxLines;
use App\Services\Finances\Tax\ItemTaxSelection;
use App\Services\Finances\Tax\OrderTaxApplier;
use App\Services\Inventory\OrderStockHold;
use App\Traits\HasDefaultDelete;
use App\Utils;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class SalesOrderService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data, ?SalesOrder $existing = null) {
        $data['customer_id']          = $data['customer']['id'];
        $data['customer_name']        = Customer::find($data['customer']['id'])?->name;
        $data['customer_branch_id']   = $data['customer_branch']['id'];
        $data['customer_branch_name'] = Branch::find($data['customer_branch']['id'])?->name;

        $defaultCurrency            = app(SettingsService::class)->get(CoreSetting::class)->default_currency_id;
        $data['currency_code']      = $data['currency']['code'] ?? $defaultCurrency;
        $data['base_currency_code'] = $defaultCurrency;

        if ($data['currency_code'] != $defaultCurrency && empty($data['exchange_rate'])) {
            throw ValidationException::withMessages(['exchange_rate' => __('finances/exchangeRate.errors.required')]);
        }

        $data['exchange_rate'] = $data['currency_code'] == $defaultCurrency ? 1 : $data['exchange_rate'];

        $trace                                 = app(DocumentExchangeRateResolver::class)->resolve($data['currency_code'], $data['date'] ?? null, $data['exchange_rate']);
        $data['exchange_rate_source']          = $trace['exchange_rate_source'];
        $data['exchange_rate_date']            = $trace['exchange_rate_date'];
        $reason                                = trim((string) ($data['exchange_rate_override_reason'] ?? ''));
        $data['exchange_rate_override_reason'] = $trace['exchange_rate_source'] === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT && $reason !== '' ? $reason : null;
        // Pelaku selalu ditentukan server; nilai kiriman ditimpa.
        $data['exchange_rate_override_by_id'] = app(InvoiceRateOverride::class)->recordedActor($existing, SalesOrder::class, $data);

        return $data;
    }

    /**
     * @param  array<string, TaxRuleVersion>  $taxRules  versi aturan berlaku pada tanggal dokumen per `tax_id` (`OrderTaxApplier::resolveRules()`)
     */
    private function fillItemRelations(array $data, SalesOrder $salesOrder, array $units = [], array $taxRules = []) {
        $data['item_id']  = $data['item']['id'] ?? null;
        $data['asset_id'] = $data['asset']['id'] ?? null;
        $unitId           = $data['asset_id'] ? null : ($data['unit']['id'] ?? null);
        $unit             = $units[$unitId] ?? null;
        // Pajak majemuk: kolom lama mencerminkan Pajak Utama (pajak pertama); semua pajak ditulis ke pivot oleh `OrderTaxApplier`.
        $primaryTaxId                = ItemTaxSelection::rowTaxIds($data)[0] ?? null;
        $taxRule                     = $taxRules[$primaryTaxId ?? ''] ?? null;
        $data['item_unit_id']        = $unitId;
        $data['conversion_factor']   = $unit?->conversion_factor ?? 1;
        $data['tax_id']              = $primaryTaxId;
        $data['tax_rate']            = $taxRule !== null ? (float) $taxRule->rate : 0;
        $data['currency_code']       = $salesOrder->currency_code;
        $data['base_currency_code']  = $salesOrder->base_currency_code;
        $data['exchange_rate']       = $salesOrder->exchange_rate;
        $data['source_warehouse_id'] = $data['source_warehouse']['id'] ?? null;

        // Requirement 4, spec asset-service-billing: baris referenceable ke
        // AssetService/AssetServiceConsumedItem (opsional) — TIDAK mengubah
        // logic ItemVariant existing di atas, cuma cabang baru untuk field baru.
        if (! empty($data['referenceable']['type']) && ! empty($data['referenceable']['id'])) {
            $data['referenceable_type'] = $data['referenceable']['type'];
            $data['referenceable_id']   = $data['referenceable']['id'];
        }

        return $data;
    }

    /**
     * `basic_amount` KOTOR (quantity * price). Diskon dokumen dialokasikan dan pajak tiap item (banyak pajak) dihitung
     * `TaxEngine` lewat `OrderTaxApplier` (Q-MT-12 Opsi A), sama dengan invoice.
     *
     * @param  Collection<int, SalesOrderItem>  $items
     * @param  array<string, Tax>  $taxes
     * @param  array<string, TaxRuleVersion>  $taxRules
     * @param  array<string, list<string>>  $itemTaxIds
     * @return array{basic_amount: float, tax_amount: float}
     */
    private function applyDiscountToItems(SalesOrder $salesOrder, Collection $items, array $taxes, array $taxRules, array $itemTaxIds, mixed $date): array {
        $totals = app(OrderTaxApplier::class)->apply($salesOrder, $items, $taxes, $taxRules, $itemTaxIds, $date, $salesOrder->currency_code);

        return ['basic_amount' => $totals['net'], 'tax_amount' => $totals['tax']];
    }

    private function fillPaymentScheduleRelations(array $data, SalesOrder $salesOrder) {
        $data['payment_amount']     = $salesOrder->amount * ($data['invoice_portion'] / 100);
        $data['currency_code']      = $salesOrder->currency_code;
        $data['base_currency_code'] = $salesOrder->base_currency_code;
        $data['exchange_rate']      = $salesOrder->exchange_rate;
        $data['for_internal']       = false;

        $data['payment_method_id'] = $data['payment_method']['id'] ?? null;

        return $data;
    }

    public function create(array $data): Model {
        $applier  = app(OrderTaxApplier::class);
        $taxes    = $applier->loadTaxes($data['items']);
        $taxRules = $applier->resolveRules($data['items'], $taxes, $data['date'] ?? null);

        $data['code'] = FormatingSeries::generate(SalesOrder::class, $data, true);
        $salesOrder   = SalesOrder::create($this->fillRelations($data));

        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();
        $units   = ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item      = $this->fillItemRelations($item, $salesOrder, $units, $taxRules);
            $itemModel = $salesOrder->items()->create($item);
            // basic_amount generated column (quantity * price) -- belum terisi di object
            // sampai di-refresh dari DB.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $totals = $this->applyDiscountToItems($salesOrder, $items, $taxes, $taxRules, $itemTaxIds, $data['date'] ?? null);
        $salesOrder->update([
            'amount' => $totals['basic_amount'] + $totals['tax_amount'],
        ]);
        foreach ($data['payment_schedules'] ?? [] as $payment_schedule) {
            $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $salesOrder);
            $salesOrder->paymentSchedules()->create(attributes: [
                ...$payment_schedule,
            ]);
        }

        PaymentTermAmounts::sync($salesOrder);

        return $salesOrder;
    }

    public function update(Model $salesOrder, array $data): Model {
        $applier  = app(OrderTaxApplier::class);
        $taxes    = $applier->loadTaxes($data['items']);
        $taxRules = $applier->resolveRules($data['items'], $taxes, $data['date'] ?? null);

        $salesOrder->fillForUpdate($this->fillRelations($data, $salesOrder), true);

        $salesOrder->items()
            ->whereNotIn('id', array_column($data['items'], 'id'))
            ->delete();
        $itemIds = collect($data['items'])
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        $existingItems = $salesOrder->items()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $unitIds = collect($data['items'])->pluck('unit.id')->filter()->unique()->values();
        $units   = ItemUnit::whereIn('item_units.id', $unitIds)->get()->keyBy('id')->all();

        $items         = collect();
        $itemTaxIds    = [];
        $data['items'] = Utils::numberRows($data['items']);
        foreach ($data['items'] as $item) {
            $item = $this->fillItemRelations($item, $salesOrder, $units, $taxRules);

            if (Ulid::isValid($item['id'])) {
                $itemModel = $existingItems->get($item['id']);
                if ($itemModel) {
                    $itemModel->fill($item);
                    $itemModel->save();
                } else {
                    $itemModel = $salesOrder->items()->create($item);
                }
            } else {
                $itemModel = $salesOrder->items()->create($item);
            }

            // basic_amount generated column -- refresh supaya nilai terbaru (quantity/price
            // baru) terbaca sebelum dialokasikan diskon.
            $itemModel->refresh();
            $itemTaxIds[(string) $itemModel->getKey()] = ItemTaxSelection::rowTaxIds($item);
            $items->push($itemModel);
        }

        $totals = $this->applyDiscountToItems($salesOrder, $items, $taxes, $taxRules, $itemTaxIds, $data['date'] ?? null);
        $salesOrder->fill([
            'amount' => $totals['basic_amount'] + $totals['tax_amount'],
        ]);
        $salesOrder->save();

        // Payload tanpa termin tidak menyentuh termin tersimpan (QA SAL-18).
        if (isset($data['payment_schedules'])) {
            $salesOrder->paymentSchedules()
                ->whereNotIn('id', array_column($data['payment_schedules'], 'id'))
                ->delete();
            $paymentScheduleIds = collect($data['payment_schedules'])
                ->pluck('id')
                ->filter(fn ($id) => Ulid::isValid((string) $id))
                ->values()
                ->all();
            $existingPaymentSchedules = $salesOrder->paymentSchedules()
                ->whereIn('id', $paymentScheduleIds)
                ->get()
                ->keyBy('id');
            foreach ($data['payment_schedules'] as $payment_schedule) {
                $payment_schedule = $this->fillPaymentScheduleRelations($payment_schedule, $salesOrder);
                if (Ulid::isValid($payment_schedule['id'])) {
                    $existingPaymentSchedules->get($payment_schedule['id'])?->update($payment_schedule);

                    continue;
                }
                $salesOrder->paymentSchedules()->create(attributes: [
                    ...$payment_schedule,
                ]);
            }
        } else {
            // Total dapat berubah; jumlah termin mengikutinya.
            foreach ($salesOrder->paymentSchedules()->get() as $schedule) {
                $schedule->update([
                    'payment_amount'     => $salesOrder->amount * ($schedule->invoice_portion / 100),
                    'currency_code'      => $salesOrder->currency_code,
                    'base_currency_code' => $salesOrder->base_currency_code,
                    'exchange_rate'      => $salesOrder->exchange_rate,
                ]);
            }
        }

        PaymentTermAmounts::sync($salesOrder);

        return $salesOrder;
    }

    public function submit(Model $salesOrder): mixed {
        PaymentTermAmounts::assertDueDates($salesOrder);
        app(InvoiceRateOverride::class)->assertRecorded($salesOrder);
        DB::beginTransaction();

        // Sama dengan Purchase Order: termin yang diisi harus genap 100% (SAL-U3).
        if ($salesOrder->paymentSchedules()->exists() && abs((float) $salesOrder->paymentSchedules()->sum('invoice_portion') - 100) > 0.00001) {
            DB::rollBack();

            throw ValidationException::withMessages(['invoice_portion' => __('core/errors.invoice_portion_total')]);
        }

        $salesOrder->update([
            'code' => FormatingSeries::generate(SalesOrder::class, $salesOrder),
        ]);

        if ($salesOrder->referenceable_type && $salesOrder->referenceable_id) {
            event(new DocumentSubmitted($salesOrder, $salesOrder->referenceable));
        }
        $items = $salesOrder->items()
            ->with(['item', 'asset' => fn ($query) => $query->withoutGlobalScope('branch'), 'sourceWarehouse', 'unit'])
            ->get();

        // Ambil semua stok yang dibutuhkan sekaligus untuk menghindari N+1
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id'))
            ->whereIn('warehouse_id', $items->pluck('source_warehouse_id'))
            ->with(['unit'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($stock) => "{$stock->item_variant_id}-{$stock->warehouse_id}");

        $isValid        = ! $salesOrder->is_rent;
        $errorItems     = [];
        $validatedItems = [];
        // Dua baris barang dan gudang yang sama dijumlah: `ready_quantity` tidak berubah di antara baris.
        $requestedByStock = [];
        foreach ($items as $item) {
            if ($item->asset_id) {
                if ($salesOrder->is_rent && $item->asset?->is_rentable) {
                    $isValid = true;
                }

                continue;
            }

            if (! $item->item?->is_stock_item) {
                continue;
            }
            $stockKey = "{$item->item_id}-{$item->source_warehouse_id}";
            /** @var Stock $stock */
            $stock     = $stocks->get($stockKey);
            $itemLabel = "{$item->item->code} - {$item->item->item_name}";

            $availableToRent = $item->item->type == 'vehicle';
            if ($salesOrder->is_rent && $availableToRent) {
                $isValid = true;
            }
            if (! $stock) {
                $errorItems[] = __('inventory/stock.not_in_warehouse', ['item' => $itemLabel, 'warehouse' => $item->sourceWarehouse->name]);

                continue;
            }
            $quantity = $item->quantity * $item->conversion_factor / $stock->conversion_factor;
            $ready    = $stock->ready_quantity - ($requestedByStock[$stockKey] ?? 0);
            if ($ready < $quantity) {
                $stockUnitName = $stock->unit?->name;
                $orderUnitName = $item->unit?->name;
                $errorItems[]  = __('inventory/stock.insufficient', [
                    'item'      => $itemLabel,
                    'warehouse' => $item->sourceWarehouse->name,
                    'available' => LocaleNumberFormat::format((float) $ready, 2) . " {$stockUnitName}",
                    'needed'    => LocaleNumberFormat::format((float) $quantity, 2) . " {$stockUnitName}",
                    'ordered'   => LocaleNumberFormat::format((float) $item->quantity, 2) . " {$orderUnitName}",
                ]);

                continue;
            }
            $requestedByStock[$stockKey] = ($requestedByStock[$stockKey] ?? 0) + $quantity;
            $validatedItems[]            = [
                'itemVariantId' => $item->item_id,
                'warehouseId'   => $item->source_warehouse_id,
                'quantity'      => $quantity,
            ];
        }
        if (! $isValid) {
            $errorItems[] = 'This order is not valid for renting';
        }
        if (\count($errorItems) > 0) {
            DB::rollBack();
            throw ValidationException::withMessages([
                'items' => $errorItems,
            ]);
        }

        if (\count($validatedItems) > 0) {
            event(new StockReservationChanged($salesOrder, 'increment', 'reservations', $validatedItems));
        }

        DB::commit();
        $salesOrder->checkApproval();
        // Sesudah status pesanan ditulis, supaya pengajuan ini ikut terhitung.
        $this->refreshSourceOrderFlag($salesOrder);

        return $salesOrder;
    }

    public function amend(Model $model): mixed {
        return $model;
    }

    public function onApproved(Model $salesOrder): mixed {
        app(InvoiceRateOverride::class)->assertRecorded($salesOrder);
        // Dokumen sumber bisa dibatalkan selagi Sales Order menunggu persetujuan.
        $problem = SourceDocumentGuard::headerProblem($salesOrder->referenceable_type, $salesOrder->referenceable_id, $salesOrder->customer_id, SourceDocumentGuard::VOIDED, lock: true);
        if ($problem !== null) {
            throw ValidationException::withMessages(['status' => $problem]);
        }
        $errors = SourceQuantityGuard::errors($salesOrder);
        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
        $problem = SourceDocumentGuard::workOrderLineProblem($salesOrder->id, SourceDocumentGuard::VOIDED);
        if ($problem !== null) {
            throw ValidationException::withMessages(['items' => $problem]);
        }
        // Urutan kunci: header SO, baris SO, baru aset (spec asset-cancel-and-purchase-return 4.1). Aset batal menggulung status.
        DB::transaction(function () use ($salesOrder): void {
            SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->first(['id']);
            $items = $salesOrder->items()->with(['item' => fn ($query) => $query->withTrashed()])->lockForUpdate()->get();
            Asset::assertNoneCanceled($items->pluck('asset_id'));
            $salesOrder->update([
                // Pesanan jasa saja tidak punya status kirim.
                'status' => $items->contains($this->isDeliverable(...))
                    ? [FormStatus::TO_DELIVER, FormStatus::TO_BILL]
                    : [FormStatus::TO_BILL],
            ]);
        });

        return $salesOrder;
    }

    public function updateSalesOrderStatus(SalesOrder $salesOrder): void {
        $salesOrder = SalesOrder::where('id', $salesOrder->id)->lockForUpdate()->firstOrFail();
        // Dibaca berkunci: snapshot bisa lebih lama daripada kunci header.
        $salesOrder->load(['items' => fn ($query) => $query->lockForUpdate(), 'items.taxLines', 'items.item' => fn ($query) => $query->withTrashed()]);
        $deliverStatus = $this->deliveryStatus($salesOrder);
        $billStatus    = LineProgress::status($salesOrder->items, 'billed_quantity', FormStatus::TO_BILL, FormStatus::PARTIALLY_BILLED, FormStatus::BILLED, FormStatus::OVER_BILLED);

        $status = Utils::replaceStatus($salesOrder->status, [
            FormStatus::TO_DELIVER,
            FormStatus::PARTIALLY_DELIVERED,
            FormStatus::DELIVERED,
            FormStatus::OVER_DELIVERED,
        ], $deliverStatus ?? []);

        $status = Utils::replaceStatus($status, [
            FormStatus::TO_BILL,
            FormStatus::PARTIALLY_BILLED,
            FormStatus::BILLED,
            FormStatus::OVER_BILLED,
        ], $billStatus);

        $salesOrder->update(['status' => $status]);
    }

    /** Baris yang bisa masuk Delivery Note: barang stok dan aset. Jasa tidak pernah dikirim. */
    private function isDeliverable(SalesOrderItem $row): bool {
        return $row->asset_id || $row->item?->is_stock_item;
    }

    /**
     * Status kirim dinilai per baris yang bisa dikirim, dan kelebihan satu baris tidak menutup kekurangan baris lain.
     * Null bila tidak ada baris seperti itu (pesanan jasa saja). Retur sewa juga menaikkan `delivered_quantity`, jadi
     * baris aset SO sewa dinilai dari yang pernah dikirim.
     */
    private function deliveryStatus(SalesOrder $salesOrder): ?FormStatus {
        $rows = $salesOrder->items->filter($this->isDeliverable(...));
        if ($rows->isEmpty()) {
            return null;
        }

        $returned = $salesOrder->is_rent
            ? DeliveryNoteItem::where('referenceable_type', SalesOrderItem::class)
                ->whereIn('referenceable_id', $rows->whereNotNull('asset_id')->modelKeys())
                ->where('returned_quantity', '>', 0)
                ->get(['referenceable_id', 'returned_quantity'])
                ->groupBy('referenceable_id')
                ->map(fn (Collection $lines) => $lines->sum('returned_quantity'))
            : collect();

        $any   = false;
        $short = false;
        $over  = false;
        foreach ($rows as $row) {
            $delivered = (float) $row->delivered_quantity;
            if ($salesOrder->is_rent && $row->asset_id) {
                $delivered = min((float) $row->quantity, $delivered - (float) $returned->get($row->id, 0));
            }
            // Hasil konversi satuan (mis. 12 x 1/12) tidak persis sama dengan kuantitas pesanan.
            $difference = $delivered - (float) $row->quantity;
            $any        = $any || $delivered >= 0.0001;
            $short      = $short || $difference <= -0.0001;
            $over       = $over || $difference >= 0.0001;
        }

        return match (true) {
            ! $any  => FormStatus::TO_DELIVER,
            $short  => FormStatus::PARTIALLY_DELIVERED,
            $over   => FormStatus::OVER_DELIVERED,
            default => FormStatus::DELIVERED,
        };
    }

    /**
     * `reservations` pesanan disetel ke sisa kirim tiap barang dan gudang (`$hold`), atau dilepas seluruhnya. Tandai
     * Selesai melepasnya (pola Closed ERPNext) dan Buka Kembali mencadangkan lagi.
     */
    private function resetReservations(SalesOrder $salesOrder, bool $hold): void {
        $items  = $salesOrder->items()->with(['item' => fn ($query) => $query->withTrashed()])->get();
        $stocks = Stock::whereIn('item_variant_id', $items->pluck('item_id')->filter()->unique()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($stocks as $stock) {
            $remaining = ! $hold ? 0.0 : $items
                ->where('item_id', $stock->item_variant_id)
                ->where('source_warehouse_id', $stock->warehouse_id)
                ->filter(fn (SalesOrderItem $row): bool => blank($row->asset_id) && $row->item?->is_stock_item)
                ->sum(fn (SalesOrderItem $row): float => max(0.0, (float) $row->quantity - (float) $row->delivered_quantity) * (float) ($row->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1));
            $delta = round($remaining - (float) (((array) ($stock->details['reservations'] ?? []))[$salesOrder->code] ?? 0), 6);
            if ($delta != 0.0) {
                $stock->updateDetails($delta > 0 ? 'increment' : 'decrement', 'reservations', $salesOrder->code, abs($delta));
            }
        }
    }

    /**
     * Sisa kirim yang dipegang lagi oleh Buka Kembali memuat barang yang sudah diretur. Jumlahnya dicatat di baris retur,
     * supaya pembatalan retur melepasnya juga bila retur itu disetujui selagi pesanan Selesai (tercatat nol).
     */
    private function recordReturnedReservations(SalesOrder $salesOrder): void {
        $orderLines = $salesOrder->items()->whereNull('asset_id')->get()->keyBy('id');
        $left       = $orderLines->map(fn (SalesOrderItem $row): float => max(0.0, (float) $row->quantity - (float) $row->delivered_quantity));
        $returns    = DeliveryNoteItem::with('deliveryNote')
            ->where('referenceable_type', SalesOrderItem::class)
            ->whereIn('referenceable_id', $orderLines->modelKeys())
            ->whereNotNull('return_against_item_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (DeliveryNoteItem $line): bool => EffectiveLines::inEffect($line->deliveryNote));
        foreach ($returns as $line) {
            $orderLine = $orderLines->get($line->referenceable_id);
            $stock     = Stock::where('item_variant_id', $line->item_id)->where('warehouse_id', $orderLine->source_warehouse_id ?: $line->source_warehouse_id)->first();
            // Tidak dibagi antar-retur: retur mana pun bisa dibatalkan lebih dulu, dan pelepasannya dibatasi sisa kirim pesanan.
            $held = min($left[$orderLine->id], $line->quantityInSourceUnit($orderLine));
            $line->update(['reservation_released' => $stock ? $held * (float) ($orderLine->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1) : 0.0]);
        }
    }

    /**
     * Jumlah tiap termin pembayaran mengikuti total dokumen (`amount x invoice_portion / 100`), sama dengan
     * `fillPaymentScheduleRelations()`; dipanggil saat total berubah di luar simpan form (sinkronisasi dari invoice).
     */
    private function refreshPaymentScheduleAmounts(SalesOrder $salesOrder): void {
        PaymentTermAmounts::sync($salesOrder);
    }

    /**
     * Harga faktur berlaku yang berbeda dari harga pesanan, per satuan baris pesanan. Hanya untuk ditampilkan; harga
     * pesanan tidak diubah. Faktur bermata uang lain tidak dibandingkan.
     *
     * @return array<string, list<float>> id baris pesanan => harga
     */
    public function invoicePriceDifferences(SalesOrder $salesOrder): array {
        // Harga faktur hanya untuk pembaca faktur, dengan aturan daftar faktur (hanya milik sendiri dan cabang).
        $onlyCreator = FinancePermission::onlyCreator(SalesInvoice::class, 'read');
        if ($onlyCreator === null) {
            return [];
        }

        $invoices = SalesInvoice::query()
            ->whereIn('id', ModelConnection::where('model_type', SalesOrder::class)
                ->where('model_id', $salesOrder->id)
                ->where('reference_type', SalesInvoice::class)
                ->pluck('reference_id'))
            ->when($onlyCreator, fn ($query) => $query->where('created_by_id', Auth::id()));
        SalesInvoice::constrainFinanceBranch($invoices);

        $rows = EffectiveLines::of(
            SalesInvoiceItem::whereIn('sales_invoice_id', $invoices->pluck('id'))->whereIn('sales_order_item_id', $salesOrder->items->modelKeys()),
            'salesInvoice',
        )->groupBy('sales_order_item_id');

        return $salesOrder->items->mapWithKeys(fn (Model $item): array => [
            $item->id => $rows->get($item->id, collect())
                ->reject(fn (Model $row): bool => ($row->salesInvoice->currency_code ?? $salesOrder->currency_code) !== $salesOrder->currency_code)
                ->map(fn (Model $row): float => round((float) $row->price * (float) ($item->conversion_factor ?: 1) / (float) ($row->conversion_factor ?: 1), 6))
                ->filter(fn (float $value): bool => abs($value - (float) $item->price) >= 0.0001)
                ->unique()->values()->all(),
        ])->filter()->all();
    }

    public function syncItems(SalesOrder $salesOrder): array {
        return DB::transaction(function () use ($salesOrder) {
            // Header dulu, baru baris: urutan yang sama dengan approve dokumen turunan.
            SourceDocumentGuard::assertOrderInEffect(SalesOrder::where('id', $salesOrder->id)->lockForUpdate()->firstOrFail());
            // Kunci baris dulu: sisa qty untuk `reservations` dibaca dari baris ini (NFR2).
            $salesOrder->items()->lockForUpdate()->get();
            $salesOrder->load('items', 'items.taxLines');
            $changedItemIds = [];

            $deliveryIds = ModelConnection::where('model_type', SalesOrder::class)
                ->where('model_id', $salesOrder->id)
                ->where('reference_type', DeliveryNote::class)
                ->pluck('reference_id');

            $invoiceIds = ModelConnection::where('model_type', SalesOrder::class)
                ->where('model_id', $salesOrder->id)
                ->where('reference_type', SalesInvoice::class)
                ->pluck('reference_id');

            $syncLog = [];

            foreach ($salesOrder->items as $soItem) {
                $invItems = EffectiveLines::of(SalesInvoiceItem::whereIn('sales_invoice_id', $invoiceIds)
                    ->where('sales_order_item_id', $soItem->id)->with('taxLines'), 'salesInvoice');

                $delItems = EffectiveLines::of(DeliveryNoteItem::whereIn('delivery_note_id', $deliveryIds)
                    ->where('referenceable_type', SalesOrderItem::class)
                    ->where('referenceable_id', $soItem->id), 'deliveryNote');

                if ($invItems->isEmpty() && $delItems->isEmpty()) {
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
                $warehouses = $delItems->map(fn (Model $row) => $row->source_warehouse_id ?? $soItem->source_warehouse_id)->unique();

                $taxSet  = $taxSets->count() === 1 ? $taxSets->first() : null;
                $changes = $taxSet ? ['tax_id' => $taxSet['tax_id'], 'tax_rate' => $taxSet['tax_rate']] : [];
                if ($warehouses->count() === 1) {
                    $changes['source_warehouse_id'] = $warehouses->first();
                }
                if ($changes === []) {
                    continue;
                }

                $oldTaxIds       = array_column(InvoiceItemTaxLines::of($soItem), 'tax_id');
                $fromWarehouseId = $soItem->source_warehouse_id;
                $soItem->update($changes);
                OrderStockHold::move($salesOrder, $soItem, 'reservations', 'source_warehouse_id', $fromWarehouseId, 'delivered_quantity', $delItems, 'reservation_released');
                if ($taxSet) {
                    // Item yang pajaknya tidak berubah tidak dihitung ulang (Q-MT-12: dokumen lama tetap pada angka tersimpan).
                    if ($soItem->wasChanged(['tax_id', 'tax_rate']) || $oldTaxIds !== $taxSet['ids']) {
                        $changedItemIds[] = (string) $soItem->id;
                    }
                    $soItem->refresh();
                    app(OrderTaxApplier::class)->setItemTaxSet($soItem, $taxSet['ids']);
                }
                $syncLog[] = ['action' => 'update', 'so_item_id' => $soItem->id, ...$changes];
            }

            if ($changedItemIds !== []) {
                $salesOrder->load('items');
                // Hanya item yang berubah dihitung ulang (semua item bila ada diskon dokumen); `taxLines` dimuat satu query.
                $totals = app(OrderTaxApplier::class)->applyStored($salesOrder, $salesOrder->items, $salesOrder->date, $salesOrder->currency_code, $changedItemIds);
                $amount = $totals['net'] + $totals['tax'];
                if (abs($amount - (float) $salesOrder->amount) > 0.004) {
                    $salesOrder->update(['amount' => $amount]);
                    $this->refreshPaymentScheduleAmounts($salesOrder);
                } elseif ($salesOrder->isDirty(['discount_type', 'discount_rate', 'discount_amount'])) {
                    $salesOrder->save();
                }
            }

            $this->updateSalesOrderStatus($salesOrder);

            ModelConnection::create([
                'model_type'     => SalesOrder::class,
                'model_id'       => $salesOrder->id,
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

    public function markDone(SalesOrder $salesOrder): array {
        return DB::transaction(function () use ($salesOrder) {
            // Header dulu, baru baris; status akhirnya dihitung dari header yang terkunci.
            $salesOrder = SalesOrder::where('id', $salesOrder->id)->lockForUpdate()->firstOrFail();
            $items      = $salesOrder->items()->with([
                'item'  => fn ($query) => $query->withTrashed(),
                'asset' => fn ($query) => $query->withoutGlobalScope('branch')->withTrashed(),
            ])->lockForUpdate()->get();

            SourceDocumentGuard::assertOrderInEffect($salesOrder);
            SourceDocumentGuard::assertNoOpenDocuments('sales', (string) $salesOrder->id);

            $deliveryIds = ModelConnection::where('model_type', SalesOrder::class)
                ->where('model_id', $salesOrder->id)
                ->where('reference_type', DeliveryNote::class)
                ->pluck('reference_id');

            $invoiceIds = ModelConnection::where('model_type', SalesOrder::class)
                ->where('model_id', $salesOrder->id)
                ->where('reference_type', SalesInvoice::class)
                ->pluck('reference_id');

            $mismatches = [];
            foreach ($items as $soItem) {
                $deliveredQty = EffectiveLines::of(DeliveryNoteItem::whereIn('delivery_note_id', $deliveryIds)
                    ->where('referenceable_type', SalesOrderItem::class)
                    ->where('referenceable_id', $soItem->id), 'deliveryNote')
                    ->sum(fn (DeliveryNoteItem $row) => $row->quantityInSourceUnit($soItem));

                $billedQty = EffectiveLines::of(SalesInvoiceItem::whereIn('sales_invoice_id', $invoiceIds)
                    ->where('sales_order_item_id', $soItem->id), 'salesInvoice')
                    ->sum(fn (SalesInvoiceItem $row) => $row->quantity * ($row->conversion_factor ?: 1) / ($soItem->conversion_factor ?: 1));

                // Jasa boleh difaktur tanpa dikirim; yang dikirim melebihi difaktur tetap menahan.
                $difference = $deliveredQty - $billedQty;
                if (($this->isDeliverable($soItem) ? abs($difference) : $difference) >= 0.0001) {
                    // sales_order_items TIDAK punya kolom snapshot `item_name` (beda dgn
                    // purchase_order_items->item_name) -- pakai pola $itemLabel spt
                    // SalesOrderService::submit() di atas, bukan $soItem->item?->name yg
                    // selalu null krn ItemVariant tidak punya kolom `name`.
                    // Baris aset tidak punya barang.
                    $itemLabel = $soItem->item
                        ? "{$soItem->item->code} - {$soItem->item->item_name}"
                        : "{$soItem->asset?->code} - {$soItem->asset?->asset_name}";

                    $mismatches[] = [
                        'item_name'     => $itemLabel,
                        'delivered_qty' => $deliveredQty,
                        'billed_qty'    => $billedQty,
                    ];
                }
            }

            array_push($mismatches, ...$this->offOrderMismatches($salesOrder));

            if (! empty($mismatches)) {
                // Inertia hanya mengirim pesan pertama tiap key: daftar dikirim sebagai satu string JSON, dan `status`
                // (pesan terbaca untuk toast) harus di urutan pertama.
                throw ValidationException::withMessages([
                    'status'     => __('core/reconcile.mismatch'),
                    'mismatches' => json_encode($mismatches),
                ]);
            }

            $syncLog = $this->syncItems($salesOrder);
            // Sesudah sinkron: gudang baris (dan reservasinya) bisa baru saja pindah.
            $this->resetReservations($salesOrder, false);

            $salesOrder->update([
                'status' => Utils::replaceStatus($salesOrder->status, [
                    FormStatus::TO_DELIVER,
                    FormStatus::PARTIALLY_DELIVERED,
                    FormStatus::DELIVERED,
                    FormStatus::OVER_DELIVERED,
                    FormStatus::TO_BILL,
                    FormStatus::PARTIALLY_BILLED,
                    FormStatus::BILLED,
                    FormStatus::OVER_BILLED,
                ], FormStatus::COMPLETED),
            ]);

            ModelConnection::create([
                'model_type'     => SalesOrder::class,
                'model_id'       => $salesOrder->id,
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
     * Barang di luar SO, per barang atau aset dalam satuan dasar, dari baris bebas Delivery Note dan Sales Invoice yang
     * headernya menunjuk SO ini, dikurangi retur (aturan yang sama dengan PO, keputusan pemilik produk 31 Desember 2026):
     * barang stok dan aset harus sama dikirim dan difaktur; jasa hanya tidak boleh dikirim melebihi difaktur.
     *
     * @return list<array{item_name: string, delivered_qty: float, billed_qty: float}>
     */
    private function offOrderMismatches(SalesOrder $salesOrder): array {
        // Barang atau aset yang sudah dihapus tetap dinilai menurut jenisnya; cabang aset bisa berbeda dari cabang SO.
        $with = [
            'item'      => fn ($query) => $query->withTrashed(),
            'item.item' => fn ($query) => $query->withTrashed(),
            'item.defaultUom',
            'asset' => fn ($query) => $query->withoutGlobalScope('branch')->withTrashed(),
        ];
        $sides = [
            'delivered_qty' => EffectiveLines::of(DeliveryNoteItem::with($with)
                ->whereIn('delivery_note_id', DB::table('delivery_notes')->where('referenceable_type', SalesOrder::class)->where('referenceable_id', $salesOrder->id)->select('id'))
                ->whereNull('referenceable_id'), 'deliveryNote'),
            'billed_qty' => EffectiveLines::of(SalesInvoiceItem::with($with)
                ->whereIn('sales_invoice_id', DB::table('sales_invoices')->where('sales_order_id', $salesOrder->id)->select('id'))
                ->whereNull('sales_order_item_id'), 'salesInvoice'),
        ];

        $totals = [];
        $strict = [];
        foreach ($sides as $side => $rows) {
            foreach ($rows as $row) {
                $key          = $row->asset_id ?? $row->item_id;
                $strict[$key] = $row->asset_id !== null || $row->item->is_stock_item || $row->item->item->is_fixed_asset;
                $totals[$key] ??= [
                    'item_name'     => $row->asset_id ? "{$row->asset?->code} - {$row->asset?->asset_name}" : "{$row->item->code} - {$row->item->item_name}",
                    'delivered_qty' => 0.0,
                    'billed_qty'    => 0.0,
                ];
                $totals[$key][$side] += (float) $row->quantity * (float) ($row->conversion_factor ?: 1) / (float) ($row->item?->defaultUom?->conversion_factor ?: 1);
            }
        }

        return array_values(array_filter($totals, function (array $total, string $key) use ($strict): bool {
            $difference = $total['delivered_qty'] - $total['billed_qty'];

            return ($strict[$key] ? abs($difference) : $difference) >= 0.0001;
        }, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Membuka kembali SO "Selesai" (pola Re-open ERPNext): status dihitung ulang dari qty dikirim dan ditagih baris SO.
     * Pajak, gudang, total, dan termin hasil sinkron saat Tandai Selesai mengikuti dokumen yang berlaku dan tidak
     * dikembalikan (pilihan implementasi: nilai lama tidak disimpan utuh).
     */
    public function reopen(SalesOrder $salesOrder): void {
        DB::transaction(function () use ($salesOrder): void {
            $salesOrder = SalesOrder::where('id', $salesOrder->id)->lockForUpdate()->firstOrFail();
            if (! \in_array(FormStatus::COMPLETED, (array) $salesOrder->status, true)) {
                throw ValidationException::withMessages(['status' => __('core/reconcile.reopen_not_completed')]);
            }

            $salesOrder->update([
                'status' => Utils::replaceStatus($salesOrder->status, FormStatus::COMPLETED, [FormStatus::TO_DELIVER, FormStatus::TO_BILL]),
            ]);
            $this->updateSalesOrderStatus($salesOrder);
            $this->resetReservations($salesOrder, true);
            $this->recordReturnedReservations($salesOrder);

            ModelConnection::create([
                'model_type'     => SalesOrder::class,
                'model_id'       => $salesOrder->id,
                'reference_type' => 'reopen',
                'reference_id'   => (string) Str::ulid(),
                'data'           => ['type' => 'reopen', 'timestamp' => now()->toISOString()],
            ]);
        });
    }

    private function rollbackItems(SalesOrder $salesOrder) {
        $this->refreshSourceOrderFlag($salesOrder);
        $items = $salesOrder->items()
            ->get();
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

            $quantity = $item->quantity * $item->conversion_factor / $stock->conversion_factor;

            $validatedItems[] = [
                'itemVariantId' => $item->item_id,
                'warehouseId'   => $item->source_warehouse_id,
                'quantity'      => $quantity,
            ];
        }

        if (\count($validatedItems) > 0) {
            event(new StockReservationChanged($salesOrder, 'decrement', 'reservations', $validatedItems));
        }
    }

    public function onRejected(Model $salesOrder): mixed {
        DB::beginTransaction();
        $salesOrder->update([
            'status' => [
                FormStatus::REJECTED,
            ],
        ]);

        $this->rollbackItems($salesOrder);

        DB::commit();

        return $salesOrder;
    }

    public function cancel(Model $salesOrder): mixed {
        DB::beginTransaction();
        ApprovalInstance::lockForDocument($salesOrder);
        $salesOrder->update([
            'status' => [
                FormStatus::CANCELED,
            ],
        ]);

        $this->rollbackItems($salesOrder);

        DB::commit();

        return $salesOrder;
    }

    /**
     * Penanda `additional_data.order` pada dokumen sumber. Dihitung sesudah commit, dalam transaksi baru yang mengunci baris
     * sumber sebelum membaca apa pun: di dalam transaksi aksi, snapshot MariaDB sudah terbentuk sebelum kunci, sehingga dua
     * pembatalan atau pembatalan bersama pengajuan dapat menulis nilai usang.
     */
    private function refreshSourceOrderFlag(SalesOrder $salesOrder): void {
        if (! $salesOrder->referenceable_type || ! $salesOrder->referenceable_id) {
            return;
        }

        DB::afterCommit(fn () => rescue(fn () => DB::transaction(function () use ($salesOrder): void {
            // Kunci dulu lewat query polos: scope model sumber bisa menjalankan query sendiri sebelum kunci.
            DB::table((new $salesOrder->referenceable_type)->getTable())->where('id', $salesOrder->referenceable_id)->lockForUpdate()->value('id');
            // null bila sumber terhapus atau di luar cabang pengguna.
            $source = $salesOrder->referenceable()->first();
            if ($source === null) {
                return;
            }

            $additionalData          = $source->additional_data ?? [];
            $additionalData['order'] = $source instanceof WorkOrder
                ? ! $source->hasUnorderedQuantity()
                : $this->hasSubmittedOrder($salesOrder);
            $source->update(['additional_data' => $additionalData]);
        }, 3)));
    }

    /** Masih ada Sales Order yang diajukan dari sumber yang sama. */
    private function hasSubmittedOrder(SalesOrder $salesOrder): bool {
        $query = DB::table('sales_orders')
            ->whereNull('deleted_at')
            ->where('referenceable_type', $salesOrder->referenceable_type)
            ->where('referenceable_id', $salesOrder->referenceable_id);
        SourceQuantityGuard::whereSubmitted($query, 'sales_orders');

        return $query->exists();
    }
}
