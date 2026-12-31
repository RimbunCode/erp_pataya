<?php

namespace App\Services\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Unit aset terhadap unit bersih diterima (qty baris penerimaan dikurangi retur yang berlaku; spec
 * asset-cancel-and-purchase-return, Requirement 2). Aset dibaca di semua cabang: cabangnya mengikuti lokasi, bisa berbeda
 * dari cabang penerimaan. Pemanggil sudah mengunci baris PO dan baris penerimaan.
 */
class AssetPurchaseReturn {
    private const EPSILON = 0.000001;

    /** Unit aset (bilangan bulat) yang boleh ada untuk baris penerimaan ini. */
    public function netUnits(PurchaseReceiptItem $row): int {
        return (int) floor($row->netQuantity() + self::EPSILON);
    }

    /**
     * Unit yang masih boleh dipegang revisi aset; 0 bila penerimaannya tidak berlaku lagi. Mengunci header penerimaan, baris
     * PO, baris penerimaan, lalu aset lain dari baris itu. `$row` dibaca pemanggil di luar transaksinya.
     */
    public function lockAmendableUnits(Asset $asset, PurchaseReceiptItem $row): int {
        $valuation = app(AssetPurchaseValuation::class);
        $receipt   = PurchaseReceipt::withoutGlobalScope('branch')->lockForUpdate()->find($row->purchase_receipt_id);
        $valuation->lockForReceipt($row);
        $row = PurchaseReceiptItem::query()->lockForUpdate()->findOrFail($row->id);

        if ($receipt === null || ! $valuation->isEffective($receipt->status)) {
            return 0;
        }
        $held = $this->aliveAssets($row)->whereKeyNot($asset->id)->lockForUpdate()->get()->sum('asset_quantity');

        return (int) max(0, $this->netUnits($row) - $held);
    }

    /**
     * Pesan bila unit aset hidup non-draft melebihi unit bersih sesudah retur (Requirement 2.1).
     *
     * @param  array<string, float>  $returned  unit yang diretur per id baris asal, satuan baris asal
     * @return list<string>
     */
    public function returnErrors(array $returned, bool $lock = false): array {
        $errors = [];
        ksort($returned);
        foreach ($returned as $rowId => $quantity) {
            // Bacaan berkunci: snapshot biasa bisa basi terhadap retur lain yang baru commit.
            $row = PurchaseReceiptItem::query()->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($rowId);
            if ($row === null) {
                continue;
            }
            $assets = $this->aliveAssets($row)->whereJsonDoesntContain('status', FormStatus::DRAFT->value)
                ->orderBy('id')->when($lock, fn (Builder $query) => $query->lockForUpdate())->get();
            if ($assets->sum('asset_quantity') > $row->netQuantity() - $quantity + self::EPSILON) {
                $errors[] = __('purchase/purchaseReceipt.validation.return_assets_in_use', ['assets' => $assets->pluck('code')->implode(', ')]);
            }
        }

        return $errors;
    }

    /**
     * Kurangi aset draft (terbaru lebih dulu) sampai unit aset hidup sama dengan unit bersih; unit 0 membatalkannya.
     *
     * @return array<string, int> id aset => unit yang dikurangi
     */
    public function reduceDrafts(PurchaseReceiptItem $row): array {
        $alive  = $this->aliveAssets($row)->latest()->orderByDesc('id')->lockForUpdate()->get();
        $excess = (int) $alive->sum('asset_quantity') - $this->netUnits($row);

        $reduced = [];
        foreach ($alive->filter(fn (Asset $asset) => $this->isDraft($asset)) as $asset) {
            if ($excess <= 0) {
                break;
            }
            $taken = min($excess, (int) $asset->asset_quantity);
            if ($taken >= (int) $asset->asset_quantity) {
                $asset->update(['status' => [FormStatus::CANCELED]]);
            } else {
                $asset->update(['asset_quantity' => (int) $asset->asset_quantity - $taken]);
            }
            $reduced[$asset->id] = $taken;
            $excess -= $taken;
        }

        return $reduced;
    }

