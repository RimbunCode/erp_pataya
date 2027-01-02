<?php

namespace App\Services\Purchase\Cancellation;

use App\Enums\FormStatus;
use App\Events\Purchase\Order\PurchaseOrderReceiveStatusRecalculationRequested;
use App\Events\Purchase\Request\PurchaseRequestReceiveStatusRecalculationRequested;
use App\Jobs\Asset\RecalculateAssetPurchaseValuationJob;
use App\Models\Asset\Asset;
use App\Models\Inventory\Stock;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalVoidGuard;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pembatalan Purchase Receipt yang sudah disetujui membalik seluruh efeknya (keputusan pemilik produk 13 Desember 2026):
 * stok (`stocks.quantity` dan layer `stock_queue` milik baris receipt), reservasi `incomings` PO, `received_quantity` baris PO
 * (termasuk PO Item yang digantikan pada substitusi) beserta status PO/PR, dan, untuk dokumen retur, `returned_quantity` baris
 * asal serta layer yang dikurangi retur. Jurnal GL (voided) dan Stock Ledger Entry dibereskan hook `Submitable`.
 *
 * Penolakan, semuanya sebelum penulisan apa pun dan di bawah kunci baris Purchase Receipt:
 * - receipt maju: masih ada retur aktif atas dokumen ini; atau nilainya sudah diambil Purchase Invoice yang masih aktif
 *   (Purchase Invoice itu harus dibatalkan lebih dulu); atau barangnya sudah terpakai/terjual sebagian (layer receipt di queue
 *   tinggal sebagian, atau stok akan menjadi minus);
 * - tanggal pembukuan dokumen ditolak `JournalVoidGuard` (periode hard closed, tahun fiskal ditutup, atau tanggal kunci pajak).
 *
 * Dokumen yang belum pernah disetujui tidak punya efek stok, sehingga hanya statusnya yang berubah. Pembalikan retur memakai
 * jejak penerapan (`StockReturnApplications`).
 *
 * Receipt yang asetnya sudah diajukan ditolak dibatalkan (asetnya dibatalkan dulu); aset draft ikut dibatalkan
 * (keputusan pemilik produk 31 Desember 2026, spec asset-cancel-and-purchase-return 2.7). Aset yang belum dibuat tidak
 * menahan: job pembuatannya melewati receipt batal.
 */
final class PurchaseReceiptCancellation {
    private const float EPSILON = 0.000001;

    public function __construct(private readonly StockReturnApplications $applications) {}

    /**
     * Nomor retur aktif (bukan draft/ditolak/dibatalkan) atas dokumen ini.
     *
     * @return list<string>
     */
    public function activeReturns(PurchaseReceipt $receipt): array {
        return DB::table('purchase_receipts')
            ->where('return_against_id', $receipt->getKey())
            ->whereNull('deleted_at')
            ->whereNull('canceled_at')
            ->where(fn ($query) => $this->excludeInactiveStatuses($query, 'status'))
            ->orderBy('code')->limit(5)->pluck('code')->all();
    }

