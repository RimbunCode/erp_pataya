<?php

namespace App\Listeners\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Asset\AssetService;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Accounting\PurchaseItemAcquisitionCost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CreateAssetFromPurchase implements ShouldQueue {
    public function __construct(private AssetService $assetService) {}

    public function handle(FixedAssetItemApproved $event): void {
        $isReceipt = $event->sourceDocument instanceof PurchaseReceipt;

        if ($isReceipt) {
            $this->createFromReceipt($event->sourceItem, $event->item);

            return;
        }

        // Satu transaksi: gagal di tengah tidak boleh meninggalkan sebagian pecahan bernilai, lalu retry memberi sisanya nilai penuh.
        DB::transaction(function () use ($event): void {
            $existing = $this->findAssetFromRelatedReceipt($event->sourceItem);
            if ($existing) {
                $this->syncFromInvoice($existing, $event->sourceItem);

                return;
            }

            $this->createFromInvoice($event->sourceItem, $event->item);
        });
    }

    private function createFromReceipt(PurchaseReceiptItem $receiptItem, Item $item): void {
        DB::transaction(function () use ($receiptItem, $item): void {
            // Baris receipt dikunci: pembatalan receipt mengunci baris yang sama, jadi receipt yang dibatalkan sebelum job
            // berjalan tidak menghasilkan aset hantu.
            $status = DB::table('purchase_receipts')->where('id', $receiptItem->purchase_receipt_id)->lockForUpdate()->value('status');
            if (\is_string($status) && \in_array(FormStatus::CANCELED->value, (array) json_decode($status, true), true)) {
                return;
            }

            $this->createAssetFromReceipt($receiptItem, $item);
        });
    }

    private function createAssetFromReceipt(PurchaseReceiptItem $receiptItem, Item $item): void {
        // Guard idempoten: cek apakah Asset untuk receipt item ini sudah ada
        if (Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $receiptItem->id)->exists()) {
            return;
        }

        $receipt = $receiptItem->purchaseReceipt;
        $poItem  = $receiptItem->purchaseOrderItem;
        $rate    = (float) ($poItem?->rate ?? 0);
        $amount  = $rate * $receiptItem->quantity;
        // Taksiran sebelum faktur: PO valas dikonversi ke mata uang dasar dengan kurs PO (keputusan 13 Desember 2026).
        $poFx   = $poItem?->purchaseOrder === null ? null : DocumentFxScaler::fromDocument($poItem->purchaseOrder);
        $amount = $poFx === null ? $amount : $poFx->base($amount);

