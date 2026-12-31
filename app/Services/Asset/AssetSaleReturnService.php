<?php

namespace App\Services\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Sales\SalesOrderItem;
use App\Services\Core\DerivedQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keadaan aset (`sold_quantity`, status) pada retur penjualan (keputusan pemilik produk 31 Desember 2026). Hanya unit
 * yang pernah dikirim lewat Delivery Note yang mengubah aset; yang dipulihkan dicatat di `returned_quantity` baris kirim.
 * Penagihan ulang baris pesanan yang sama menandai unit itu terjual lagi saat faktur disetujui
 * (`resellOnApproval`), sebanyak yang dicatat di `resold_quantity` baris faktur.
 * Pemanggil wajib sudah mengunci baris aset.
 */
final class AssetSaleReturnService {
    public function release(SalesInvoiceItem $line, Asset $asset, float $quantity): void {
        $restored = 0.0;
        foreach ($this->deliveryLines($line) as $delivery) {
            $take = min($quantity - $restored, (float) $delivery->quantity - (float) $delivery->returned_quantity);
            if ($take > 0) {
                DerivedQuantity::add($delivery, 'returned_quantity', $take);
                $restored += $take;
            }
        }
        if ($restored > 0) {
            $asset->reduceSoldQuantity($restored);
        }
    }

    /**
     * Sebelum penulisan apa pun pada pembatalan retur: unit yang akan terjual lagi harus masih tersedia.
     *
     * @param  Collection<int, SalesInvoiceItem>  $returnLines  baris retur yang pembalikan pelepasannya sudah terposting
     *
     * @throws ValidationException
     */
    public function assertCanRevert(Collection $returnLines): void {
        foreach ($returnLines->groupBy('asset_id') as $assetId => $lines) {
            // Juga tanpa Delivery Note: aset yang sesudahnya disewakan, dikirim, atau dihapus tidak boleh dilepas lagi.
            $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->find($assetId);
            if ($asset === null || \in_array(FormStatus::SCRAPPED, (array) $asset->status, true) || (float) $lines->sum('quantity') > $asset->available_quantity + 0.000001) {
                throw ValidationException::withMessages(['asset' => __('finances/salesInvoice.validation.asset_return_not_revertible')]);
            }
        }
    }

    /**
     * Persetujuan faktur atas baris SO yang returnya disetujui tetapi belum terposting ditolak (keputusan pemilik produk
     * 31 Desember 2026): unitnya belum tercatat kembali, jadi tidak bisa dicadangkan. Retur yang dibatalkan atau berstatus
     * posting `skipped` tidak menahan. Semua pembacaan berkunci (persetujuan bisa berjalan di transaksi luar yang
     * snapshot-nya sudah lama), sesudah aset terkunci: baris retur, header, lalu status posting.
     *
     * @param  Collection<int, SalesInvoiceItem>  $lines
     *
     * @throws ValidationException
     */
    public function assertReturnsPosted(Collection $lines): void {
        $orderItemIds = $lines->pluck('sales_order_item_id')->filter()->unique();
        if ($orderItemIds->isEmpty()) {
            return;
        }

        $returns = SalesInvoiceItem::query()
            ->whereIn('sales_order_item_id', $orderItemIds)
            ->whereNotNull('asset_id')
            ->whereNotNull('return_against_item_id')
            ->whereNull('processed_at')
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'sales_invoice_id']);
        if ($returns->isEmpty()) {
            return;
        }

        $approved = DB::table('sales_invoices')
            ->whereIn('id', $returns->pluck('sales_invoice_id')->unique())
            ->whereNull('deleted_at')
            ->whereNull('canceled_at')
            ->whereJsonContains('status', FormStatus::RETURNED->value)
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id');
        $pending = $returns->whereIn('sales_invoice_id', $approved->all());
        if ($pending->isEmpty()) {
            return;
        }

        $skipped = GlPostingStatus::query()
            ->where('referenceable_type', SalesInvoiceItem::class)
            ->whereIn('referenceable_id', $pending->pluck('id'))
            ->where('status', FormStatus::SKIPPED->value)
            ->sharedLock()
            ->pluck('referenceable_id');
        if ($pending->whereNotIn('id', $skipped->all())->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => __('finances/salesInvoice.validation.asset_return_not_posted')]);
        }
    }

    /**
     * Dipanggil di transaksi persetujuan faktur, sesudah `billed_quantity` baris SO naik dan aset terkunci. Yang terjual
     * lagi hanya tagihan bersih di atas unit yang masih di pelanggan (terkirim - diretur): tagihan atas unit yang belum
     * kembali tidak mencadangkan apa pun (`resold_quantity` 0).
     *
     * @throws ValidationException
     */
    public function resellOnApproval(SalesInvoiceItem $line, Asset $asset): void {
        $deliveries  = $this->deliveryLines($line);
        $returned    = (float) $deliveries->sum('returned_quantity');
        $outstanding = (float) $deliveries->sum('quantity') - $returned;
        $billed      = (float) SalesOrderItem::query()->whereKey($line->sales_order_item_id)->lockForUpdate()->value('billed_quantity');
        $quantity    = round(max(0.0, min($billed - $outstanding, (float) $line->quantity, $returned)), 6);

        if ($quantity > 0) {
            if ($quantity > $asset->available_quantity + 0.000001) {
                throw ValidationException::withMessages(['items' => __('finances/salesInvoice.validation.asset_not_available_for_resale')]);
            }
            $this->resell($line, $asset, $quantity);
        }
        $line->forceFill(['resold_quantity' => $quantity])->save();
    }

    /** Unit yang pernah dilepas retur terjual lagi: retur dibatalkan, atau baris pesanannya ditagih ulang. */
    public function resell(SalesInvoiceItem $line, Asset $asset, float $quantity): void {
        $reapplied = 0.0;
        foreach ($this->deliveryLines($line) as $delivery) {
            $take = min($quantity - $reapplied, (float) $delivery->returned_quantity);
            if ($take > 0) {
                DerivedQuantity::add($delivery, 'returned_quantity', -$take);
                $reapplied += $take;
            }
        }
        if ($reapplied > 0) {
            $asset->addSoldQuantity($reapplied);
        }
    }

    /** @return Collection<int, DeliveryNoteItem> baris kirim penjualan atas baris pesanan yang sama */
    private function deliveryLines(SalesInvoiceItem $line): Collection {
        if ($line->sales_order_item_id === null) {
            return collect();
        }

        $lines = DeliveryNoteItem::query()
            ->where('asset_id', $line->asset_id)
            ->where('referenceable_type', SalesOrderItem::class)
            ->where('referenceable_id', $line->sales_order_item_id)
            ->whereNotNull('processed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        // Header dibaca berkunci terpisah: subquery `whereHas` memakai snapshot transaksi, bukan data terbaru.
        $sales = DB::table('delivery_notes')
            ->whereIn('id', $lines->pluck('delivery_note_id')->unique())
            ->whereNull('canceled_at')
            ->whereNull('return_against_id')
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id');

        return $lines->whereIn('delivery_note_id', $sales->all())->values();
    }
}