    /**
     * Nomor Purchase Invoice aktif (bukan draft/ditolak/dibatalkan, bukan retur; termasuk yang masih menunggu persetujuan) yang
     * menyentuh PO Item atau baris receipt dokumen ini, atau, untuk baris receipt berdiri sendiri, invoice item bebas pada PO
     * yang sama untuk barang yang sama yang sudah mengalokasikan kuantitas. Pembatalan faktur mengembalikan penilaian queue
     * (`PurchaseInvoiceService::revertStockValuation`), sehingga faktur yang sudah dibatalkan tidak lagi memblokir. Dipanggil di bawah kunci stok receipt, supaya
     * persetujuan faktur yang bersamaan menunggu (atau sudah terlihat) sebelum pembatalan berjalan.
     *
     * @return list<string>
     */
    public function activeInvoices(PurchaseReceipt $receipt): array {
        $rows = DB::table('purchase_receipt_items')
            ->where('purchase_receipt_id', $receipt->getKey())
            ->whereNull('deleted_at')
            ->get(['id', 'item_id', 'purchase_order_item_id', 'replaces_purchase_order_item_id']);
        if ($rows->isEmpty()) {
            return [];
        }

        $orderItemIds = $rows->pluck('purchase_order_item_id')->merge($rows->pluck('replaces_purchase_order_item_id'))->filter()->unique()->values()->all();
        $receiptIds   = $rows->pluck('id')->all();
        $freeItemIds  = $rows->filter(fn (object $row): bool => $row->purchase_order_item_id === null && $row->replaces_purchase_order_item_id === null)
            ->pluck('item_id')->unique()->values()->all();

        $query = DB::table('purchase_invoice_items as items')
            ->join('purchase_invoices as invoices', 'invoices.id', '=', 'items.purchase_invoice_id')
            ->whereNull('items.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->whereNull('invoices.canceled_at')
            ->whereNull('invoices.return_against_id')
            ->where(fn ($query) => $this->excludeInactiveStatuses($query, 'invoices.status'))
            ->where(function ($query) use ($orderItemIds, $receiptIds, $freeItemIds, $receipt): void {
                $query->whereIn('items.purchase_receipt_item_id', $receiptIds);
                if ($orderItemIds !== []) {
                    $query->orWhereIn('items.purchase_order_item_id', $orderItemIds);
                }
                if ($freeItemIds !== [] && $receipt->purchase_order_id !== null) {
                    $query->orWhere(function ($free) use ($freeItemIds, $receipt): void {
                        $free->whereNull('items.purchase_order_item_id')
                            ->whereNull('items.purchase_receipt_item_id')
                            ->whereIn('items.item_id', $freeItemIds)
                            ->where('items.allocated_qty', '>', 0)
                            ->where('invoices.purchase_order_id', $receipt->purchase_order_id);
                    });
                }
            });

        return $query->distinct()->orderBy('invoices.code')->limit(5)->pluck('invoices.code')->all();
    }

    /**
     * Ada aset yang sudah diajukan (bukan draft, ditolak, atau batal) dari baris receipt dokumen ini, di cabang mana pun.
     */
    public function hasActiveFixedAsset(PurchaseReceipt $receipt): bool {
        return $this->receiptAssets($receipt)->alive()
            ->whereJsonDoesntContain('status', FormStatus::DRAFT->value)
            ->lockForUpdate()
            ->exists();
    }

    /**
     * @return Builder<Asset>
     */
    private function receiptAssets(PurchaseReceipt $receipt): Builder {
        return Asset::withoutGlobalScope('branch')
            ->whereIn('purchase_receipt_item_id', DB::table('purchase_receipt_items')->where('purchase_receipt_id', $receipt->getKey())->select('id'));
    }

    /**
     * Balik efek dokumen yang sudah disetujui. Dipanggil di dalam transaksi pembatalan, sebelum status `canceled` disimpan.
     * Dokumen yang belum disetujui atau sudah dibatalkan tidak diubah.
     *
     * @throws ValidationException kunci galat `status` (faktur/retur aktif, barang terpakai, periode hard closed)
     */
    public function reverseEffects(PurchaseReceipt $receipt): void {
        $current = DB::table('purchase_receipts')->where('id', $receipt->getKey())->lockForUpdate()->first(['status', 'return_against_id']);
        if ($current === null) {
            return;
        }

        $status   = \is_string($current->status) ? (array) json_decode($current->status, true) : [];
        $isReturn = $current->return_against_id !== null;
        $approved = \in_array($isReturn ? FormStatus::RETURNED->value : FormStatus::RECEIVED->value, $status, true);
        if (! $approved || \in_array(FormStatus::CANCELED->value, $status, true)) {
            return;
        }

        SourceDocumentGuard::lockOrders('purchase_orders', [$receipt->purchase_order_id]);

        app(JournalVoidGuard::class)->assertDocumentMayBeCanceled(app(FiscalPeriodService::class)->bookingDate($receipt->date ?? now()));

        $items         = $receipt->items()->with('item.defaultUom')->reorder('id')->get();
        $purchaseOrder = $receipt->purchaseOrder;
        $stocks        = null;

        // Urutan kunci sama dengan persetujuan dan faktur: header PO, baris PO (urut id), baru stok.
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
        // Baris penerimaan sesudah baris PO dan sebelum aset, sama dengan penilaian aset.
        PurchaseReceiptItem::query()->whereKey($items->modelKeys())->orderBy('id')->lockForUpdate()->get(['id']);

        if (! $isReturn) {
            // Kunci stok dulu, baru periksa faktur: persetujuan faktur menilai queue di bawah kunci stok yang sama.
            $stocks = $this->lockStocks($items);
            if (($returns = $this->activeReturns($receipt)) !== []) {
                throw ValidationException::withMessages(['status' => __('purchase/purchaseReceipt.validation.cancel_blocked_by_return', ['returns' => implode(', ', $returns)])]);
            }
            if (($invoices = $this->activeInvoices($receipt)) !== []) {
                throw ValidationException::withMessages(['status' => __('purchase/purchaseReceipt.validation.cancel_blocked_by_invoice', ['invoices' => implode(', ', $invoices)])]);
            }
            if ($this->hasActiveFixedAsset($receipt)) {
                throw ValidationException::withMessages(['status' => __('purchase/purchaseReceipt.validation.cancel_blocked_by_fixed_asset')]);
            }
        }

        if (! $isReturn) {
            $this->receiptAssets($receipt)->alive()->orderBy('id')->lockForUpdate()->get()
                ->each(fn (Asset $asset) => $asset->update(['status' => [FormStatus::CANCELED]]));

            // Hapus lewat kunci primer dan hanya bila ada: DELETE kosong mengunci celah indeks.
            $allocationIds = DB::table('asset_purchase_allocations')->whereIn('purchase_receipt_item_id', $items->pluck('id'))->pluck('id');
            if ($allocationIds->isNotEmpty()) {
                DB::table('asset_purchase_allocations')->whereIn('id', $allocationIds)->delete();
            }
        }

        $isReturn ? $this->reverseReturn($receipt, $items, $purchaseOrder) : $this->reverseReceipt($receipt, $items, $purchaseOrder, $stocks);

        if ($purchaseOrder !== null) {
            event(new PurchaseOrderReceiveStatusRecalculationRequested($purchaseOrder));
            event(new PurchaseRequestReceiveStatusRecalculationRequested($purchaseOrder));
        }
    }

    /**
     * @param  Collection<int, PurchaseReceiptItem>  $items
     */
    private function reverseReceipt(PurchaseReceipt $receipt, Collection $items, ?PurchaseOrder $purchaseOrder, Collection $stocks): void {
        // Pemeriksaan dulu di memori: tiap layer receipt masih utuh di queue dan stok tidak menjadi minus.
        // Baris non-stok (aset tetap, jasa) tidak punya efek stok, kecuali penerimaan lama yang terlanjur dicatat di kartu stok.
        $ledgerItemIds = $receipt->stockLedgerItemIds();
        $isNonStock    = fn (PurchaseReceiptItem $item): bool => $item->item?->is_stock_item === false && ! \in_array($item->item_id, $ledgerItemIds, true);

        $state  = [];
        $errors = [];
        foreach ($items as $item) {
            if ($isNonStock($item)) {
                continue;
            }

            $stock = $stocks->get("{$item->item_id}-{$item->target_warehouse_id}");
            if (! $stock) {
                $errors[] = __('purchase/purchaseReceipt.validation.cancel_stock_used');

                continue;
            }

            $quantity = (float) $item->quantity * (float) ($item->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1);
            $state[$stock->id] ??= ['stock' => $stock, 'quantity' => (float) $stock->quantity, 'queue' => (array) ($stock->stock_queue ?? [])];

            $present = 0.0;
            $queue   = [];
            foreach ($state[$stock->id]['queue'] as $layer) {
                if (($layer['receipt_item_id'] ?? null) === $item->id) {
                    $present += (float) $layer['quantity'];

                    continue;
                }
                $queue[] = $layer;
            }

            $state[$stock->id]['queue'] = $queue;
            $before                     = (float) $state[$stock->id]['quantity'];
            $state[$stock->id]['quantity'] -= $quantity;
            $after = (float) $state[$stock->id]['quantity'];
            // Reservasi pesanan penjualan dan unit tersewa ikut dihitung: pembatalan tidak boleh membuat stok yang
            // tersedia menjadi kurang dari yang sudah dijanjikan.
            $committed = (float) $stock->reserved_quantity + (float) $stock->rented_quantity;
            if ($present + self::EPSILON < $quantity || $after < -self::EPSILON) {
                $errors[] = __('purchase/purchaseReceipt.validation.cancel_stock_used');
            } elseif ($after + self::EPSILON < $committed && $before + self::EPSILON >= $committed) {
                $errors[] = __('purchase/purchaseReceipt.validation.cancel_stock_reserved');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['status' => array_values(array_unique($errors))]);
        }

        $restoreIncomings = $this->poIsActive($purchaseOrder);
        foreach ($state as $entry) {
            /** @var Stock $stock */
            $stock = $entry['stock'];
            $stock->fill(['quantity' => max(0.0, $entry['quantity']), 'stock_queue' => array_values($entry['queue'])]);
            $stock->save();
        }

        foreach ($items as $item) {
            $stock    = $isNonStock($item) ? null : $stocks->get("{$item->item_id}-{$item->target_warehouse_id}")->refresh();
            $quantity = (float) $item->quantity * (float) ($item->conversion_factor ?: 1) / (float) (($stock ?? $item->item?->defaultUom)?->conversion_factor ?: 1);

            if ($item->purchase_order_item_id) {
                $poItem        = PurchaseOrderItem::query()->whereKey($item->purchase_order_item_id)->lockForUpdate()->first();
                $orderQuantity = $quantity * (float) (($stock ?? $item->item?->defaultUom)?->conversion_factor ?: 1) / (float) ($poItem?->conversion_factor ?: 1);
                $poItem?->update(['received_quantity' => DerivedQuantity::normalize($poItem->received_quantity - $orderQuantity, (float) $poItem->quantity)]);
                if ($restoreIncomings && $poItem && $stock) {
                    // Persis yang dilepas saat approve (null = dokumen lama), dibatasi sisa pesanan sesudah pembatalan.
                    $this->restoreIncoming($poItem, $item->incoming_released === null ? null : (float) $item->incoming_released, $purchaseOrder, $orderQuantity);
                }

                continue;
            }

            if ($item->replaces_purchase_order_item_id) {
                $replaced = PurchaseOrderItem::query()->whereKey($item->replaces_purchase_order_item_id)->lockForUpdate()->first();
                $back     = (float) $item->replaced_quantity;
                if ($replaced && $back > 0) {
                    $replaced->update(['received_quantity' => DerivedQuantity::normalize((float) $replaced->received_quantity - $back, (float) $replaced->quantity)]);
                    if ($restoreIncomings) {
                        $this->restoreIncoming($replaced, $item->incoming_released === null ? null : (float) $item->incoming_released, $purchaseOrder, $back);
                    }
                }
            }
        }
    }

    /**
     * Pulihkan reservasi `incomings` PO Item sebesar `$released` (satuan dasar stok; null = konversi dari `$orderQuantity`
     * satuan PO Item), dibatasi sisa pesanan (kuantitas dikurangi diterima) sesudah pembatalan.
     */
    private function restoreIncoming(PurchaseOrderItem $poItem, ?float $released, PurchaseOrder $purchaseOrder, float $orderQuantity = 0.0): void {
        $stock = Stock::query()
            ->where('item_variant_id', $poItem->item_id)
            ->where('warehouse_id', $poItem->target_warehouse_id)
            ->lockForUpdate()
            ->first();
        if (! $stock) {
            return;
        }

        $factor = (float) ($poItem->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1);
        $released ??= $orderQuantity * $factor;
        $remaining = max(0.0, (float) $poItem->quantity - (float) $poItem->received_quantity) * $factor;
        $restore   = min($released, $remaining);
        if ($restore > 0) {
            $stock->updateDetails('increment', 'incomings', $purchaseOrder->code, $restore);
        }
    }

    /**
     * @param  Collection<int, PurchaseReceiptItem>  $items
     */
    private function reverseReturn(PurchaseReceipt $receipt, Collection $items, ?PurchaseOrder $purchaseOrder): void {
        $applications = $this->applications->activeFor($receipt);
        if ($items->isNotEmpty() && $applications->isEmpty()) {
            throw ValidationException::withMessages(['status' => __('purchase/purchaseReceipt.validation.cancel_return_trace_missing')]);
        }

        $restoreIncomings = $this->poIsActive($purchaseOrder);
        $stocks           = $this->lockStocks($items)->keyBy('id');

        $state = [];
        foreach ($applications as $application) {
            $stock = $application->stock_id === null ? null : $stocks->get($application->stock_id);
            if (! $stock) {
                continue;
            }

            $state[$stock->id] ??= ['stock' => $stock, 'quantity' => (float) $stock->quantity, 'queue' => (array) ($stock->stock_queue ?? [])];
            $state[$stock->id]['quantity'] += (float) $application->stock_quantity;
            $state[$stock->id]['queue'] = StockQueue::returnTo($state[$stock->id]['queue'], $application->layers);
        }

        foreach ($state as $entry) {
            /** @var Stock $stock */
            $stock = $entry['stock'];
            $stock->fill(['quantity' => $entry['quantity'], 'stock_queue' => array_values($entry['queue'])]);
            $stock->save();
        }

        foreach ($applications as $application) {
            if ($application->origin_item_id !== null && (float) $application->origin_quantity > 0) {
                $origin = PurchaseReceiptItem::query()->whereKey($application->origin_item_id)->lockForUpdate()->first();
                $origin?->update(['returned_quantity' => DerivedQuantity::normalize((float) $origin->returned_quantity - (float) $application->origin_quantity, (float) $origin->quantity)]);
            }

            $poItemId = $application->effects['po_item_id'] ?? null;
            if ($poItemId !== null && (float) $application->source_quantity > 0) {
                $poItem = PurchaseOrderItem::query()->whereKey($poItemId)->lockForUpdate()->first();
                $poItem?->update(['received_quantity' => DerivedQuantity::normalize((float) $poItem->received_quantity + (float) $application->source_quantity, (float) $poItem->quantity)]);
                if ($restoreIncomings && $poItem) {
                    $this->adjustIncoming($poItem, (float) $application->source_quantity, 'decrement', $purchaseOrder);
                }
            }

            $substitution = $application->effects['substitution'] ?? null;
            if (\is_array($substitution) && isset($substitution['item_id'])) {
                $replaced = PurchaseOrderItem::query()->whereKey($substitution['item_id'])->lockForUpdate()->first();
                if ($replaced) {
                    $replaced->update(['received_quantity' => DerivedQuantity::normalize((float) $replaced->received_quantity + (float) ($substitution['received_applied'] ?? 0), (float) $replaced->quantity)]);
                    if ($restoreIncomings) {
                        $this->adjustIncoming($replaced, (float) ($substitution['quantity'] ?? 0), 'decrement', $purchaseOrder);
                    }
                }
            }
        }

        $this->applications->markReversed($receipt);
        $this->restoreAssets($applications);
    }

    /**
     * Unit bersih diterima naik lagi: aset draft mengikutinya (spec asset-cancel-and-purchase-return 2.4).
     *
     * @param  Collection<int, object>  $applications
     */
    private function restoreAssets(Collection $applications): void {
        foreach ($applications->whereNotNull('origin_item_id')->sortBy('origin_item_id')->groupBy('origin_item_id') as $originId => $rows) {
            $origin = PurchaseReceiptItem::query()->with('item.item')->lockForUpdate()->find($originId);
            if ($origin === null || ! $origin->item?->item?->is_fixed_asset && ! Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $originId)->lockForUpdate()->exists()) {
                continue;
            }
            $reduced = [];
            foreach ($rows as $row) {
                $reduced += $row->effects['assets'] ?? [];
            }
            app(AssetPurchaseReturn::class)->restore($origin, $reduced, (float) $rows->sum('origin_quantity'));
            RecalculateAssetPurchaseValuationJob::dispatch(receiptItemId: (string) $originId)->afterCommit();
        }
    }

