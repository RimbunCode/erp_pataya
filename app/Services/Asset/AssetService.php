<?php

namespace App\Services\Asset;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Asset\AssetService as AssetServiceDocument;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Model;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\Asset\Depreciation\DepreciationScheduleGenerator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Accounting\PurchaseItemAcquisitionCost;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class AssetService implements SubmitableService {
    public function create(array $data): Model {
        // DB::transaction, bukan begin/commit manual: deadlock di dalam job harus sampai ke transaksi luar untuk diulang.
        return DB::transaction(fn (): Model => $this->createInTransaction($data));
    }

    private function createInTransaction(array $data): Model {
        $this->assertDirectInvoiceUnits(new Asset, $data['purchase_invoice_item_id'] ?? null, $data['purchase_receipt_item_id'] ?? null, (int) ($data['asset_quantity'] ?? 1));
        $data = $this->applyPurchaseLinkOverrides($this->flattenRelationFields($data));

        return Asset::create([
            'code' => FormatingSeries::generate(Asset::class, $data, true),
            ...Arr::only($data, [
                'asset_name', 'asset_category_id', 'asset_location_id',
                'asset_type', 'item_id', 'asset_quantity',
                'is_rentable', 'allow_bulk_quantity',
                'ownership_type', 'ownership_id',
                'ownership_customer_branch_id',
                'custodian_id',
                'purchase_date', 'available_for_use_date',
                'net_purchase_amount', 'gross_purchase_amount',
                'additional_asset_cost',
                'purchase_receipt_id', 'purchase_invoice_id',
                'purchase_receipt_item_id', 'purchase_invoice_item_id',
                'calculate_depreciation', 'is_depreciable',
                'depreciation_method', 'frequency_of_depreciation',
                'total_number_of_depreciations', 'next_depreciation_date',
                'expected_value_after_useful_life', 'salvage_value_percentage',
                'rate_of_depreciation', 'daily_prorata_based',
                'opening_accumulated_depreciation', 'opening_number_of_booked_depreciations',
                'manual_depreciation_amount',
                'maintenance_required',
                'insurance_policy_number', 'insurance_insurer',
                'insurance_insured_value', 'insurance_start_date',
                'insurance_end_date', 'insurance_comprehensive',
            ]),
        ]);
    }

