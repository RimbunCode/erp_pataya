<?php

namespace App\Listeners\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Asset\AssetPurchaseValuation;
use App\Services\Asset\AssetService;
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

        // Satu transaksi: gagal di tengah tidak boleh meninggalkan sebagian aset bernilai.
        $valuation = app(AssetPurchaseValuation::class);
        // Dibaca sebelum transaksi: bacaan pertama di dalamnya harus kunci baris PO.
        $orderItemId = $valuation->orderItemId($event->sourceItem);

        DB::transaction(function () use ($event, $valuation, $orderItemId): void {
            if (! $valuation->applyInvoiceLine($event->sourceItem, $orderItemId)) {
                $this->createFromInvoice($event->sourceItem, $event->item);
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

        $receipt = $receiptItem->purchaseReceipt;
        $amount  = app(AssetPurchaseValuation::class)->estimate($receiptItem, (float) $receiptItem->quantity);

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
}
