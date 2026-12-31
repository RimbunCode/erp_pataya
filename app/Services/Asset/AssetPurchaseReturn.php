<?php

namespace App\Services\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Finances\Accounting\PurchaseItemAcquisitionCost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Unit aset terhadap unit bersih baris pembelian (qty dikurangi retur yang berlaku; spec asset-cancel-and-purchase-return,
 * Requirement 2). Baris pembelian = baris penerimaan, atau baris faktur untuk aset yang dibuat langsung dari faktur tanpa
 * penerimaan. Aset dibaca di semua cabang: cabangnya mengikuti lokasi, bisa berbeda dari cabang dokumen. Pemanggil sudah
 * mengunci baris PO dan baris pembeliannya.
 */
class AssetPurchaseReturn {
    private const EPSILON = 0.000001;

    /** Unit aset (bilangan bulat) yang boleh ada untuk baris ini. */
    public function netUnits(PurchaseReceiptItem|PurchaseInvoiceItem $row): int {
        return $this->unitsOf($row->netQuantity());
    }

    /** Pecahan di bawah 1 tetap satu aset, sama dengan pembuatan dan penilaiannya. */
    private function unitsOf(float $quantity): int {
        return $quantity > self::EPSILON ? max(1, (int) floor($quantity + self::EPSILON)) : 0;
    }

    /** Qty baris faktur yang membatasi pecahan aset: bersih hanya untuk baris tanpa penerimaan (Requirement 2.6). */
    public function invoiceLineQuantity(PurchaseInvoiceItem $line): float {
        return $this->isDirectInvoiceLine($line) ? $line->netQuantity() : (float) $line->quantity;
    }

    /** Baris faktur tanpa penerimaan: hanya baris seperti ini yang returnya mengurangi unit aset (Requirement 2.6). */
    public function isDirectInvoiceLine(PurchaseInvoiceItem $line): bool {
        return $line->purchase_receipt_item_id === null
            && ! DB::table('asset_purchase_allocations')->where('purchase_invoice_item_id', $line->id)->exists();
    }

    /**
     * Unit yang masih boleh dipegang revisi aset; 0 bila dokumen pembeliannya tidak berlaku lagi. Mengunci header dokumen,
     * baris PO, baris pembelian, lalu aset lain dari baris itu. `$row` dibaca pemanggil di luar transaksinya. Baris faktur
     * yang pesanannya sudah diterima tidak punya unit sendiri lagi (spec purchase-integration 4.3).
     */
    public function lockAmendableUnits(Asset $asset, PurchaseReceiptItem|PurchaseInvoiceItem $row): int {
        $valuation = app(AssetPurchaseValuation::class);
        if ($row instanceof PurchaseReceiptItem) {
            $document = PurchaseReceipt::withoutGlobalScope('branch')->lockForUpdate()->find($row->purchase_receipt_id);
            $valuation->lockForReceipt($row);
        } else {
            $document = PurchaseInvoice::withoutGlobalScope('branch')->lockForUpdate()->find($row->purchase_invoice_id);
            // Persetujuan penerimaan mengunci baris PO ini: pemeriksaan di bawah tidak bisa balapan dengannya.
            PurchaseOrderItem::query()->whereKey($valuation->orderItemId($row))->lockForUpdate()->get(['id']);
        }
        $row = $row::query()->lockForUpdate()->findOrFail($row->id);

        if ($document === null || ! $valuation->isEffective($document->status)
            || ($row instanceof PurchaseInvoiceItem && $this->hasBillableReceipt($row))) {
            return 0;
        }
        $held = $this->aliveAssets($row)->whereKeyNot($asset->id)->lockForUpdate()->get()->sum('asset_quantity');

        return (int) max(0, $this->netUnits($row) - $held);
    }

