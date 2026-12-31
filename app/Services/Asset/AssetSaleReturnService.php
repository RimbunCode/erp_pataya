<?php

namespace App\Services\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Sales\SalesOrderItem;
use App\Services\Core\DerivedQuantity;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keadaan aset (`sold_quantity`, status) pada retur penjualan (keputusan pemilik produk 31 Desember 2026). Hanya unit
 * yang pernah dikirim lewat Delivery Note yang mengubah aset; yang dipulihkan dicatat di `returned_quantity` baris kirim.
 * Penagihan ulang baris pesanan yang sama menandai unit itu terjual lagi (`resell`).
 * Pemanggil wajib sudah mengunci baris aset.
 */
final class AssetSaleReturnService {
    public function release(SalesInvoiceItem $returnLine, Asset $asset): void {
        $restored = 0.0;
        foreach ($this->deliveryLines($returnLine) as $line) {
            $take = min((float) $returnLine->quantity - $restored, (float) $line->quantity - (float) $line->returned_quantity);
            if ($take > 0) {
                DerivedQuantity::add($line, 'returned_quantity', $take);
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
            $asset = Asset::query()->find($assetId);
            if ($asset === null || \in_array(FormStatus::SCRAPPED, (array) $asset->status, true) || (float) $lines->sum('quantity') > $asset->available_quantity + 0.000001) {
                throw ValidationException::withMessages(['asset' => __('finances/salesInvoice.validation.asset_return_not_revertible')]);
            }
        }
    }

    /**
     * Sebelum persetujuan faktur: unit yang sudah diretur dan akan ditagih ulang harus masih tersedia.
     *
     * @param  iterable<SalesInvoiceItem>  $lines
     *
     * @throws ValidationException
     */
    public function assertCanResell(iterable $lines): void {
        foreach (collect($lines)->groupBy('asset_id') as $assetId => $assetLines) {
            $needed = $assetLines->sum(fn (SalesInvoiceItem $line): float => min((float) $line->quantity, (float) $this->deliveryLines($line)->sum('returned_quantity')));
            if ($needed > 0 && $needed > (float) Asset::query()->find($assetId)?->available_quantity + 0.000001) {
                throw ValidationException::withMessages(['items' => __('finances/salesInvoice.validation.asset_not_available_for_resale')]);
            }
        }
    }

    /** Unit yang pernah dilepas retur terjual lagi: retur dibatalkan, atau baris pesanannya ditagih ulang. */
    public function resell(SalesInvoiceItem $invoiceLine): void {
        $asset      = Asset::query()->whereKey($invoiceLine->asset_id)->lockForUpdate()->first();
        $reapplied = 0.0;
        foreach ($this->deliveryLines($invoiceLine) as $line) {
            $take = min((float) $invoiceLine->quantity - $reapplied, (float) $line->returned_quantity);
            if ($take > 0) {
                DerivedQuantity::add($line, 'returned_quantity', -$take);
                $reapplied += $take;
            }
        }
        if ($asset !== null && $reapplied > 0) {
            $asset->addSoldQuantity($reapplied);
        }
    }

    /** @return Collection<int, DeliveryNoteItem> baris kirim penjualan atas baris pesanan yang sama */
    private function deliveryLines(SalesInvoiceItem $returnLine): Collection {
        if ($returnLine->sales_order_item_id === null) {
            return collect();
        }

        return DeliveryNoteItem::query()
            ->where('asset_id', $returnLine->asset_id)
            ->where('referenceable_type', SalesOrderItem::class)
            ->where('referenceable_id', $returnLine->sales_order_item_id)
            ->whereNotNull('processed_at')
            ->whereHas('deliveryNote', fn ($query) => $query->withoutGlobalScopes()->whereNull('canceled_at')->whereNull('return_against_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
}
