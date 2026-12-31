<?php

namespace App\Listeners\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\FixedAssetItemApproved;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Asset\AssetService;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Accounting\PurchaseItemAcquisitionCost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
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

        // Aset batal/ditolak hanya dipakai bila tidak ada satu pun yang aktif.
        if ($alive->isEmpty()) {
            return $assets->firstWhere('purchase_invoice_id', null);
        }

        // Pemegang baris faktur ini didahulukan (tautan manual, job diulang) supaya penerimaan lain tidak ikut mendapat
        // nilainya. Lalu aset belum tertaut, lalu aset yang baris penerimaannya masih punya unit belum ditagih (faktur
        // parsial berikutnya, tanpa aset baru). Selain itu faktur membuat asetnya sendiri.
        return $alive->firstWhere('purchase_invoice_item_id', $invoiceItem->id)
            ?? $alive->firstWhere('purchase_invoice_id', null)
            ?? $alive->first(function (Asset $asset) use ($invoiceItem): bool {
                $row = PurchaseReceiptItem::find($asset->purchase_receipt_item_id);

                return $row !== null && ($this->billedLines($row, $invoiceItem)->count() > 1
                    || $this->isCanceledInvoice($asset->purchase_invoice_id));
            });
    }

    /**
     * Nilai aset = jumlah baris faktur yang menagih baris penerimaannya, dibagi menurut unit: `asset_quantity` / qty baris
     * penerimaan (GAPC-A1; bagian pecahan batal tidak dialihkan). Dihitung ulang dari faktur, jadi aman diulang.
     */
    private function syncFromInvoice(Asset $asset, PurchaseInvoiceItem $invoiceItem): void {
        $row      = PurchaseReceiptItem::find($asset->purchase_receipt_item_id);
        $received = max(1, (int) ($row?->quantity ?? $asset->asset_quantity));
        $lines    = $row === null ? collect([$invoiceItem]) : $this->billedLines($row, $invoiceItem);
        $net      = $lines->sum(fn (PurchaseInvoiceItem $line) => $line->toBaseAmount($line->basic_amount));
        $gross    = $lines->sum(fn (PurchaseInvoiceItem $line) => app(PurchaseItemAcquisitionCost::class)->of($line));
        $pieces   = $this->splitPieces($asset);

        // Ditulis langsung ke model: AssetService::update() mempertahankan nilai tautan yang tidak diganti.
        $coversRow      = $pieces->sum('asset_quantity') >= $received;
        $remainingNet   = $net;
        $remainingGross = $gross;

        foreach ($pieces as $index => $piece) {
            $takesRemainder = $coversRow && $index === $pieces->count() - 1;
            $ratio          = min(1, (float) $piece->asset_quantity / $received);
            $pieceNet       = round($takesRemainder ? $remainingNet : $net * $ratio, 2);
            $pieceGross     = round($takesRemainder ? $remainingGross : $gross * $ratio, 2);
            $remainingNet -= $pieceNet;
            $remainingGross -= $pieceGross;

            $piece->fill(['net_purchase_amount' => $pieceNet, 'gross_purchase_amount' => $pieceGross]);

            // Tautan hanya satu: faktur pertama dipertahankan, kecuali sudah dibatalkan.
            if ($piece->purchase_invoice_item_id === null || $this->isCanceledInvoice($piece->purchase_invoice_id)) {
                $piece->fill([
                    'purchase_invoice_id'      => $invoiceItem->purchase_invoice_id,
                    'purchase_invoice_item_id' => $invoiceItem->id,
                    'purchase_date'            => ($pieces->count() > 1 ? $piece->purchase_date : null) ?? $invoiceItem->purchaseInvoice?->date,
                ]);
            }

            $piece->save();
        }
    }

    /**
     * Faktur dibatalkan: nilai aset draft dihitung ulang dari baris faktur disetujui yang tersisa. Tanpa faktur tersisa,
     * nilai dan tautan dibiarkan (belum ada keputusan).
     */
    public function recalculateAfterCancel(PurchaseInvoice $invoice): void {
        foreach (PurchaseInvoiceItem::query()->where('purchase_invoice_id', $invoice->id)->get() as $line) {
            $rows = $line->purchase_receipt_item_id
                ? PurchaseReceiptItem::query()->whereKey($line->purchase_receipt_item_id)->get()
                : ($line->purchase_order_item_id ? $this->receiptRowsOfOrderItem($line->purchase_order_item_id)->get() : collect());
            if ($rows->count() !== 1) {
                continue;
            }

            $remaining = $this->approvedLines($rows->first())->first();
            $asset     = Asset::withoutGlobalScope('branch')->alive()->where('purchase_receipt_item_id', $rows->first()->id)->first();
            if ($remaining && $asset) {
                $this->syncFromInvoice($asset, $remaining);
            }
        }
    }

    /**
     * Baris faktur ini ditambah baris faktur disetujui lain untuk baris penerimaan yang sama. Tagihan melebihi qty
     * diterima: hanya baris ini (perilaku lama).
     *
     * @return Collection<int, PurchaseInvoiceItem>
     */
    private function billedLines(PurchaseReceiptItem $row, PurchaseInvoiceItem $current): Collection {
        $lines  = $this->approvedLines($row)->reject(fn (PurchaseInvoiceItem $line) => $line->id === $current->id)->push($current);
        $billed = $lines->sum(fn (PurchaseInvoiceItem $line) => (float) $line->quantity
            * (float) ($line->conversion_factor ?: 1) / (float) ($row->conversion_factor ?: 1));

        return $billed <= (float) $row->quantity + 0.0001 ? $lines : collect([$current]);
    }

    /** Baris penerimaan (bukan retur, tidak batal) atas satu baris PO, termasuk baris pengganti di luar PO. */
    private function receiptRowsOfOrderItem(string $orderItemId): Builder {
        return PurchaseReceiptItem::query()
            ->where(fn ($q) => $q->where('purchase_order_item_id', $orderItemId)->orWhere('replaces_purchase_order_item_id', $orderItemId))
            ->whereHas('purchaseReceipt', fn ($q) => $q->whereNull('return_against_id')
                ->whereJsonDoesntContain('status', FormStatus::CANCELED->value));
    }

    /**
     * Faktur jalur PO tidak mencatat baris penerimaan mana yang ditagih, jadi hanya dihitung bila baris PO punya satu
     * baris penerimaan.
     *
     * @return Collection<int, PurchaseInvoiceItem>
     */
    private function approvedLines(PurchaseReceiptItem $row): Collection {
        $orderItemId = $row->purchase_order_item_id ?? $row->replaces_purchase_order_item_id;
        $onlyRow     = $orderItemId && $this->receiptRowsOfOrderItem($orderItemId)->count() === 1;

        return PurchaseInvoiceItem::query()->with('purchaseInvoice')
            ->where(fn ($q) => $q->where('purchase_receipt_item_id', $row->id)
                ->when($onlyRow, fn ($q) => $q->orWhere(fn ($byOrder) => $byOrder
                    ->whereNull('purchase_receipt_item_id')->where('purchase_order_item_id', $orderItemId))))
            ->orderBy('id')
            ->get()
            ->filter(fn (PurchaseInvoiceItem $line) => $line->purchaseInvoice !== null
                && $line->purchaseInvoice->return_against_id === null
                && array_filter((array) $line->purchaseInvoice->status, fn (FormStatus $status) => \in_array($status, [
                    FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED,
                ], true)) === [])
            ->values()
            ->toBase();
    }

    private function isCanceledInvoice(?string $invoiceId): bool {
        return $invoiceId !== null && PurchaseInvoice::query()->whereKey($invoiceId)
            ->whereJsonContains('status', FormStatus::CANCELED->value)->exists();
    }

    /**
     * Pecahan aktif dari baris penerimaan yang sama: belum difakturkan, atau sudah tertaut tetapi masih draft (aset yang
     * sudah diajukan/diposting tidak diubah). Satu keluarga revisi (amend) dihitung sekali (yang terbaru). Tanpa pecahan
     * aktif: aset yang ditemukan dipakai apa adanya bila belum tertaut.
     *
     * @return Collection<int, Asset>
     */
    private function splitPieces(Asset $asset): Collection {
        if (! $asset->purchase_receipt_item_id) {
            return collect([$asset]);
        }

        $pieces = Asset::withoutGlobalScope('branch')->alive()
            ->where('purchase_receipt_item_id', $asset->purchase_receipt_item_id)
            ->where(fn ($q) => $q->whereNull('purchase_invoice_id')->orWhereJsonContains('status', FormStatus::DRAFT->value))
            ->latest()->orderByDesc('id')
            ->lockForUpdate()
            ->get()
            ->unique(fn (Asset $piece) => $piece->amended_from_id ?? $piece->id)
            ->values()
            ->toBase();

        return $pieces->isEmpty() && $asset->purchase_invoice_id === null ? collect([$asset]) : $pieces;
    }
}
