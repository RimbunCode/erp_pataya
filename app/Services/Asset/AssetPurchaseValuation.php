<?php

namespace App\Services\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Accounting\PurchaseItemAcquisitionCost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Nilai aset dari penerimaan (spec asset-management-purchase-integration, Requirement 4; keputusan pemilik produk
 * 31 Desember 2026): unit yang sudah ditagih memakai harga faktur, sisanya taksiran harga pesanan. Selalu dihitung ulang
 * dari baris faktur yang berlaku, jadi aman diulang.
 *
 * Alokasi unit faktur ke baris penerimaan disimpan di `asset_purchase_allocations` dan dipakai ulang; hanya sisa unit
 * yang belum beralokasi yang dibagikan: baris penerimaan yang ditunjuk faktur, atau (jalur PO) baris yang asetnya sudah
 * ditautkan manual, lalu penerimaan paling awal yang belum tertagih (tanggal, lalu id).
 *
 * @phpstan-type Allocation array{line: PurchaseInvoiceItem, units: float, net: float, gross: float}
 */
class AssetPurchaseValuation {
    /** Taksiran sebelum faktur: harga PO, PO valas dikonversi ke mata uang dasar (keputusan 13 Desember 2026). */
    public function estimate(PurchaseReceiptItem $row, float $units): float {
        $poItem = $row->purchaseOrderItem;
        $amount = (float) ($poItem?->rate ?? 0) * $units;
        $poFx   = $poItem?->purchaseOrder === null ? null : DocumentFxScaler::fromDocument($poItem->purchaseOrder);

        return $poFx === null ? $amount : $poFx->base($amount);
    }

    /**
     * Terapkan alokasi sesudah faktur disetujui. False bila baris faktur ini tidak mendapat satu pun unit diterima:
     * faktur membuat asetnya sendiri.
     */
    public function applyInvoiceLine(PurchaseInvoiceItem $invoiceItem): bool {
        $rows        = $this->lockRows($this->orderItemId($invoiceItem), $invoiceItem->purchase_receipt_item_id);
        $allocations = $this->allocate($rows, $invoiceItem, persist: true);
        $covered     = false;

        foreach ($rows as $row) {
            $allocation = $allocations[$row->id] ?? [];
            if ($allocation !== []) {
                $this->applyToRow($row, $allocation);
                $covered = $covered || \in_array($invoiceItem->id, array_map(fn (array $part) => $part['line']->id, $allocation), true);
            }
        }

        return $covered;
    }

    /** Penerimaan yang asetnya baru dibuat menerima sisa unit faktur yang sudah disetujui. */
    public function applyReceiptRow(PurchaseReceiptItem $receiptItem): void {
        $rows       = $this->lockRows($receiptItem->purchase_order_item_id ?? $receiptItem->replaces_purchase_order_item_id, $receiptItem->id);
        $allocation = $this->allocate($rows, persist: true)[$receiptItem->id] ?? [];
        $row        = $rows->firstWhere('id', $receiptItem->id);

        if ($row && $allocation !== []) {
            $this->applyToRow($row, $allocation);
        }
    }

    /** Faktur dibatalkan: hitung ulang dari faktur tersisa; tanpa faktur, aset draft kembali ke taksiran pesanan. */
    public function recalculateForInvoice(PurchaseInvoice $invoice): void {
        $lines = PurchaseInvoiceItem::query()->where('purchase_invoice_id', $invoice->id)
            ->orderBy('purchase_order_item_id')->orderBy('id')->get();

        foreach ($lines as $line) {
            $rows = $this->lockRows($this->orderItemId($line), $line->purchase_receipt_item_id);
            // Dibaca sebelum alokasi ulang menghapus catatan faktur ini.
            $billed      = DB::table('asset_purchase_allocations')->where('purchase_invoice_item_id', $line->id)->pluck('purchase_receipt_item_id')->all();
            $allocations = $this->allocate($rows, persist: true);

            foreach ($rows as $row) {
                $allocation = $allocations[$row->id] ?? [];
                if ($allocation !== [] || \in_array($row->id, $billed, true)
                    || $this->assetsOfRow($row)->where('purchase_invoice_id', $invoice->id)->exists()) {
                    $this->applyToRow($row, $allocation);
                }
            }
        }
    }

    /**
     * Bagian nilai satu aset yang baru ditautkan ke baris faktur lewat form.
     *
     * @return array{0: float, 1: float} net, gross
     */
    public function shareFor(PurchaseReceiptItem $row, PurchaseInvoiceItem $invoiceItem, float $quantity): array {
        $rows          = $this->rowsFor($this->orderItemId($invoiceItem), $invoiceItem->purchase_receipt_item_id)
            ->keyBy('id')->put($row->id, $row)->values();
        $allocation    = $this->allocate($rows, $invoiceItem, $row->id)[$row->id] ?? [];
        [$net, $gross] = $this->rowValue($row, $allocation);
        $ratio         = min(1, $quantity / max(1, (int) $row->quantity));

        return [round($net * $ratio, 2), round($gross * $ratio, 2)];
    }