    /**
     * Pesan bila unit aset hidup non-draft melebihi unit bersih sesudah retur (Requirement 2.1).
     *
     * @param  array<string, float>  $returned  unit yang diretur per id baris asal, satuan baris asal
     * @param  class-string<PurchaseReceiptItem|PurchaseInvoiceItem>  $rowClass
     * @return list<string>
     */
    public function returnErrors(array $returned, bool $lock = false, string $rowClass = PurchaseReceiptItem::class): array {
        $errors = [];
        ksort($returned);
        foreach ($returned as $rowId => $quantity) {
            // Bacaan berkunci: snapshot biasa bisa basi terhadap retur lain yang baru commit.
            $row = $rowClass::query()->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($rowId);
            if ($row === null || ($row instanceof PurchaseInvoiceItem && ! $this->isDirectInvoiceLine($row))) {
                continue;
            }
            $assets = $this->aliveAssets($row)->whereJsonDoesntContain('status', FormStatus::DRAFT->value)
                ->orderBy('id')->when($lock, fn (Builder $query) => $query->lockForUpdate())->get();
            if ($assets->isNotEmpty() && $assets->sum('asset_quantity') > $this->unitsOf($row->netQuantity() - $quantity)) {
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
    public function reduceDrafts(PurchaseReceiptItem|PurchaseInvoiceItem $row): array {
        if ($row instanceof PurchaseInvoiceItem && ! $this->isDirectInvoiceLine($row)) {
            return [];
        }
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
        if ($row instanceof PurchaseInvoiceItem) {
            $this->revalueInvoiceDrafts($row);
        }

        return $reduced;
    }

    /**
     * Aset draft dari faktur yang disetujui sebelum barang diterima dipindah ke baris penerimaan ini. Unit yang belum
     * diterima dilepas (dibatalkan); penerimaan berikutnya membuat asetnya sendiri dan mengambil unit faktur yang tersisa.
     *
     * @return int unit yang dipakai
     */
    public function adoptInvoiceDrafts(PurchaseReceiptItem $row, int $units): int {
        $orderItemId = $row->purchase_order_item_id ?? $row->replaces_purchase_order_item_id;
        if ($orderItemId === null || $units <= 0) {
            return 0;
        }
        $lines = PurchaseInvoiceItem::query()->where('purchase_order_item_id', $orderItemId)->whereNull('purchase_receipt_item_id')
            ->get(['id', 'purchase_invoice_id']);
        $dates = PurchaseInvoice::withoutGlobalScope('branch')->whereKey($lines->pluck('purchase_invoice_id')->all())->get()
            ->mapWithKeys(fn (PurchaseInvoice $invoice) => [$invoice->id => (string) $invoice->date]);
        $order = $lines->mapWithKeys(fn (PurchaseInvoiceItem $line) => [$line->id => [$dates[$line->purchase_invoice_id] ?? '', $line->id]]);
        // Dikunci urut id, lalu diurutkan seperti `allocate` (tanggal faktur, id baris): aset yang dipakai tertaut ke
        // faktur yang membentuk nilainya.
        $drafts = Asset::withoutGlobalScope('branch')->alive()->whereNull('purchase_receipt_item_id')
            ->whereIn('purchase_invoice_item_id', $lines->pluck('id')->all())
            ->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (Asset $asset) => $this->isDraft($asset))
            ->sortBy(fn (Asset $asset) => [...$order[$asset->purchase_invoice_item_id], (string) $asset->created_at, $asset->id]);

        $adopted = 0;
        foreach ($drafts as $asset) {
            $taken = min($units - $adopted, (int) $asset->asset_quantity);
            if ($taken <= 0) {
                $asset->update(['status' => [FormStatus::CANCELED]]);

                continue;
            }
            $asset->update([
                'asset_quantity'           => $taken,
                'purchase_receipt_id'      => $row->purchase_receipt_id,
                'purchase_receipt_item_id' => $row->id,
            ]);
            $adopted += $taken;
        }

        return $adopted;
    }

    /**
     * Batal faktur pembelian, di bawah kunci header PO milik pemanggil dan sebelum penulisan lain: ditolak bila ada aset
     * yang sudah diajukan bernilai dari faktur ini; aset draft yang dibuat langsung dari barisnya ikut batal. Urutan kunci:
     * baris PO, baris penerimaan, alokasi, aset.
     *
     * @throws ValidationException
     */
    public function cancelForInvoice(PurchaseInvoice $invoice): void {
        if ($invoice->return_against_id !== null) {
            return;
        }
        $lines     = PurchaseInvoiceItem::query()->where('purchase_invoice_id', $invoice->id)->get(['id', 'purchase_order_item_id', 'purchase_receipt_item_id']);
        $lineIds   = $lines->pluck('id')->all();
        $valuation = app(AssetPurchaseValuation::class);
        // Sama dengan job: baris faktur yang hanya menunjuk penerimaan memakai baris PO penerimaannya.
        PurchaseOrderItem::query()->whereKey($lines->map(fn (PurchaseInvoiceItem $line) => $valuation->orderItemId($line))->filter()->unique()->sort()->values()->all())
            ->orderBy('id')->lockForUpdate()->get(['id']);
        // Baris penerimaan sebelum alokasi, seperti job: id dibaca tanpa kunci dulu, lalu dibaca ulang berkunci.
        $allocationsOf = fn () => DB::table('asset_purchase_allocations')->whereIn('purchase_invoice_item_id', $lineIds);
        $lockRows      = fn (Collection $ids) => PurchaseReceiptItem::query()->whereKey($ids->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get(['id']);
        $known         = $allocationsOf()->pluck('purchase_receipt_item_id')->merge($lines->pluck('purchase_receipt_item_id'));
        $lockRows($known);
        $allocations = $allocationsOf()->lockForUpdate()->get(['purchase_receipt_item_id', 'created_at']);
        $lockRows($allocations->pluck('purchase_receipt_item_id')->diff($known));
        $rowIds = $allocations->pluck('purchase_receipt_item_id')->merge($lines->pluck('purchase_receipt_item_id'))->filter()->unique()->values()->all();

        $assets = Asset::withoutGlobalScope('branch')->alive()
            ->where(fn (Builder $query) => $query->whereIn('purchase_invoice_item_id', $lineIds)->orWhereIn('purchase_receipt_item_id', $rowIds))
            ->orderBy('id')->lockForUpdate()->get();

        // Nilai aset yang sudah diajukan tidak diubah lagi: faktur ini ikut membentuknya bila asetnya tertaut ke barisnya,
        // atau alokasinya sudah ada saat aset diajukan (tautan hanya menunjuk faktur pertama).
        $blocking = $assets->reject(fn (Asset $asset) => $this->isDraft($asset))->filter(fn (Asset $asset) => \in_array($asset->purchase_invoice_item_id, $lineIds, true)
            || $allocations->contains(fn (object $record) => $record->purchase_receipt_item_id === $asset->purchase_receipt_item_id
                && ($asset->submitted_at === null || Carbon::parse($record->created_at)->lte($asset->submitted_at))));
        if ($blocking->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => __('finances/purchaseInvoice.validation.cancel_blocked_by_assets', ['assets' => $blocking->pluck('code')->implode(', ')])]);
        }

        // Di transaksi yang sama, bukan menunggu job: aset draft tidak boleh sempat diajukan atas faktur batal.
        foreach ($assets->whereNull('purchase_receipt_item_id')->filter(fn (Asset $asset) => $this->isDraft($asset)) as $asset) {
            $asset->update(['status' => [FormStatus::CANCELED]]);
        }
    }

    /**
     * Retur dibatalkan (Requirement 2.4): aset draft yang dikurangi ditambah kembali, sisanya menjadi aset draft baru.
     *
     * @param  array<string, int>  $reduced  jejak `reduceDrafts`
     * @param  float  $quantity  unit yang diretur dokumen itu, satuan baris asal
     */
    public function restore(PurchaseReceiptItem|PurchaseInvoiceItem $row, array $reduced, float $quantity): void {
        $item = $row->item?->item;
        if ($item === null || (! $item->is_fixed_asset && $reduced === [])) {
            return;
        }

        $column = $row instanceof PurchaseReceiptItem ? 'purchase_receipt_item_id' : 'purchase_invoice_item_id';
        $any    = Asset::withoutGlobalScope('branch')->withTrashed()->where($column, $row->id)
            ->when($row instanceof PurchaseInvoiceItem, fn (Builder $query) => $query->whereNull('purchase_receipt_item_id'))
            ->lockForUpdate()->exists();
        if (! $any) {
            // Penerimaan: belum ada aset sama sekali (diretur habis sebelum job berjalan), buat seluruh unit bersih. Faktur
            // tanpa aset langsung tidak punya apa pun untuk dipulihkan (ditagih lewat penerimaan, atau job belum jalan).
            if ($row instanceof PurchaseReceiptItem) {
                $this->createDraft($row, $item, $this->netUnits($row), $row->netQuantity());
            } elseif ($this->isDirectInvoiceLine($row) && ! $this->hasBillableReceipt($row)) {
                // Job melewatinya karena sudah diretur habis.
                $this->createInvoiceDraft($row, $item, $this->netUnits($row));
                $this->revalueInvoiceDrafts($row);
            }

            return;
        }

        // Retur pecahan tidak selalu mengurangi unit: pemulihan tidak boleh melewati unit bersih.
        $left = (int) ceil($quantity - self::EPSILON);
        $room = $this->netUnits($row) - (int) $this->aliveAssets($row)->lockForUpdate()->get()->sum('asset_quantity');
        foreach ($reduced as $assetId => $taken) {
            $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->find($assetId);
            $taken = min((int) $taken, $left, $room);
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
            $room -= $taken;
        }

        $shortfall = min($left, $room);
        if ($shortfall > 0) {
            if ($row instanceof PurchaseReceiptItem) {
                $this->createDraft($row, $item, $shortfall);
            } else {
                $this->createInvoiceDraft($row, $item, $shortfall);
            }
        }
        if ($row instanceof PurchaseInvoiceItem) {
            $this->revalueInvoiceDrafts($row);
        }
    }

    private function hasBillableReceipt(PurchaseInvoiceItem $line): bool {
        $valuation = app(AssetPurchaseValuation::class);

        return $valuation->hasBillableRows($valuation->orderItemId($line), $line->purchase_receipt_item_id);
    }

    /**
     * Aset draft otomatis dari baris penerimaan, bernilai taksiran pesanan.
     *
     * @param  float|null  $quantity  qty yang dinilai, satuan penerimaan (bisa pecahan); null = sebanyak unitnya
     */
    public function createDraft(PurchaseReceiptItem $row, Item $item, int $units, ?float $quantity = null): void {
        if ($units <= 0) {
            return;
        }
        $amount = app(AssetPurchaseValuation::class)->estimate($row, $quantity ?? min((float) $units, $row->netQuantity()));

        $this->create($item, $units, [
            'purchase_date'            => $row->purchaseReceipt?->received_date,
            'net_purchase_amount'      => $amount,
            'gross_purchase_amount'    => $amount,
            'purchase_receipt_id'      => $row->purchase_receipt_id,
            'purchase_receipt_item_id' => $row->id,
        ]);
    }

    /** Aset draft otomatis dari baris faktur tanpa penerimaan, bernilai seluruh baris. */
    public function createInvoiceDraft(PurchaseInvoiceItem $line, Item $item, int $units): void {
        if ($units <= 0) {
            return;
        }
        $invoice = $line->purchaseInvoice;

        $this->create($item, $units, [
            'purchase_date'            => $invoice?->posting_date,
            'net_purchase_amount'      => $line->toBaseAmount($line->basic_amount, $invoice),
            'gross_purchase_amount'    => app(PurchaseItemAcquisitionCost::class)->of($line),
            'purchase_invoice_id'      => $line->purchase_invoice_id,
            'purchase_invoice_item_id' => $line->id,
        ]);
    }

    /**
     * Nilai aset draft langsung mengikuti unit bersih: nilai baris x qty bersih / qty, dibagi menurut unit tiap aset. Aset
     * penerimaan dinilai ulang oleh `RecalculateAssetPurchaseValuationJob`, aset langsung tidak punya alokasi.
     */
    public function revalueInvoiceDrafts(PurchaseInvoiceItem $line): void {
        $units = $this->netUnits($line);
        if ($units === 0 || (float) $line->quantity <= 0) {
            return;
        }
        $invoice = $line->purchaseInvoice()->withoutGlobalScope('branch')->first();
        $share   = $line->netQuantity() / (float) $line->quantity / $units;
        $net     = $line->toBaseAmount($line->basic_amount, $invoice) * $share;
        $gross   = app(PurchaseItemAcquisitionCost::class)->of($line) * $share;

        // Pembulatan sama dengan `AssetPurchaseValuation::applyToRow`: sisanya ke aset terakhir bila draft memegang semua unit.
        $drafts = $this->aliveAssets($line)->latest()->orderByDesc('id')->lockForUpdate()->get()
            ->filter(fn (Asset $asset) => $this->isDraft($asset))->values();
        $coversLine     = $drafts->sum('asset_quantity') >= $units;
        $remainingNet   = $net * $units;
        $remainingGross = $gross * $units;

        foreach ($drafts as $index => $asset) {
            $takesRemainder = $coversLine && $index === $drafts->count() - 1;
            $assetNet       = round($takesRemainder ? $remainingNet : $net * (int) $asset->asset_quantity, 2);
            $assetGross     = round($takesRemainder ? $remainingGross : $gross * (int) $asset->asset_quantity, 2);
            $remainingNet -= $assetNet;
            $remainingGross -= $assetGross;
            $asset->update(['net_purchase_amount' => $assetNet, 'gross_purchase_amount' => $assetGross]);
        }
    }

    /**
     * @param  array<string, mixed>  $purchase
     */
    private function create(Item $item, int $units, array $purchase): void {
        $asset = app(AssetService::class)->create([
            'asset_name'        => $item->name,
            'asset_category_id' => $item->asset_category_id,
            'asset_location_id' => null,
            'item_id'           => $item->id,
            'asset_quantity'    => $units,
            // Asset ala jalur otomatis merepresentasikan batch yang belum
            // dipisah (bisa di-split manual belakangan via AssetService::split()) --
            // selalu boleh multi-quantity, spec asset-category-simplification
            // (Requirement 2) tidak bermaksud membatasi jalur ini.
            'allow_bulk_quantity' => true,
            ...$purchase,
        ]);
        // Tautan baris penerimaan mengisi seluruh unit bersih (untuk form); jalur ini bisa membuat sebagian saja.
        if ((int) $asset->asset_quantity !== $units) {
            $asset->update(['asset_quantity' => $units]);
        }
    }

    /**
     * Aset hidup dari baris ini, semua cabang.
     *
     * @return Builder<Asset>
     */
    private function aliveAssets(PurchaseReceiptItem|PurchaseInvoiceItem $row): Builder {
        $query = Asset::withoutGlobalScope('branch')->alive();

        return $row instanceof PurchaseReceiptItem
            ? $query->where('purchase_receipt_item_id', $row->id)
            : $query->whereNull('purchase_receipt_item_id')->where('purchase_invoice_item_id', $row->id);
    }

    private function isDraft(Asset $asset): bool {
        return \in_array(FormStatus::DRAFT, (array) $asset->status, true);
    }
}
