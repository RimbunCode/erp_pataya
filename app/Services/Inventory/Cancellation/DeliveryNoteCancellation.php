<?php

namespace App\Services\Inventory\Cancellation;

use App\Enums\FormStatus;
use App\Events\Sales\Order\DocumentDeliveryStatusRecalculationRequested;
use App\Models\Asset\AssetService;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\Core\DerivedQuantity;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalVoidGuard;
use App\Services\Finances\PriceCorrections;
use App\Services\Inventory\DeliveryNoteService;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Inventory\Returns\StockReturnApplications;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pembatalan Delivery Note yang sudah disetujui membalik seluruh efeknya (keputusan pemilik produk 13 Desember 2026):
 * stok (`stocks.quantity` dan `stock_queue`/layer FIFO), reservasi stok pesanan, `delivered_quantity` baris Sales/Internal
 * Order beserta status pesanannya, dan, untuk dokumen retur, `returned_quantity` baris asal. Jurnal GL (voided) dan
 * Stock Ledger Entry dibereskan hook `Submitable` saat status menjadi `canceled`.
 *
 * Penolakan, semuanya sebelum penulisan apa pun dan di bawah kunci baris Delivery Note:
 * - Delivery Note maju: masih ada Sales Invoice aktif yang menagih baris pesanannya, atau masih ada retur aktif atas dokumen ini;
 * - Delivery Note retur: barang yang diretur sudah terpakai (stok tidak cukup atau layernya sudah diambil pengiriman lain);
 * - tanggal pembukuan dokumen ditolak `JournalVoidGuard` (periode hard closed, tahun fiskal ditutup, atau tanggal kunci pajak).
 *
 * Dokumen yang belum pernah disetujui (draft, menunggu approval, ditolak) tidak punya efek stok, sehingga hanya statusnya yang
 * berubah. Pembalikan retur memakai jejak penerapan (`StockReturnApplications`); pembalikan pengiriman maju memakai
 * `valuation_rates` baris (layer yang diambil saat approve).
 *
 * Keputusan pemilik produk 13 Desember 2026: dokumen yang memuat baris sewa aset (pengiriman atau retur sewa), atau retur yang
 * memuat baris aset/jasa AssetService, DITOLAK dibatalkan (efek aset tidak dibalik di sini); penjualan aset dibalik
 * `DeliveryNoteService::reverseAssetSales`. Pemeriksaan "faktur aktif" memakai baris Sales Order yang sama dengan baris dokumen
 * (SI yang menagih baris itu lewat Delivery Note lain ikut memblokir: batas yang diketahui). Pengiriman dari Internal Order atau
 * baris bebas tidak dapat dikaitkan ke Sales Invoice sehingga tidak ada pemeriksaan faktur untuknya.
 */
final class DeliveryNoteCancellation {
    public function __construct(private readonly StockReturnApplications $applications) {}