    /**
     * Urutan kunci sama dengan persetujuan faktur: baris PO, baris penerimaan (urut id), baru aset.
     *
     * @return Collection<int, PurchaseReceiptItem>
     */
    private function lockRows(?string $orderItemId, ?string $receiptItemId): Collection {
        if ($orderItemId) {
            PurchaseOrderItem::query()->whereKey($orderItemId)->lockForUpdate()->get(['id']);
        }
        $rows = $this->rowsFor($orderItemId, $receiptItemId);
        PurchaseReceiptItem::query()->whereKey($rows->pluck('id')->all())->orderBy('id')->lockForUpdate()->get(['id']);

        return $rows;
    }

    private function orderItemId(PurchaseInvoiceItem $invoiceItem): ?string {
        if ($invoiceItem->purchase_order_item_id) {
            return $invoiceItem->purchase_order_item_id;
        }
        $row = $invoiceItem->purchase_receipt_item_id ? PurchaseReceiptItem::find($invoiceItem->purchase_receipt_item_id) : null;

        return $row?->purchase_order_item_id ?? $row?->replaces_purchase_order_item_id;
    }

    /**
     * Baris penerimaan yang sudah disetujui (bukan retur) atas baris PO ini, urut FIFO.
     *
     * @return Collection<int, PurchaseReceiptItem>
     */
    private function rowsFor(?string $orderItemId, ?string $receiptItemId): Collection {
        if ($orderItemId === null && $receiptItemId === null) {
            return collect();
        }

        // Tanpa scope cabang: hasil penilaian tidak boleh bergantung pada cabang aktif pengguna yang memicunya.
        return PurchaseReceiptItem::query()->with(['purchaseReceipt' => fn ($q) => $q->withoutGlobalScope('branch')])
            ->where(fn ($q) => $orderItemId === null
                ? $q->whereKey($receiptItemId)
                : $q->where('purchase_order_item_id', $orderItemId)->orWhere('replaces_purchase_order_item_id', $orderItemId))
            ->get()
            ->filter(fn (PurchaseReceiptItem $row) => $row->purchaseReceipt !== null
                && $row->purchaseReceipt->return_against_id === null && $this->isEffective($row->purchaseReceipt->status))
            ->sortBy(fn (PurchaseReceiptItem $row) => [
                (string) ($row->purchaseReceipt->received_date ?? $row->purchaseReceipt->date),
                $row->id,
            ])
            ->values()
            ->toBase();
    }

