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
use Illuminate\Support\Facades\DB;

class CreateAssetFromPurchase implements ShouldQueue {
    public function __construct(private AssetService $assetService) {}

    public function handle(FixedAssetItemApproved $event): void {
        $isReceipt = $event->sourceDocument instanceof PurchaseReceipt;

        if ($isReceipt) {
            $this->createFromReceipt($event->sourceItem, $event->item);

            return;
        }

        $existing = $this->findAssetFromRelatedReceipt($event->sourceItem);
        if ($existing) {
            $this->syncFromInvoice($existing, $event->sourceItem);

            return;
        }

        $this->createFromInvoice($event->sourceItem, $event->item);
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
            return Asset::withoutGlobalScope('branch')->whereNull('purchase_invoice_id')
                ->where('purchase_receipt_item_id', $invoiceItem->purchase_receipt_item_id)
                // Yang terbaru: revisi (amend) mendahului dokumen asalnya yang ditolak.
                ->latest()->orderByDesc('id')
                ->first();
        }

        $poItem = $invoiceItem->purchaseOrderItem;
        if (! $poItem) {
            return null;
        }

        return Asset::withoutGlobalScope('branch')->whereNull('purchase_invoice_id')
            ->whereHas('purchaseReceiptItem', fn ($q) => $q->where(function ($match) use ($poItem) {
                // baris normal ATAU baris pengganti di luar PO (purchase-receipt-off-po-items)
                $match->where('purchase_order_item_id', $poItem->id)
                    ->orWhere('replaces_purchase_order_item_id', $poItem->id);
            }))
            ->first();
    }

    private function syncFromInvoice(Asset $asset, PurchaseInvoiceItem $invoiceItem): void {
        $this->assetService->update($asset, [
            'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
            'purchase_invoice_item_id' => $invoiceItem->id,
            'net_purchase_amount'      => $invoiceItem->toBaseAmount($invoiceItem->basic_amount),
            'gross_purchase_amount'    => app(PurchaseItemAcquisitionCost::class)->of($invoiceItem),
        ]);
    }
}