        $this->assetService->create([
            'asset_name'        => $item->name,
            'asset_category_id' => $item->asset_category_id,
            'asset_location_id' => null,
            'item_id'           => $item->id,
            'asset_quantity'    => max(1, (int) $receiptItem->quantity),
            // Asset ala jalur otomatis merepresentasikan batch yang belum
            // dipisah (bisa di-split manual belakangan via AssetService::split()) --
            // selalu boleh multi-quantity, spec asset-category-simplification
            // (Requirement 2) tidak bermaksud membatasi jalur ini.
            'allow_bulk_quantity'      => true,
            'purchase_date'            => $receipt?->received_date,
            'net_purchase_amount'      => $amount,
            'gross_purchase_amount'    => $amount,
            'purchase_receipt_id'      => $receiptItem->purchase_receipt_id,
            'purchase_receipt_item_id' => $receiptItem->id,
        ]);
    }

    private function createFromInvoice(PurchaseInvoiceItem $invoiceItem, Item $item): void {
        if (Asset::withoutGlobalScope('branch')->where('purchase_invoice_item_id', $invoiceItem->id)->exists()) {
            return;
        }

        $invoice = $invoiceItem->purchaseInvoice;

        $this->assetService->create([
            'asset_name'               => $item->name,
            'asset_category_id'        => $item->asset_category_id,
            'asset_location_id'        => null,
            'item_id'                  => $item->id,
            'asset_quantity'           => max(1, (int) $invoiceItem->quantity),
            'allow_bulk_quantity'      => true,
            'purchase_date'            => $invoice?->posting_date,
            'net_purchase_amount'      => $invoiceItem->toBaseAmount($invoiceItem->basic_amount, $invoice),
            'gross_purchase_amount'    => app(PurchaseItemAcquisitionCost::class)->of($invoiceItem),
            'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
            'purchase_invoice_item_id' => $invoiceItem->id,
        ]);
    }

    private function findAssetFromRelatedReceipt(PurchaseInvoiceItem $invoiceItem): ?Asset {
        // Baris invoice yang menagih baris receipt tertentu: pakai Asset baris itu lebih dulu.
        if ($invoiceItem->purchase_receipt_item_id) {
            $query = Asset::withoutGlobalScope('branch')
                ->where('purchase_receipt_item_id', $invoiceItem->purchase_receipt_item_id);
        } else {
            $poItem = $invoiceItem->purchaseOrderItem;
            if (! $poItem) {
                return null;
            }

            $query = Asset::withoutGlobalScope('branch')
                ->whereHas('purchaseReceiptItem', fn ($q) => $q->where(function ($match) use ($poItem) {
                    // baris normal ATAU baris pengganti di luar PO (purchase-receipt-off-po-items)
                    $match->where('purchase_order_item_id', $poItem->id)
                        ->orWhere('replaces_purchase_order_item_id', $poItem->id);
                }));
        }

        // Pembacaan mengunci: job lain untuk penerimaan yang sama menunggu, lalu membaca tautan terbaru.
        // Yang terbaru dulu: revisi (amend) mendahului dokumen asalnya yang ditolak.
        $assets = $query->latest()->orderByDesc('id')->lockForUpdate()->get();
        $alive  = $assets->reject(fn (Asset $asset) => \in_array(FormStatus::CANCELED, (array) $asset->status, true)
            || \in_array(FormStatus::REJECTED, (array) $asset->status, true));

        // Aset batal/ditolak hanya dipakai bila tidak ada satu pun yang aktif. Bila yang aktif sudah difakturkan semua,
        // faktur ini membuat asetnya sendiri.
        return ($alive->isEmpty() ? $assets : $alive)->firstWhere('purchase_invoice_id', null);
    }

    /**
     * Aset penerimaan bisa sudah dipecah sebelum faktur datang (GAPC-A1): nilai baris faktur dibagi ke semua pecahan
     * menurut jumlah unitnya, pecahan terakhir menampung sisa pembulatan.
     */
    private function syncFromInvoice(Asset $asset, PurchaseInvoiceItem $invoiceItem): void {
        $pieces = $this->splitPieces($asset, $invoiceItem);
        $net    = $invoiceItem->toBaseAmount($invoiceItem->basic_amount);
        $gross  = app(PurchaseItemAcquisitionCost::class)->of($invoiceItem);

        // Ditulis langsung ke model: AssetService::update() menghitung sendiri bagian nilai untuk aset pecahan.
        $totalQuantity  = (float) $pieces->sum('asset_quantity');
        $remainingNet   = $net;
        $remainingGross = $gross;

        foreach ($pieces as $index => $piece) {
            $isLast     = $index === $pieces->count() - 1;
            $ratio      = (float) $piece->asset_quantity / $totalQuantity;
            $pieceNet   = round($isLast ? $remainingNet : $net * $ratio, 2);
            $pieceGross = round($isLast ? $remainingGross : $gross * $ratio, 2);
            $remainingNet -= $pieceNet;
            $remainingGross -= $pieceGross;

            $piece->fill([
                'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
                'purchase_invoice_item_id' => $invoiceItem->id,
                'net_purchase_amount'      => $pieceNet,
                'gross_purchase_amount'    => $pieceGross,
                'purchase_date'            => ($pieces->count() > 1 ? $piece->purchase_date : null) ?? $invoiceItem->purchaseInvoice?->date,
            ])->save();
        }
    }

    /**
     * Pecahan aktif dari baris penerimaan yang sama: belum difakturkan, atau sudah ditautkan manual ke baris faktur ini.
     * Pecahan batal/ditolak tidak ikut; satu keluarga revisi (amend) dihitung sekali (yang terbaru). Tanpa pecahan
     * aktif: aset yang ditemukan dipakai apa adanya.
     *
     * @return Collection<int, Asset>
     */
    private function splitPieces(Asset $asset, PurchaseInvoiceItem $invoiceItem): Collection {
        if (! $asset->purchase_receipt_item_id) {
            return collect([$asset]);
        }

        $pieces = Asset::withoutGlobalScope('branch')
            ->where(fn ($q) => $q->whereNull('purchase_invoice_id')->orWhere('purchase_invoice_item_id', $invoiceItem->id))
            ->where('purchase_receipt_item_id', $asset->purchase_receipt_item_id)
            ->whereJsonDoesntContain('status', FormStatus::CANCELED->value)
            ->whereJsonDoesntContain('status', FormStatus::REJECTED->value)
            ->latest()->orderByDesc('id')
            ->lockForUpdate()
            ->get()
            ->unique(fn (Asset $piece) => $piece->amended_from_id ?? $piece->id)
            ->values()
            ->toBase();

        return $pieces->isEmpty() ? collect([$asset]) : $pieces;
    }
}