    /**
     * @param  Collection<int, PurchaseReceiptItem>  $rows
     * @return array<string, list<Allocation>> per id baris penerimaan
     */
    private function allocate(Collection $rows, ?PurchaseInvoiceItem $current = null, ?string $preferredRowId = null, bool $persist = false): array {
        // Penerimaan yang semua asetnya batal/ditolak/dihapus dilewati. Bila tidak ada yang lain, aset batal/ditolak dipakai.
        $eligible = $rows->filter(fn (PurchaseReceiptItem $row) => ! $this->assetsOfRow($row)->withTrashed()->exists()
            || $this->assetsOfRow($row)->alive()->exists());
        $rows = $eligible->isEmpty() ? $rows->filter(fn (PurchaseReceiptItem $row) => $this->assetsOfRow($row)->exists()) : $eligible;
        if ($rows->isEmpty()) {
            return [];
        }
        $rows       = $rows->values();
        $rowIds     = $rows->pluck('id')->all();
        $orderItems = $rows->map(fn (PurchaseReceiptItem $row) => $row->purchase_order_item_id ?? $row->replaces_purchase_order_item_id)
            ->filter()->unique()->all();

        $lines = PurchaseInvoiceItem::query()->with(['purchaseInvoice' => fn ($q) => $q->withoutGlobalScope('branch')])
            ->where(fn ($q) => $q->whereIn('purchase_receipt_item_id', $rowIds)
                ->orWhere(fn ($byOrder) => $byOrder->whereNull('purchase_receipt_item_id')->whereIn('purchase_order_item_id', $orderItems)))
            ->get()
            ->filter(fn (PurchaseInvoiceItem $line) => $line->id === $current?->id || ($line->purchaseInvoice !== null
                && $line->purchaseInvoice->return_against_id === null && $this->isEffective($line->purchaseInvoice->status)))
            // Faktur yang sudah punya aset sendiri (faktur tanpa penerimaan) tidak menagih penerimaan.
            ->reject(fn (PurchaseInvoiceItem $line) => Asset::withoutGlobalScope('branch')
                ->whereNull('purchase_receipt_item_id')->where('purchase_invoice_item_id', $line->id)->exists())
            ->sortBy(fn (PurchaseInvoiceItem $line) => [(string) $line->purchaseInvoice->date, $line->id])
            ->values()
            ->keyBy('id');

        // Jumlah dihitung dalam satuan stok, supaya satuan faktur dan penerimaan boleh berbeda.
        $factor  = fn ($item): float => (float) ($item->conversion_factor ?: 1);
        $records = DB::table('asset_purchase_allocations')->whereIn('purchase_receipt_item_id', $rowIds)->orderBy('id')->get();
        // Catatan faktur yang tidak berlaku lagi dibuang: unitnya kembali bebas.
        $stale   = $records->reject(fn (object $record) => $lines->has($record->purchase_invoice_item_id));
        $records = $records->diffKeys($stale);
        if ($persist && $stale->isNotEmpty()) {
            DB::table('asset_purchase_allocations')->whereIn('id', $stale->pluck('id')->all())->delete();
        }

        $capacity = $rows->mapWithKeys(fn (PurchaseReceiptItem $row) => [$row->id => (float) $row->quantity * $factor($row)])->all();
        $open     = $lines->map(fn (PurchaseInvoiceItem $line) => (float) $line->quantity * $factor($line))->all();
        /** @var array<string, array<string, float>> $taken unit stok per baris faktur per baris penerimaan */
        $taken = [];
        foreach ($records as $record) {
            $taken[$record->purchase_invoice_item_id][$record->purchase_receipt_item_id] = (float) $record->units;
            $capacity[$record->purchase_receipt_item_id] -= (float) $record->units;
            $open[$record->purchase_invoice_item_id] -= (float) $record->units;
        }

        $new  = [];
        $take = function (string $lineId, string $rowId) use (&$open, &$capacity, &$taken, &$new): void {
            $units = min($open[$lineId], $capacity[$rowId] ?? 0);
            if ($units <= 0.000001) {
                return;
            }
            $taken[$lineId][$rowId] = ($taken[$lineId][$rowId] ?? 0) + $units;
            $new[$lineId][$rowId]   = $taken[$lineId][$rowId];
            $capacity[$rowId] -= $units;
            $open[$lineId] -= $units;
        };

        foreach ($lines as $line) {
            if ($line->purchase_receipt_item_id) {
                $take($line->id, $line->purchase_receipt_item_id);
            }
        }
        $byOrder = $lines->whereNull('purchase_receipt_item_id');
        $linked  = Asset::withoutGlobalScope('branch')->alive()
            ->whereIn('purchase_receipt_item_id', $rowIds)->whereNotNull('purchase_invoice_item_id')
            ->get(['id', 'purchase_receipt_item_id', 'purchase_invoice_item_id']);
        foreach ($byOrder as $line) {
            $linkedRows = $linked->where('purchase_invoice_item_id', $line->id)->pluck('purchase_receipt_item_id')->all();
            if ($line->id === $current?->id && $preferredRowId) {
                $linkedRows[] = $preferredRowId;
            }
            foreach ($rows->whereIn('id', $linkedRows) as $row) {
                $take($line->id, $row->id);
            }
        }
        foreach ($byOrder as $line) {
            foreach ($rows as $row) {
                $take($line->id, $row->id);
            }
        }

        if ($persist) {
            foreach ($new as $lineId => $perRow) {
                foreach ($perRow as $rowId => $units) {
                    DB::table('asset_purchase_allocations')->updateOrInsert(
                        ['purchase_invoice_item_id' => $lineId, 'purchase_receipt_item_id' => $rowId],
                        ['units' => $units, 'created_at' => now(), 'updated_at' => now()],
                    );
                }
            }
        }

        $allocations = [];
        foreach ($taken as $lineId => $perRow) {
            $line      = $lines->get($lineId);
            $lineUnits = (float) $line->quantity * $factor($line);
            $net       = $line->toBaseAmount($line->basic_amount, $line->purchaseInvoice);
            $gross     = app(PurchaseItemAcquisitionCost::class)->of($line);
            $done      = 0.0;
            // Pembulatan kumulatif: jumlah seluruh bagian sama persis dengan nilai barisnya.
            foreach ($perRow as $rowId => $units) {
                $before = $done / $lineUnits;
                $done += $units;
                $after                 = $done / $lineUnits;
                $allocations[$rowId][] = [
                    'line'  => $line,
                    'units' => $units / $factor($rows->firstWhere('id', $rowId)),
                    'net'   => round($net * $after, 2) - round($net * $before, 2),
                    'gross' => round($gross * $after, 2) - round($gross * $before, 2),
                ];
            }
        }
        // Urutan faktur (tanggal, id) menentukan tautan aset: faktur pertama.
        $position = array_flip($lines->keys()->all());
        foreach ($allocations as &$parts) {
            usort($parts, fn (array $a, array $b) => $position[$a['line']->id] <=> $position[$b['line']->id]);
        }

        return $allocations;
    }