    /**
     * Nomor Sales Invoice aktif (bukan draft/ditolak/dibatalkan, bukan retur) yang menagih salah satu baris Sales Order
     * dokumen ini.
     *
     * @return list<string>
     */
    public function activeInvoices(DeliveryNote $deliveryNote): array {
        if ($deliveryNote->return_against_id !== null || $deliveryNote->referenceable_type !== SalesOrder::class) {
            return [];
        }

        $orderItemIds = DB::table('delivery_note_items')
            ->where('delivery_note_id', $deliveryNote->getKey())
            ->whereNull('deleted_at')
            ->where('referenceable_type', SalesOrderItem::class)
            ->whereNotNull('referenceable_id')
            ->pluck('referenceable_id')
            ->unique()
            ->all();
        if ($orderItemIds === []) {
            return [];
        }

        return DB::table('sales_invoice_items as items')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
            ->whereIn('items.sales_order_item_id', $orderItemIds)
            ->whereNull('items.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->whereNull('invoices.canceled_at')
            ->whereNull('invoices.return_against_id')
            ->where(fn ($query) => $this->excludeInactiveStatuses($query, 'invoices.status'))
            ->distinct()->orderBy('invoices.code')->limit(5)->pluck('invoices.code')->all();
    }

    /**
     * Nomor retur aktif (bukan draft/ditolak/dibatalkan) atas dokumen ini.
     *
     * @return list<string>
     */
    public function activeReturns(DeliveryNote $deliveryNote): array {
        return DB::table('delivery_notes')
            ->where('return_against_id', $deliveryNote->getKey())
            ->whereNull('deleted_at')
            ->whereNull('canceled_at')
            ->where(fn ($query) => $this->excludeInactiveStatuses($query, 'status'))
            ->orderBy('code')->limit(5)->pluck('code')->all();
    }

    /**
     * Balik efek dokumen yang sudah disetujui. Dipanggil di dalam transaksi pembatalan, sebelum status `canceled` disimpan.
     * Dokumen yang belum disetujui atau sudah dibatalkan tidak diubah.
     *
     * @throws ValidationException kunci galat `status` (faktur/retur aktif, barang retur terpakai, periode hard closed)
     */
    public function reverseEffects(DeliveryNote $deliveryNote): void {
        $current = DB::table('delivery_notes')->where('id', $deliveryNote->getKey())->lockForUpdate()->first(['status', 'return_against_id']);
        if ($current === null) {
            return;
        }

        $status   = \is_string($current->status) ? (array) json_decode($current->status, true) : [];
        $isReturn = $current->return_against_id !== null;
        $approved = \in_array($isReturn ? FormStatus::RETURNED->value : FormStatus::DELIVERED->value, $status, true);
        if (! $approved || \in_array(FormStatus::CANCELED->value, $status, true)) {
            return;
        }

        SourceDocumentGuard::lockOrders($deliveryNote->referenceable_type === SalesOrder::class ? 'sales_orders' : 'internal_orders', [$deliveryNote->referenceable_id]);

        app(JournalVoidGuard::class)->assertDocumentMayBeCanceled(app(FiscalPeriodService::class)->bookingDate($deliveryNote->delivery_date ?? now()));

        if (! $isReturn) {
            if (($returns = $this->activeReturns($deliveryNote)) !== []) {
                throw ValidationException::withMessages(['status' => __('inventory/deliveryNote.cancel_blocked_by_return', ['returns' => implode(', ', $returns)])]);
            }
            if (($invoices = $this->activeInvoices($deliveryNote)) !== []) {
                throw ValidationException::withMessages(['status' => __('inventory/deliveryNote.cancel_blocked_by_invoice', ['invoices' => implode(', ', $invoices)])]);
            }
        }

        $items = $deliveryNote->items()
            ->with(['item', 'referenceable'])
            ->reorder('id')
            ->get();
        $header = $deliveryNote->referenceable;

        $this->assertNoAssetEffects($items, $isReturn);

        $isReturn ? $this->reverseReturn($deliveryNote, $items, $header) : $this->reverseDelivery($deliveryNote, $items, $header);

        if ($header !== null) {
            event(new DocumentDeliveryStatusRecalculationRequested($header));
        }
    }

    /**
     * @param  Collection<int, DeliveryNoteItem>  $items
     */
    private function reverseDelivery(DeliveryNote $deliveryNote, Collection $items, ?Model $header): void {
        $this->lockSources($items);
        $stocks      = $this->lockStocks($items);
        $reservation = $this->shouldRestoreReservation($header);
        $prices      = app(PriceCorrections::class);
        $corrections = [];
        $issuedRowId = (string) StockLedgerEntry::query()->where('referenceable_type', DeliveryNote::class)->where('referenceable_id', $deliveryNote->getKey())->min('id');

        foreach ($items as $item) {
            if ($item->asset_id) {
                // Penjualan aset: `sold_quantity` dibalik `reverseAssetSales`; baris sewa sudah ditolak `assertNoAssetEffects`.
                $this->adjustSource($item, -$item->quantityInSourceUnit($item->referenceable));

                continue;
            }

            $source = $this->adjustSource($item, -$item->quantityInSourceUnit($item->referenceable));
            if (! $this->movesStock($item)) {
                continue;
            }

            /** @var Stock|null $stock */
            $stock = $stocks->get("{$item->item_id}-{$item->source_warehouse_id}");
            if (! $stock) {
                continue;
            }

            $quantity            = (float) $item->quantity * (float) ($item->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1);
            [$layers, $repriced] = $prices->repriceIssued(array_values((array) ($item->valuation_rates ?? [])), $stock->warehouse_id, $issuedRowId);
            $corrections         = [...$corrections, ...$repriced];
            $stock->fill([
                'quantity'    => $stock->quantity + $quantity,
                'stock_queue' => StockQueue::restore((array) ($stock->stock_queue ?? []), $layers, (float) ($stock->rented_quantity ?? 0)),
            ]);
            $restore = 0.0;
            if ($reservation && $source !== null) {
                // Persis jumlah reservasi yang dilepas saat approve (null = dokumen lama: seluruh kuantitas), dibatasi sisa
                // pesanan sesudah pembatalan ini supaya reservasi tidak melebihi yang masih harus dikirim.
                $released  = $item->reservation_released === null ? $quantity : (float) $item->reservation_released;
                $remaining = max(0.0, (float) $source->quantity - (float) $source->delivered_quantity) * (float) ($source->conversion_factor ?: 1) / (float) ($stock->conversion_factor ?: 1);
                $restore   = min($released, $remaining);
            }
            if ($restore > 0) {
                $stock->updateDetails('increment', 'reservations', $header->code, $restore);
            } else {
                $stock->save();
            }
        }

        $prices->reverseIssued($corrections, (string) $deliveryNote->getKey());
    }

    /**
     * @param  Collection<int, DeliveryNoteItem>  $items
     */
    private function reverseReturn(DeliveryNote $deliveryNote, Collection $items, ?Model $header): void {
        $applications = $this->applications->activeFor($deliveryNote);
        $tracked      = $items->filter(fn (DeliveryNoteItem $item): bool => ! $item->asset_id && ! $this->isAssetServiceLine($item));
        if ($tracked->isNotEmpty() && $applications->isEmpty()) {
            throw ValidationException::withMessages(['status' => __('inventory/deliveryNote.cancel_return_trace_missing')]);
        }

        $this->lockSources($items, $applications);
        $stocks      = $this->lockStocks($items);
        $reservation = $this->shouldRestoreReservation($header);
        $byLine      = $items->keyBy('id');

        // Pemeriksaan dulu di memori (stok dan layer retur masih ada), baru penulisan.
        $state       = [];
        $releases    = [];
        $errors      = [];
        $prices      = app(PriceCorrections::class);
        $corrections = [];
        $returnRowId = (string) StockLedgerEntry::query()->where('referenceable_type', DeliveryNote::class)->where('referenceable_id', $deliveryNote->getKey())->min('id');
        foreach ($applications as $application) {
            if ($application->stock_id === null) {
                continue;
            }

            $stock = $stocks->first(fn (Stock $candidate): bool => $candidate->id === $application->stock_id);
            if (! $stock) {
                $errors[] = __('inventory/deliveryNote.cancel_return_stock_used');

                continue;
            }

            $state[$stock->id] ??= ['stock' => $stock, 'quantity' => (float) $stock->quantity, 'queue' => (array) ($stock->stock_queue ?? [])];
            $layers = array_map(static function (array $layer): array {
                unset($layer['origin_index']);

                return $layer;
            }, $application->layers);
            // Faktur yang menilai layer ini batal sesudah retur disetujui: antrean kini memegang harga koreksinya.
            [$layers, $repriced] = $prices->repriceIssued($layers, $stock->warehouse_id, $returnRowId, asQueued: true);
            $corrections         = [...$corrections, ...$repriced];

            // Hanya layer asal yang sama (SLE dan baris receipt, tanpa melihat rate/penanda nilai) yang dihitung ada.
            $identity  = static fn (array $layer): string => ($layer['sle_id'] ?? '') . '|' . ($layer['receipt_item_id'] ?? '');
            $wanted    = array_map($identity, $layers);
            $available = array_sum(array_map(
                static fn (array $layer): float => (float) $layer['quantity'],
                array_filter($state[$stock->id]['queue'], static fn (array $candidate): bool => \in_array($identity($candidate), $wanted, true)),
            ));
            [$queue, $short] = StockQueue::remove($state[$stock->id]['queue'], $layers);
            $state[$stock->id]['quantity'] -= (float) $application->stock_quantity;
            $state[$stock->id]['queue'] = $queue;
            if ($short > 0.000001 && $available + 0.000001 >= array_sum(array_column($layers, 'quantity'))) {
                // Stok masih ada, tetapi layer retur sudah berubah (mis. dinilai Purchase Invoice): bukan barang terpakai.
                $errors[] = __('inventory/deliveryNote.cancel_return_layer_changed');
            } elseif ($short > 0.000001 || $state[$stock->id]['quantity'] < -0.000001) {
                $errors[] = __('inventory/deliveryNote.cancel_return_stock_used');
            }
            $line = $byLine->get($application->return_item_id);
            if ($reservation && (float) $application->source_quantity > 0 && filled($line?->referenceable_id)) {
                // Di gudang baris pesanan; dokumen lama (nilai kosong) memulihkannya di gudang retur. Batasnya kuantitas yang
                // diretur, bukan catatan di barisnya: retur lain sesudahnya bisa mencadangkan bagian yang tidak tercatat di sini.
                $warehouseId    = $line->reservation_released === null ? $stock->warehouse_id : ($line->referenceable?->source_warehouse_id ?: $line->source_warehouse_id);
                $key            = "{$line->item_id}-{$warehouseId}";
                $factor         = (float) ($stock->conversion_factor ?: 1) / (float) ($stocks->get($key)?->conversion_factor ?: 1);
                $releases[$key] = ($releases[$key] ?? 0.0) + (float) $application->stock_quantity * $factor;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['status' => array_values(array_unique($errors))]);
        }

        foreach ($state as $entry) {
            /** @var Stock $stock */
            $stock = $entry['stock'];
            $stock->fill(['quantity' => max(0.0, $entry['quantity']), 'stock_queue' => $entry['queue']]);
            $stock->save();
        }
        foreach ($applications as $application) {
            if ($application->origin_item_id !== null && (float) $application->origin_quantity > 0) {
                $origin = DeliveryNoteItem::query()->whereKey($application->origin_item_id)->lockForUpdate()->first();
                $origin?->update(['returned_quantity' => DerivedQuantity::normalize((float) $origin->returned_quantity - (float) $application->origin_quantity, (float) $origin->quantity)]);
            }

            $line = $byLine->get($application->return_item_id);
            if ($line !== null && (float) $application->source_quantity > 0) {
                $this->adjustSource($line, (float) $application->source_quantity);
            }
        }

        // Sesudah kuantitas terkirim naik lagi: yang dilepas hanya kelebihan atas sisa kirim, supaya reservasi baris pesanan
        // lain untuk barang dan gudang yang sama tidak ikut lepas.
        foreach ($releases as $key => $released) {
            if (! $stock = $stocks->get($key)) {
                continue;
            }
            $held     = (float) (((array) ($stock->details['reservations'] ?? []))[$header->code] ?? 0);
            $released = min($released, round($held - DeliveryNoteService::undelivered($header, $stock), 6));
            if ($released > 0) {
                $stock->updateDetails('decrement', 'reservations', $header->code, $released);
            }
        }

        $prices->reissue($corrections, (string) $deliveryNote->getKey());
        $this->applications->markReversed($deliveryNote);
    }

    /**
     * Kunci baris stok yang disentuh dokumen (urut id), key = "{item}-{gudang}".
     *
     * @param  Collection<int, DeliveryNoteItem>  $items
     * @return Collection<string, Stock>
     */
    private function lockStocks(Collection $items): Collection {
        $lines = $items->filter(fn (DeliveryNoteItem $item): bool => $this->movesStock($item));
        if ($lines->isEmpty()) {
            return collect();
        }

        return Stock::query()
            ->whereIn('item_variant_id', $lines->pluck('item_id')->unique()->values())
            ->whereIn('warehouse_id', $lines->pluck('source_warehouse_id')->merge($lines->pluck('referenceable.source_warehouse_id'))->filter()->unique()->values())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Stock $stock): string => "{$stock->item_variant_id}-{$stock->warehouse_id}");
    }

    /**
     * Kunci baris sumber (Sales/Internal Order Item) dan baris asal retur sebelum baris stok, urutan yang sama dengan approve
     * (baris sumber lalu stok), supaya pembatalan dan approve yang bersamaan tidak saling menunggu.
     *
     * @param  Collection<int, DeliveryNoteItem>  $items
     * @param  Collection<int, object>|null  $applications
     */
    private function lockSources(Collection $items, ?Collection $applications = null): void {
        foreach ($items->filter(fn (DeliveryNoteItem $item): bool => filled($item->referenceable_id) && $item->referenceable)->sortBy('referenceable_id') as $item) {
            $item->referenceable::query()->whereKey($item->referenceable_id)->lockForUpdate()->first();
        }
        $originIds = $applications?->pluck('origin_item_id')->filter()->unique()->sort()->values()->all() ?? [];
        if ($originIds !== []) {
            DeliveryNoteItem::query()->whereIn('id', $originIds)->orderBy('id')->lockForUpdate()->get();
        }
    }

    /** Ubah `delivered_quantity` baris sumber (SO/IO) sebesar `$delta`, di bawah kunci barisnya, tidak kurang dari nol. */
    private function adjustSource(DeliveryNoteItem $item, float $delta): ?Model {
        if (blank($item->referenceable_id) || ! $item->referenceable) {
            return null;
        }

        $source = $item->referenceable::query()->whereKey($item->referenceable_id)->lockForUpdate()->first();
        $source?->update(['delivered_quantity' => DerivedQuantity::normalize((float) $source->delivered_quantity + $delta, (float) $source->quantity)]);

        return $source;
    }

    /**
     * Keputusan pemilik produk 13 Desember 2026: pembatalan ditolak bila dokumen memuat efek aset yang tidak dibalik service
     * ini: baris sewa aset (pengiriman maupun retur sewa) dan, pada dokumen retur, baris aset atau jasa AssetService.
     *
     * @param  Collection<int, DeliveryNoteItem>  $items
     */
    private function assertNoAssetEffects(Collection $items, bool $isReturn): void {
        foreach ($items as $item) {
            if (($item->asset_id && ($isReturn || $this->isRentalLine($item))) || ($isReturn && $this->isAssetServiceLine($item))) {
                throw ValidationException::withMessages(['status' => __('inventory/deliveryNote.cancel_blocked_by_asset_rental')]);
            }
        }
    }

    /** Reservasi stok dipulihkan hanya bila pesanannya masih berlaku: pembatalan pesanan sudah melepas reservasinya. */
    private function shouldRestoreReservation(?Model $header): bool {
        // Pesanan batal atau Selesai sudah melepas reservasinya.
        $status = (array) ($header?->status ?? []);

        return $header !== null && ! \in_array(FormStatus::CANCELED, $status, true) && ! \in_array(FormStatus::COMPLETED, $status, true);
    }

    private function movesStock(DeliveryNoteItem $item): bool {
        return ! $item->asset_id
            && ! $this->isAssetServiceLine($item)
            && (bool) $item->item?->is_stock_item
            && filled($item->source_warehouse_id);
    }

    private function isAssetServiceLine(DeliveryNoteItem $item): bool {
        return ($item->referenceable instanceof SalesOrderItem || $item->referenceable instanceof InternalOrderItem)
            && $item->referenceable->referenceable_type === AssetService::class;
    }

    private function isRentalLine(DeliveryNoteItem $item): bool {
        return $item->referenceable instanceof SalesOrderItem && (bool) ($item->referenceable->salesOrder?->is_rent ?? false);
    }

    /** Status aktif = bukan draft, ditolak, atau dibatalkan. */
    private function excludeInactiveStatuses(mixed $query, string $column): void {
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain($column, $inactive->value);
        }
    }
}
