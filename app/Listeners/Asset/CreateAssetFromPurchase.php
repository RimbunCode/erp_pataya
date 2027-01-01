<?php

namespace App\Listeners\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Asset\AssetPurchaseValuation;
use App\Services\Core\SourceDocumentGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

class CreateAssetFromPurchase implements ShouldQueue {
    public function handle(FixedAssetItemApproved $event): void {
        $isReceipt = $event->sourceDocument instanceof PurchaseReceipt;

        if ($isReceipt) {
            $this->createFromReceipt($event->sourceItem, $event->item);

            return;
        }

        // Satu transaksi: gagal di tengah tidak boleh meninggalkan sebagian aset bernilai.
        $valuation = app(AssetPurchaseValuation::class);
        // Dibaca sebelum transaksi: bacaan pertama di dalamnya harus kunci baris PO.
        $orderItemId = $valuation->orderItemId($event->sourceItem);
        $orderId     = $orderItemId ? PurchaseOrderItem::whereKey($orderItemId)->value('purchase_order_id') : null;

        DB::transaction(function () use ($event, $valuation, $orderItemId, $orderId): void {
            // Header PO lebih dulu: job bergiliran dengan persetujuan faktur dan retur, yang urutan baris PO dan baris
            // fakturnya berbeda. Lalu baris PO, baru baris faktur.
            SourceDocumentGuard::lockOrders('purchase_orders', [$orderId]);
            if ($orderItemId) {
                PurchaseOrderItem::query()->whereKey($orderItemId)->lockForUpdate()->first(['id']);
            }
            $line = PurchaseInvoiceItem::query()->lockForUpdate()->findOrFail($event->sourceItem->id);
            if (! $valuation->applyInvoiceLine($line, $orderItemId)) {
                $this->createFromInvoice($line, $event->item);
            }
        }, attempts: 3);
    }

    private function createFromReceipt(PurchaseReceiptItem $receiptItem, Item $item): void {
        DB::transaction(function () use ($receiptItem, $item): void {
            // Header receipt dikunci: pembatalan receipt mengunci baris yang sama, jadi receipt yang dibatalkan sebelum job
            // berjalan tidak menghasilkan aset hantu. Urutan kunci: header receipt, baris PO, baris receipt, aset.
            $status = DB::table('purchase_receipts')->where('id', $receiptItem->purchase_receipt_id)->lockForUpdate()->value('status');
            if (\is_string($status) && \in_array(FormStatus::CANCELED->value, (array) json_decode($status, true), true)) {
                return;
            }

            app(AssetPurchaseValuation::class)->lockForReceipt($receiptItem);
            $this->createAssetFromReceipt($receiptItem, $item);
            // Faktur yang disetujui lebih dulu dan masih punya unit belum beralokasi mengisi aset ini.
            app(AssetPurchaseValuation::class)->applyReceiptRow($receiptItem);
        }, attempts: 3);
    }

    private function createAssetFromReceipt(PurchaseReceiptItem $receiptItem, Item $item): void {
        // Guard idempoten: cek apakah Asset untuk receipt item ini sudah ada
        if (Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $receiptItem->id)->exists()) {
            return;
        }

        // Dibaca ulang di bawah kunci: retur bisa disetujui sebelum job ini berjalan.
        $receiptItem = PurchaseReceiptItem::query()->lockForUpdate()->findOrFail($receiptItem->id);
        $returns     = app(AssetPurchaseReturn::class);
        $units       = $returns->netUnits($receiptItem);
        // Faktur bisa disetujui sebelum barang datang: aset draftnya dipakai untuk penerimaan ini, bukan dibuat lagi.
        $adopted = $returns->adoptInvoiceDrafts($receiptItem, $units);
        // Unit bulat, nilainya menurut qty sebenarnya (bisa pecahan).
        $returns->createDraft($receiptItem, $item, $units - $adopted, $adopted > 0 ? null : $receiptItem->netQuantity());
    }

    private function createFromInvoice(PurchaseInvoiceItem $invoiceItem, Item $item): void {
        if (Asset::withoutGlobalScope('branch')->where('purchase_invoice_item_id', $invoiceItem->id)->exists()) {
            return;
        }

        $returns = app(AssetPurchaseReturn::class);
        // Retur bisa disetujui sebelum job ini berjalan: 0 unit tidak membuat aset (batal retur yang membuatnya).
        $returns->createInvoiceDraft($invoiceItem, $item, $returns->netUnits($invoiceItem));
        if ((float) $invoiceItem->returned_quantity > 0) {
            $returns->revalueInvoiceDrafts($invoiceItem);
        }
    }
}