    /**
     * @param  list<Allocation>  $allocation
     * @return array{0: float, 1: float} net, gross seluruh baris penerimaan
     */
    private function rowValue(PurchaseReceiptItem $row, array $allocation): array {
        $unbilled = max(0.0, (float) $row->quantity - array_sum(array_column($allocation, 'units')));
        $estimate = $unbilled > 0.000001 ? round($this->estimate($row, $unbilled), 2) : 0.0;

        return [
            array_sum(array_column($allocation, 'net')) + $estimate,
            array_sum(array_column($allocation, 'gross')) + $estimate,
        ];
    }

    /**
     * Hanya aset draft yang diubah (yang sudah diajukan dikoreksi lewat Asset Value Adjustment). Pecahan mendapat
     * `asset_quantity` / qty diterima; bagian pecahan batal tidak dialihkan.
     *
     * @param  list<Allocation>  $allocation
     */
    private function applyToRow(PurchaseReceiptItem $row, array $allocation): void {
        $pieces = $this->assetsOfRow($row)->alive()->whereJsonContains('status', FormStatus::DRAFT->value)
            ->latest()->orderByDesc('id')->lockForUpdate()->get()
            ->unique(fn (Asset $piece) => $piece->amended_from_id ?? $piece->id)
            ->values();
        // Tanpa aset aktif sama sekali: aset batal/ditolak yang belum tertaut tetap diisi.
        if ($pieces->isEmpty() && ! $this->assetsOfRow($row)->alive()->exists()) {
            $pieces = $this->assetsOfRow($row)->whereNull('purchase_invoice_id')->latest()->orderByDesc('id')->limit(1)->get();
        }

        [$net, $gross]  = $this->rowValue($row, $allocation);
        $received       = max(1, (int) $row->quantity);
        $coversRow      = $pieces->sum('asset_quantity') >= $received;
        $remainingNet   = $net;
        $remainingGross = $gross;
        $first          = $allocation[0]['line'] ?? null;

        foreach ($pieces as $index => $piece) {
            $takesRemainder = $coversRow && $index === $pieces->count() - 1;
            $ratio          = min(1, (float) $piece->asset_quantity / $received);
            $pieceNet       = round($takesRemainder ? $remainingNet : $net * $ratio, 2);
            $pieceGross     = round($takesRemainder ? $remainingGross : $gross * $ratio, 2);
            $remainingNet -= $pieceNet;
            $remainingGross -= $pieceGross;

            $piece->fill(['net_purchase_amount' => $pieceNet, 'gross_purchase_amount' => $pieceGross]);

            // Tautan hanya satu: faktur pertama dipertahankan selama masih berlaku atau masih draft.
            $released = $this->isVoided($piece->purchase_invoice_id);
            if ($piece->purchase_invoice_item_id === null || $released) {
                $keepsDate = $pieces->count() > 1 && $piece->purchase_date !== null;
                $piece->fill([
                    'purchase_invoice_id'      => $first?->purchase_invoice_id,
                    'purchase_invoice_item_id' => $first?->id,
                ]);
                if (! $keepsDate) {
                    $piece->purchase_date = $first?->purchaseInvoice?->date ?? $row->purchaseReceipt?->received_date ?? $piece->purchase_date;
                }
            }

            $piece->save();
        }
    }

    private function assetsOfRow(PurchaseReceiptItem $row): Builder {
        return Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $row->id);
    }

    /** Dokumen yang efeknya berlaku: bukan draft, menunggu persetujuan, ditolak, atau batal. */
    private function isEffective(mixed $status): bool {
        return array_filter((array) $status, fn (FormStatus $value) => \in_array($value, [
            FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED,
        ], true)) === [];
    }

    private function isVoided(?string $invoiceId): bool {
        return $invoiceId !== null && PurchaseInvoice::query()->withoutGlobalScope('branch')->whereKey($invoiceId)
            ->where(fn ($q) => $q->whereJsonContains('status', FormStatus::CANCELED->value)
                ->orWhereJsonContains('status', FormStatus::REJECTED->value))
            ->exists();
    }
}