    public function update(Model $model, array $data): Model {
        DB::beginTransaction();

        try {
            // Pemanggil yang sudah mengunci asetnya harus mengunci baris faktur lebih dulu (`AssetController::update`).
            $this->assertDirectInvoiceUnits(
                $model,
                \array_key_exists('purchase_invoice_item_id', $data) ? $data['purchase_invoice_item_id'] : $model->purchase_invoice_item_id,
                \array_key_exists('purchase_receipt_item_id', $data) ? $data['purchase_receipt_item_id'] : $model->purchase_receipt_item_id,
                (int) ($data['asset_quantity'] ?? $model->asset_quantity),
            );
            $data = $this->applyPurchaseLinkOverrides($this->flattenRelationFields($data), $model);
            $model->fill(Arr::only($data, [
                'asset_name', 'asset_category_id', 'asset_location_id',
                'item_id', 'asset_quantity',
                'is_rentable', 'allow_bulk_quantity',
                'ownership_type', 'ownership_id',
                'ownership_customer_branch_id',
                'custodian_id',
                'purchase_date', 'available_for_use_date',
                'net_purchase_amount', 'gross_purchase_amount',
                'additional_asset_cost',
                'purchase_receipt_id', 'purchase_invoice_id',
                'purchase_receipt_item_id', 'purchase_invoice_item_id',
                'calculate_depreciation', 'is_depreciable',
                'depreciation_method', 'frequency_of_depreciation',
                'total_number_of_depreciations', 'next_depreciation_date',
                'expected_value_after_useful_life', 'salvage_value_percentage',
                'rate_of_depreciation', 'daily_prorata_based',
                'opening_accumulated_depreciation', 'opening_number_of_booked_depreciations',
                'manual_depreciation_amount',
                'maintenance_required',
                'insurance_policy_number', 'insurance_insurer',
                'insurance_insured_value', 'insurance_start_date',
                'insurance_end_date', 'insurance_comprehensive',
            ]));

            $model->save();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $model;
    }

    /**
     * Aset tanpa penerimaan tidak boleh memegang lebih dari unit bersih baris faktur yang belum dipegang aset hidup lain
     * (spec asset-cancel-and-purchase-return 2.5).
     *
     * @throws ValidationException
     */
    private function assertDirectInvoiceUnits(Asset $asset, ?string $lineId, ?string $receiptItemId, int $quantity): void {
        if (! $lineId || $receiptItemId) {
            return;
        }
        $line    = PurchaseInvoiceItem::query()->lockForUpdate()->find($lineId);
        $returns = app(AssetPurchaseReturn::class);
        if ($line === null || ! $returns->isDirectInvoiceLine($line)) {
            return;
        }
        $held = Asset::withoutGlobalScope('branch')->alive()->whereNull('purchase_receipt_item_id')->where('purchase_invoice_item_id', $line->id)
            ->whereKeyNot($asset->id)->lockForUpdate()->get()->sum('asset_quantity');
        $max = max(0, $returns->netUnits($line) - (int) $held);
        if ($quantity > $max) {
            throw ValidationException::withMessages(['asset_quantity' => __('asset/asset.quantity_exceeds_invoice_units', ['max' => $max])]);
        }
    }

    public function delete(Model $model): void {
        $model->delete();
    }

    /**
     * Frontend mengirim relasi (asset_category, asset_location) sebagai objek
     * LinkModel utuh ({id, ...}), bukan string id flat. Ekstrak `.id` ke key
     * `_id` yang dikonsumsi Arr::only() di atas, sama seperti pola
     * PurchaseOrderService::fillItemRelations().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    /**
     * Override asset_quantity/purchase_date dari Purchase Receipt Item, dan
     * net_purchase_amount/gross_purchase_amount dari Purchase Invoice Item,
     * saat link manual diisi (spec asset-management-purchase-integration-v2,
     * Requirement 3) -- SELALU dari data server, bukan trust nilai yang
     * dikirim FE (kolom rate/amount PurchaseInvoiceItem bisa ter-gate
     * `visibleFor` untuk user tanpa akses Purchase, target utama fitur ini).
     *
     * Selama tautan penerimaan tidak diganti, `asset_quantity` dari input diabaikan; selama tautan faktur tidak diganti,
     * nilainya dipertahankan. Aset dari penerimaan yang baru ditautkan ke faktur
     * dinilai oleh AssetPurchaseValuation (bagian sebanding unitnya).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyPurchaseLinkOverrides(array $data, ?Asset $current = null): array {
        $keepsReceipt = $current?->purchase_receipt_item_id !== null
            && (! \array_key_exists('purchase_receipt_item_id', $data) || $data['purchase_receipt_item_id'] === $current->purchase_receipt_item_id);
        if ($keepsReceipt) {
            $data['asset_quantity'] = $current->asset_quantity;
        }

        // Induk dokumen selalu milik barisnya; tanpa baris, header dikosongkan (spec v2 Requirement 4.8). Aset lama yang punya
        // header tanpa baris tidak diubah bila header tidak dikirim.
        foreach (['purchase_receipt' => PurchaseReceiptItem::class, 'purchase_invoice' => PurchaseInvoiceItem::class] as $link => $rowClass) {
            $storedRowId = $current?->{"{$link}_item_id"};
            $rowId       = \array_key_exists("{$link}_item_id", $data) ? $data["{$link}_item_id"] : $storedRowId;
            $sendsHeader = \array_key_exists("{$link}_id", $data);
            if (empty($rowId)) {
                if ($sendsHeader || $storedRowId) {
                    $data["{$link}_id"] = null;
                }
            } elseif ($sendsHeader) {
                $data["{$link}_id"] = $rowClass::find($rowId)?->{"{$link}_id"} ?? $data["{$link}_id"];
            }
        }

        if (! empty($data['purchase_receipt_item_id'])) {
            $receiptItem = PurchaseReceiptItem::with(['purchaseReceipt' => fn ($q) => $q->withoutGlobalScope('branch')])->find($data['purchase_receipt_item_id']);
            if ($receiptItem) {
                $data['purchase_receipt_id'] = $receiptItem->purchase_receipt_id;
                if (! $keepsReceipt) {
                    $data['asset_quantity'] = app(AssetPurchaseReturn::class)->netUnits($receiptItem);
                }
                $data['purchase_date'] = $receiptItem->purchaseReceipt?->date ?? ($data['purchase_date'] ?? null);
            }
        }

        if (! empty($data['purchase_invoice_item_id'])) {
            $invoiceItem = PurchaseInvoiceItem::with(['purchaseInvoice' => fn ($q) => $q->withoutGlobalScope('branch')])->find($data['purchase_invoice_item_id']);
            if ($invoiceItem) {
                $data['purchase_invoice_id'] = $invoiceItem->purchase_invoice_id;
                // Nilai perolehan aset selalu dalam mata uang DASAR (keputusan pemilik produk 13 Desember 2026): jumlah
                // baris faktur valas dikalikan kurs faktur, sama dengan nilai yang diposting jurnal faktur. PPN yang
                // dibukukan ke PPN Masukan tidak ikut (keputusan 26 Desember 2026, no. 2).
                $net   = $invoiceItem->toBaseAmount($invoiceItem->basic_amount, $invoiceItem->purchaseInvoice);
                $gross = app(PurchaseItemAcquisitionCost::class)->of($invoiceItem);
                $rowId = \array_key_exists('purchase_receipt_item_id', $data) ? $data['purchase_receipt_item_id'] : $current?->purchase_receipt_item_id;
                $row   = $rowId ? PurchaseReceiptItem::with(['purchaseReceipt' => fn ($q) => $q->withoutGlobalScope('branch')])->find($rowId) : null;
                if ($current?->purchase_invoice_item_id === $invoiceItem->id) {
                    $net   = $current->net_purchase_amount;
                    $gross = $current->gross_purchase_amount;
                } elseif ($row) {
                    // Aset dari penerimaan: bagian unit yang belum ditagih memakai taksiran pesanan.
                    [$net, $gross] = app(AssetPurchaseValuation::class)
                        ->shareFor($row, $invoiceItem, (float) ($data['asset_quantity'] ?? $current?->asset_quantity ?? 1));
                } elseif ((float) $invoiceItem->quantity > 0 && app(AssetPurchaseReturn::class)->isDirectInvoiceLine($invoiceItem)) {
                    // Tanpa penerimaan: nilai mengikuti unit bersih sesudah retur, sama dengan jumlah unitnya.
                    $share = $invoiceItem->netQuantity() / (float) $invoiceItem->quantity;
                    $net *= $share;
                    $gross *= $share;
                }
                $data['net_purchase_amount']   = $net;
                $data['gross_purchase_amount'] = $gross;
                // Tanggal Receipt lebih relevan (barang benar-benar diterima)
                // -- hanya pakai tanggal invoice kalau belum di-set dari Receipt.
                $data['purchase_date'] ??= $invoiceItem->purchaseInvoice?->date;
            }
        }

        return $data;
    }

    private function flattenRelationFields(array $data): array {
        if (isset($data['asset_category']['id'])) {
            $data['asset_category_id'] = $data['asset_category']['id'];
        }
        if (isset($data['asset_location']['id'])) {
            $data['asset_location_id'] = $data['asset_location']['id'];
        }
        // item/custodian/ownership nullable (bisa dikosongkan user) --
        // array_key_exists, bukan isset(...['id']), supaya pengiriman null ikut
        // mengosongkan kolom _id, bukan diabaikan Arr::only().
        if (array_key_exists('item', $data)) {
            $data['item_id'] = $data['item']['id'] ?? null;
        }
        if (array_key_exists('custodian', $data)) {
            $data['custodian_id'] = $data['custodian']['id'] ?? null;
        }
        if (array_key_exists('ownership', $data)) {
            $data['ownership_id'] = $data['ownership']['id'] ?? null;
        }
        if (array_key_exists('ownership_customer_branch', $data)) {
            $data['ownership_customer_branch_id'] = $data['ownership_customer_branch']['id'] ?? null;
        }

        return $data;
    }

    /**
     * Form draft melewati pemeriksaan ini selama nilai perolehan belum diketahui.
     *
     * @throws ValidationException
     */
    private function assertDepreciationWithinCost(Asset $asset): void {
        if (! $asset->calculate_depreciation) {
            return;
        }
        $depreciable = (float) $asset->gross_purchase_amount + (float) $asset->additional_asset_cost;
        $salvage     = (float) $asset->expected_value_after_useful_life;
        $opening     = (float) $asset->opening_accumulated_depreciation;
        if ($salvage > $depreciable) {
            throw ValidationException::withMessages(['status' => __('asset/asset.salvage_exceeds_cost')]);
        }
        if ($opening > 0 && $opening > $depreciable - $salvage) {
            throw ValidationException::withMessages(['status' => __('asset/asset.opening_exceeds_depreciable')]);
        }
    }

    public function submit(Model $model): mixed {
        // Dibaca sebelum transaksi: bacaan pertama di dalamnya harus kunci baris PO.
        $receiptItem = $model->purchase_receipt_item_id ? PurchaseReceiptItem::find($model->purchase_receipt_item_id) : null;

        return DB::transaction(function () use ($model, $receiptItem) {
            // Job hitung ulang (faktur batal, revisi) bisa belum jalan: nilai lama tidak boleh ikut diajukan. Mengunci
            // baris PO, baris penerimaan, lalu aset.
            if ($receiptItem) {
                app(AssetPurchaseValuation::class)->applyReceiptRow($receiptItem);
            }
            $this->assertDirectInvoiceUnits($model, $model->purchase_invoice_item_id, $model->purchase_receipt_item_id, (int) $model->asset_quantity);
            $model->lockDraft();
            $missingFields = [];
            if (! $model->asset_category_id) {
                $missingFields[] = __('asset/asset.columns.asset_category');
            }
            if (! $model->asset_location_id) {
                $missingFields[] = __('asset/asset.columns.asset_location');
            }
            if (! $model->item_id) {
                $missingFields[] = __('asset/asset.columns.item_id');
            }
            $hasPurchaseHistory = $model->purchase_receipt_id || $model->purchase_invoice_id;
            if ($hasPurchaseHistory && ! ($model->purchase_receipt_id && $model->purchase_invoice_id)) {
                $missingFields[] = __('asset/asset.purchase_receipt_or_invoice');
            }
            if ($missingFields !== []) {
                throw ValidationException::withMessages(['status' => __('asset/asset.cannot_submit_incomplete', [
                    'fields' => implode(', ', $missingFields),
                ])]);
            }

            $this->assertDepreciationWithinCost($model);

            $model->update(['code' => FormatingSeries::generate(Asset::class, $model)]);

            // Harus terakhir: `checkApproval` melakukan commit sendiri.
            return $model->checkApproval();
        });
    }

    /**
     * Baris pesanan lalu baris penerimaan dikunci `Controller::cancel` sebelum baris aset (urutan yang sama dengan penilaian).
     *
     * @return list<Builder>
     */
    public function cancelLockQuery(Asset $asset): array {
        $row = $asset->purchase_receipt_item_id
            ? DB::table('purchase_receipt_items')->where('id', $asset->purchase_receipt_item_id)->first(['id', 'purchase_receipt_id', 'purchase_order_item_id', 'replaces_purchase_order_item_id'])
            : null;
        if ($row === null) {
            return [];
        }
        $orderItemId = $row->purchase_order_item_id ?? $row->replaces_purchase_order_item_id;
        // Header pesanan lebih dulu, lalu header penerimaan: urutan yang sama dengan persetujuan retur penerimaan.
        $orderId = DB::table('purchase_receipts')->where('id', $row->purchase_receipt_id)->value('purchase_order_id');

        return [
            SourceDocumentGuard::orderLockQuery('purchase_orders', [$orderId]),
            DB::table('purchase_receipts')->where('id', $row->purchase_receipt_id)->select('id'),
            ...($orderItemId ? [DB::table('purchase_order_items')->where('id', $orderItemId)->select('id')] : []),
            DB::table('purchase_receipt_items')->where('id', $row->id)->select('id'),
        ];
    }

    /** Dipanggil `Controller::cancel` sesudah baris aset terkunci. Jurnal Purchase Invoice tidak disentuh. */
    public function cancel(Model $model): mixed {
        DB::transaction(function () use ($model): void {
            $this->assertCancelable($model);
            try {
                $model->closeDepreciation();
            } catch (ClosedPeriodException $e) {
                throw ValidationException::withMessages(['status' => __('asset/asset.cancel_period_closed', ['reason' => $e->getMessage()])]);
            }
            // Jadwal perawatan tetap ada; `generateDueTask` melewati aset batal.
            $model->update(['status' => [FormStatus::CANCELED]]);
        });

        return $model;
    }

    /**
     * @throws ValidationException
     */
    private function assertCancelable(Asset $asset): void {
        $statuses = (array) $asset->status;
        $state    = match (true) {
            (float) $asset->rental_quantity > 0 || array_intersect(array_column($statuses, 'value'), [FormStatus::IN_RENT->value, FormStatus::PARTIALLY_RENTED->value]) !== [] => 'rented',
            (float) $asset->sold_quantity > 0 || array_intersect(array_column($statuses, 'value'), [FormStatus::SOLD->value, FormStatus::PARTIALLY_SOLD->value]) !== []        => 'sold',
            \in_array(FormStatus::SCRAPPED, $statuses, true)                                                                                                                   => 'scrapped',
            \in_array(FormStatus::ISSUED, $statuses, true)                                                                                                                     => 'issued',
            \in_array(FormStatus::IN_MAINTENANCE, $statuses, true)                                                                                                             => 'in_maintenance',
            \in_array(FormStatus::OUT_OF_ORDER, $statuses, true)                                                                                                               => 'out_of_order',
            default                                                                                                                                                            => null,
        };
        if ($state !== null) {
            throw ValidationException::withMessages(['status' => __('asset/asset.cancel_blocked_state', [
                'code' => $asset->code, 'state' => __("asset/asset.cancel_states.{$state}"),
            ])]);
        }

        $document = $this->firstDocumentUsing($asset);
        if ($document !== null) {
            throw ValidationException::withMessages(['status' => __('asset/asset.cancel_blocked_document', ['code' => $asset->code, 'document' => $document])]);
        }
    }

    /**
     * Nomor dokumen berlaku (bukan draft, ditolak, atau batal; yang menunggu persetujuan ikut) pertama yang memakai aset,
     * di cabang mana pun.
     */
    private function firstDocumentUsing(Asset $asset): ?string {
        $documents = [
            AssetMovement::class        => [AssetMovementItem::class, 'asset_movement_id'],
            AssetValueAdjustment::class => null,
            AssetServiceDocument::class => null,
            SalesOrder::class           => [SalesOrderItem::class, 'sales_order_id'],
            DeliveryNote::class         => [DeliveryNoteItem::class, 'delivery_note_id'],
            SalesInvoice::class         => [SalesInvoiceItem::class, 'sales_invoice_id'],
        ];
        foreach ($documents as $class => $line) {
            $query = $class::query()->withoutGlobalScope('branch');
            foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
                $query->whereJsonDoesntContain('status', $inactive->value);
            }
            if ($line === null) {
                $query->where('asset_id', $asset->id);
            } else {
                [$lineClass, $foreignKey] = $line;
                $query->whereIn('id', $lineClass::query()->withoutGlobalScope('branch')->where('asset_id', $asset->id)->select($foreignKey));
            }
            $found = $query->first(['id', 'code']);
            if ($found !== null) {
                return (string) ($found->code ?? $found->id);
            }
        }

        return null;
    }