    /**
     * Retur dibatalkan (Requirement 2.4): aset draft yang dikurangi ditambah kembali, sisanya menjadi aset draft baru.
     *
     * @param  array<string, int>  $reduced  jejak `reduceDrafts`
     * @param  float  $quantity  unit yang diretur dokumen itu, satuan baris asal
     */
    public function restore(PurchaseReceiptItem $row, array $reduced, float $quantity): void {
        $item = $row->item?->item;
        if ($item === null || (! $item->is_fixed_asset && $reduced === [])) {
            return;
        }

        // Belum ada aset sama sekali (dilewati karena diretur habis sebelum job berjalan): buat seluruh unit bersih.
        if (! Asset::withoutGlobalScope('branch')->withTrashed()->where('purchase_receipt_item_id', $row->id)->lockForUpdate()->exists()) {
            $this->createDraft($row, $item, $this->netUnits($row));

            return;
        }

        $left = (int) floor($quantity + self::EPSILON);
        foreach ($reduced as $assetId => $taken) {
            $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->find($assetId);
            $taken = min((int) $taken, $left);
            if ($asset === null || $taken <= 0) {
                continue;
            }
            // Dibatalkan oleh retur (unitnya utuh, belum punya revisi): kembali ke draft.
            if ($asset->isCanceled() && (int) $asset->asset_quantity === $taken
                && ! Asset::withoutGlobalScope('branch')->where('amended_from_id', $asset->amended_from_id ?? $asset->id)->alive()->lockForUpdate()->exists()) {
                $asset->forceFill(['status' => [FormStatus::DRAFT], 'canceled_at' => null, 'submitted_at' => null])->save();
            } elseif ($this->isDraft($asset) && $asset->allow_bulk_quantity) {
                // Tanpa bulk, unit tambahan menjadi aset baru di bawah.
                $asset->update(['asset_quantity' => (int) $asset->asset_quantity + $taken]);
            } else {
                continue;
            }
            $left -= $taken;
        }

        $held      = (int) $this->aliveAssets($row)->lockForUpdate()->get()->sum('asset_quantity');
        $shortfall = min($left, $this->netUnits($row) - $held);
        if ($shortfall > 0) {
            $this->createDraft($row, $item, $shortfall);
        }
    }

    /** Aset draft otomatis dari baris penerimaan, bernilai taksiran pesanan. */
    public function createDraft(PurchaseReceiptItem $row, Item $item, int $units): void {
        if ($units <= 0) {
            return;
        }
        $amount = app(AssetPurchaseValuation::class)->estimate($row, (float) $units);

        app(AssetService::class)->create([
            'asset_name'        => $item->name,
            'asset_category_id' => $item->asset_category_id,
            'asset_location_id' => null,
            'item_id'           => $item->id,
            'asset_quantity'    => $units,
            // Asset ala jalur otomatis merepresentasikan batch yang belum
            // dipisah (bisa di-split manual belakangan via AssetService::split()) --
            // selalu boleh multi-quantity, spec asset-category-simplification
            // (Requirement 2) tidak bermaksud membatasi jalur ini.
            'allow_bulk_quantity'      => true,
            'purchase_date'            => $row->purchaseReceipt?->received_date,
            'net_purchase_amount'      => $amount,
            'gross_purchase_amount'    => $amount,
            'purchase_receipt_id'      => $row->purchase_receipt_id,
            'purchase_receipt_item_id' => $row->id,
        ]);
    }

    /**
     * Aset hidup dari baris ini, semua cabang.
     *
     * @return Builder<Asset>
     */
    private function aliveAssets(PurchaseReceiptItem $row): Builder {
        return Asset::withoutGlobalScope('branch')->alive()->where('purchase_receipt_item_id', $row->id);
    }

    private function isDraft(Asset $asset): bool {
        return \in_array(FormStatus::DRAFT, (array) $asset->status, true);
    }
}