    /**
     * Kunci baris stok yang disentuh dokumen (urut id), key = "{item}-{gudang}".
     *
     * @param  Collection<int, PurchaseReceiptItem>  $items
     * @return Collection<string, Stock>
     */
    private function lockStocks(Collection $items): Collection {
        if ($items->isEmpty()) {
            return collect();
        }

        return Stock::query()
            ->whereIn('item_variant_id', $items->pluck('item_id')->unique()->values())
            ->whereIn('warehouse_id', $items->pluck('target_warehouse_id')->unique()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Stock $stock): string => "{$stock->item_variant_id}-{$stock->warehouse_id}");
    }

    /** Reservasi `incomings` dipulihkan hanya bila PO-nya masih berlaku: pembatalan dan Tandai Selesai sudah melepasnya. */
    private function poIsActive(?PurchaseOrder $purchaseOrder): bool {
        $status = (array) ($purchaseOrder?->status ?? []);

        return $purchaseOrder !== null && ! \in_array(FormStatus::CANCELED, $status, true) && ! \in_array(FormStatus::COMPLETED, $status, true);
    }

    /**
     * Ubah reservasi `incomings` stok milik PO Item (kuantitas dalam satuan PO Item, dikonversi ke satuan dasar stok seperti
     * saat PO di-approve), sama dengan `PurchaseReceiptService::adjustIncoming`.
     */
    private function adjustIncoming(PurchaseOrderItem $poItem, float $quantity, string $operator, PurchaseOrder $purchaseOrder): void {
        $stock = Stock::query()
            ->where('item_variant_id', $poItem->item_id)
            ->where('warehouse_id', $poItem->target_warehouse_id)
            ->lockForUpdate()
            ->first();
        if (! $stock) {
            return;
        }

        $base = $quantity * ($poItem->conversion_factor ?: 1) / ($stock->conversion_factor ?: 1);
        $stock->updateDetails($operator, 'incomings', $purchaseOrder->code, $base);
    }

    /** Status aktif = bukan draft, ditolak, atau dibatalkan. */
    private function excludeInactiveStatuses(mixed $query, string $column): void {
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain($column, $inactive->value);
        }
    }
}