    public function amend(Model $model): mixed {
        return $model->amend();
    }

    public function onApproved(Model $model): mixed {
        $status = $model->status ?? [];
        // Remove DRAFT, add SUBMITTED
        $statusValues   = array_map(fn (FormStatus $s) => $s->value, $status);
        $statusValues   = array_values(array_diff($statusValues, [FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value]));
        $statusValues[] = FormStatus::SUBMITTED->value;

        // available_for_use_date default ke sekarang kalau belum diisi -- Asset
        // tanpa tanggal eksplisit dianggap langsung siap pakai saat disubmit,
        // bukan nyangkut di SUBMITTED tanpa job terjadwal yang mempromosikannya
        // ke ACTIVE nanti.
        $model->available_for_use_date ??= now();

        // ponytail: auto-active if available_for_use_date already reached
        if ($model->available_for_use_date->lte(now())) {
            $statusValues   = array_values(array_diff($statusValues, [FormStatus::SUBMITTED->value]));
            $statusValues[] = FormStatus::ACTIVE->value;
        }

        // Convert back to enum objects for FormStatusesCast
        $model->update([
            'status'                 => array_map(fn (string $v) => FormStatus::from($v), $statusValues),
            'available_for_use_date' => $model->available_for_use_date,
        ]);

        if ($model->calculate_depreciation) {
            app(DepreciationScheduleGenerator::class)->generate($model);
        }

        return null;
    }

    public function onRejected(Model $model): mixed {
        // Sama dengan dokumen lain: ditolak, perbaikan lewat amend (keputusan pemilik produk 30 Desember 2026).
        $model->update([
            'status' => [FormStatus::REJECTED],
        ]);

        return null;
    }

    /**
     * Split an Asset into N rows, each with its own category/location/quantity.
     * Monetary fields divided proportionally by quantity ratio per row.
     * Original asset is soft-deleted after split.
     *
     * @param  array<int, array{asset_category_id: string, asset_location_id: string, quantity: int|float}>  $rows
     * @return Collection<int, Asset>
     */
    public function split(Asset $asset, array $rows): Collection {
        $totalQuantity = array_sum(array_column($rows, 'quantity'));
        if (abs($totalQuantity - $asset->asset_quantity) > 0.0001) {
            throw new LogicException(__('asset/asset.split_quantity_mismatch', [
                'total'    => $totalQuantity,
                'expected' => $asset->asset_quantity,
            ]));
        }

        $results = collect();

        DB::transaction(function () use ($asset, $rows, &$results) {
            $amounts = ['net_purchase_amount', 'gross_purchase_amount', 'additional_asset_cost', 'expected_value_after_useful_life', 'insurance_insured_value', 'opening_accumulated_depreciation', 'manual_depreciation_amount'];
            $used    = array_fill_keys($amounts, 0.0);
            $lastKey = array_key_last($rows);

            foreach ($rows as $key => $row) {
                $partQty = (float) $row['quantity'];
                $ratio   = $asset->asset_quantity > 0 ? $partQty / $asset->asset_quantity : 0;
                $share   = [];
                foreach ($amounts as $column) {
                    $share[$column] = round($key === $lastKey
                        ? ($asset->{$column} ?? 0) - $used[$column]
                        : ($asset->{$column} ?? 0) * $ratio, 2);
                    $used[$column] += $share[$column];
                }

                $newAsset = Asset::create([
                    'code'                             => FormatingSeries::generate(Asset::class, $asset->attributesToArray(), true),
                    'asset_name'                       => $asset->asset_name,
                    'asset_category_id'                => $row['asset_category_id'],
                    'asset_location_id'                => $row['asset_location_id'],
                    'asset_type'                       => $asset->asset_type,
                    'item_id'                          => $asset->item_id,
                    'asset_quantity'                   => $partQty,
                    'is_rentable'                      => $asset->is_rentable,
                    'allow_bulk_quantity'              => $asset->allow_bulk_quantity,
                    'ownership_type'                   => $asset->ownership_type,
                    'ownership_id'                     => $asset->ownership_id,
                    'ownership_customer_branch_id'     => $asset->ownership_customer_branch_id,
                    'custodian_id'                     => $asset->custodian_id,
                    'purchase_date'                    => $asset->purchase_date,
                    'available_for_use_date'           => $asset->available_for_use_date,
                    'net_purchase_amount'              => $share['net_purchase_amount'],
                    'gross_purchase_amount'            => $share['gross_purchase_amount'],
                    'additional_asset_cost'            => $share['additional_asset_cost'],
                    'purchase_receipt_id'              => $asset->purchase_receipt_id,
                    'purchase_invoice_id'              => $asset->purchase_invoice_id,
                    'purchase_receipt_item_id'         => $asset->purchase_receipt_item_id,
                    'purchase_invoice_item_id'         => $asset->purchase_invoice_item_id,
                    'calculate_depreciation'           => $asset->calculate_depreciation,
                    'is_depreciable'                   => $asset->is_depreciable,
                    'depreciation_method'              => $asset->depreciation_method,
                    'frequency_of_depreciation'        => $asset->frequency_of_depreciation,
                    'total_number_of_depreciations'    => $asset->total_number_of_depreciations,
                    'expected_value_after_useful_life' => $share['expected_value_after_useful_life'],
                    'salvage_value_percentage'         => $asset->salvage_value_percentage,
                    'rate_of_depreciation'             => $asset->rate_of_depreciation,
                    'daily_prorata_based'              => $asset->daily_prorata_based,
                    'opening_accumulated_depreciation' => $share['opening_accumulated_depreciation'],
                    'manual_depreciation_amount'       => $asset->manual_depreciation_amount !== null ? $share['manual_depreciation_amount'] : null,

                    'opening_number_of_booked_depreciations' => $asset->opening_number_of_booked_depreciations,
                    'maintenance_required'                   => $asset->maintenance_required,
                    'insurance_policy_number'                => $asset->insurance_policy_number,
                    'insurance_insurer'                      => $asset->insurance_insurer,
                    'insurance_insured_value'                => $asset->insurance_insured_value !== null ? $share['insurance_insured_value'] : null,
                    'insurance_start_date'                   => $asset->insurance_start_date,
                    'insurance_end_date'                     => $asset->insurance_end_date,
                    'insurance_comprehensive'                => $asset->insurance_comprehensive,
                    'status'                                 => [FormStatus::DRAFT],
                ]);

                $results->push($newAsset);
            }

            // Split adalah reparenting internal, bukan penghapusan data oleh user —
            // withoutEvents() skip Eloquent model events (termasuk guard canDelete()
            // milik LinkModel) secara eksplisit, tanpa bypass diam-diam lewat raw query.
            Asset::withoutEvents(function () use ($asset) {
                $asset->delete();
            });
        });

        return $results;
    }
}
