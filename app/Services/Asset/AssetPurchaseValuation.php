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
        // Barang pengganti memakai harga baris pesanan yang digantikan (keputusan pemilik produk 31 Desember 2026).
        $poItem = $row->purchaseOrderItem ?? $row->replacesPurchaseOrderItem;
        // Harga PO per satuan PO; `$units` dalam satuan penerimaan.
        $quantity   = (float) $row->quantity;
        $orderUnits = $quantity > 0 ? $this->capacity($row) * $units / $quantity / (float) ($poItem?->conversion_factor ?: 1) : 0.0;
        $amount     = (float) ($poItem?->rate ?? 0) * $orderUnits;
        $order      = $poItem?->purchaseOrder()->withoutGlobalScope('branch')->first();
        $poFx       = $order === null ? null : DocumentFxScaler::fromDocument($order);

        return $poFx === null ? $amount : $poFx->base($amount);
    }

    /**
     * Terapkan alokasi sesudah faktur disetujui. False bila tidak ada penerimaan yang bisa ditagih: faktur membuat asetnya
     * sendiri. Kelebihan atas unit diterima menunggu penerimaan berikutnya.
     */
    public function applyInvoiceLine(PurchaseInvoiceItem $invoiceItem, ?string $orderItemId): bool {
        $rows = $this->lockRows($orderItemId, $invoiceItem->purchase_receipt_item_id);
        // Job persetujuan bisa berjalan sesudah fakturnya dibatalkan: faktur batal tidak boleh hidup lagi di aset.
        if ($this->isCanceled($invoiceItem->purchase_invoice_id)) {
            return true;
        }
        $allocations = $this->allocate($rows, $invoiceItem, persist: true);

        foreach ($rows as $row) {
            if (($allocations[$row->id] ?? []) !== []) {
                $this->applyToRow($row, $allocations[$row->id]);
            }
        }

        return $this->eligibleRows($rows)->isNotEmpty();
    }

    /** Adakah penerimaan berlaku yang bisa ditagih (faktur yang punya tidak membuat aset sendiri). */
    public function hasBillableRows(?string $orderItemId, ?string $receiptItemId): bool {
        return $this->eligibleRows($this->rowsFor($orderItemId, $receiptItemId))->isNotEmpty();
    }

    /** Job penerimaan mengambil kunci yang sama dengan job faktur sebelum menyentuh aset, supaya tidak deadlock. */
    public function lockForReceipt(PurchaseReceiptItem $receiptItem): void {
        $this->lockRows($receiptItem->purchase_order_item_id ?? $receiptItem->replaces_purchase_order_item_id, $receiptItem->id);
    }

    /** Penerimaan yang asetnya baru dibuat menerima sisa unit faktur yang sudah disetujui. */
    public function applyReceiptRow(PurchaseReceiptItem $receiptItem, bool $revalue = false): void {
        $rows        = $this->lockRows($receiptItem->purchase_order_item_id ?? $receiptItem->replaces_purchase_order_item_id, $receiptItem->id);
        $allocations = $this->allocate($rows, persist: true);

        foreach ($rows as $row) {
            $allocation = $allocations[$row->id] ?? [];
            // Aset yang membawa tautan faktur (salinan revisi) juga dinilai ulang walau alokasinya kosong.
            if ($allocation !== [] || ($row->id === $receiptItem->id
                && ($revalue || $this->assetsOfRow($row)->alive()->whereNotNull('purchase_invoice_id')->exists()))) {
                $this->applyToRow($row, $allocation);
            }
        }
    }

    /**
     * Faktur dibatalkan: hitung ulang dari faktur tersisa; tanpa faktur, aset draft kembali ke taksiran pesanan. Dipanggil
     * di luar transaksi: tiap transaksi di sini harus dibuka oleh kunci baris PO, sebelum bacaan biasa apa pun.
     */
    public function recalculateForInvoice(string $invoiceId): void {
        // Hanya baris aset: faktur barang lain tidak boleh menulis alokasi. Flag bisa dimatikan sesudah asetnya ada, jadi
        // catatan alokasi atau aset tertaut juga dihitung.
        $lines = PurchaseInvoiceItem::query()->with('item.item')->where('purchase_invoice_id', $invoiceId)
            ->orderBy('purchase_order_item_id')->orderBy('id')->get()
            ->filter(fn (PurchaseInvoiceItem $line) => $line->item?->item?->is_fixed_asset
                || DB::table('asset_purchase_allocations')->where('purchase_invoice_item_id', $line->id)->exists()
                || Asset::withoutGlobalScope('branch')->where('purchase_invoice_item_id', $line->id)->exists());

        foreach ($lines as $line) {
            $orderItemId = $this->orderItemId($line);

            DB::transaction(function () use ($line, $orderItemId, $invoiceId): void {
                $rows = $this->lockRows($orderItemId, $line->purchase_receipt_item_id);
                // Dibaca sebelum `allocate` membuang catatan faktur batal ini.
                $billed      = DB::table('asset_purchase_allocations')->where('purchase_invoice_item_id', $line->id)->pluck('purchase_receipt_item_id')->all();
                $allocations = $this->allocate($rows, persist: true);

                foreach ($rows as $row) {
                    $allocation = $allocations[$row->id] ?? [];
                    if ($allocation !== [] || \in_array($row->id, $billed, true)
                        || $this->assetsOfRow($row)->where('purchase_invoice_id', $invoiceId)->exists()) {
                        $this->applyToRow($row, $allocation);
                    }
                }
            }, attempts: 3);
        }
    }

    /** Revisi aset langsung memakai alokasi baris penerimaannya dan mengambil unit faktur yang menunggu. */
    public function recalculateForReceiptItem(string $receiptItemId): void {
        $receiptItem = PurchaseReceiptItem::find($receiptItemId);
        if ($receiptItem === null) {
            return;
        }

        DB::transaction(function () use ($receiptItem): void {
            // Sesudah retur penerimaan atau revisi aset: baris ini dinilai ulang walau tanpa alokasi.
            $this->applyReceiptRow($receiptItem, revalue: true);
        }, attempts: 3);
    }

    /**
     * Bagian nilai satu aset yang baru ditautkan ke baris faktur lewat form.
     *
     * @return array{0: float, 1: float} net, gross
     */
    public function shareFor(PurchaseReceiptItem $row, PurchaseInvoiceItem $invoiceItem, float $quantity): array {
        $rows = $this->rowsFor($this->orderItemId($invoiceItem), $invoiceItem->purchase_receipt_item_id)
            ->keyBy('id')->put($row->id, $row)->values();
        $allocation    = $this->allocate($rows, $invoiceItem, $row->id)[$row->id] ?? [];
        [$net, $gross] = $this->rowValue($row, $allocation);
        $ratio         = min(1, $quantity / max(1, app(AssetPurchaseReturn::class)->netUnits($row)));

        return [round($net * $ratio, 2), round($gross * $ratio, 2)];
    }

    /**
     * Urutan kunci sama dengan persetujuan faktur: baris PO, baris penerimaan (urut id), baru aset.
     *
     * @return Collection<int, PurchaseReceiptItem>
     */
    private function lockRows(?string $orderItemId, ?string $receiptItemId): Collection {
        // Kunci harus mendahului bacaan biasa pertama; tanpa baris PO, baris penerimaannya yang dikunci lebih dulu.
        if ($orderItemId) {
            PurchaseOrderItem::query()->whereKey($orderItemId)->lockForUpdate()->get(['id']);
        } elseif ($receiptItemId) {
            PurchaseReceiptItem::query()->whereKey($receiptItemId)->lockForUpdate()->get(['id']);
        }
        $rows = $this->rowsFor($orderItemId, $receiptItemId);
        PurchaseReceiptItem::query()->whereKey($rows->pluck('id')->all())->orderBy('id')->lockForUpdate()->get(['id']);

        return $rows;
    }

    public function orderItemId(PurchaseInvoiceItem $invoiceItem): ?string {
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
            ->filter(fn (PurchaseReceiptItem $row) => $this->isBillableRow($row))
            ->sortBy(fn (PurchaseReceiptItem $row) => [
                (string) ($row->purchaseReceipt->received_date ?? $row->purchaseReceipt->date),
                $row->id,
            ])
            ->values()
            ->toBase();
    }

    /**
     * Penerimaan yang semua asetnya batal/ditolak/dihapus dilewati. Bila tidak ada yang lain, aset batal/ditolak dipakai.
     *
     * @param  Collection<int, PurchaseReceiptItem>  $rows
     * @return Collection<int, PurchaseReceiptItem>
     */
    private function eligibleRows(Collection $rows): Collection {
        $eligible = $rows->filter(fn (PurchaseReceiptItem $row) => ! $this->assetsOfRow($row)->withTrashed()->exists()
            || $this->assetsOfRow($row)->alive()->exists());

        return $eligible->isEmpty() ? $rows->filter(fn (PurchaseReceiptItem $row) => $this->assetsOfRow($row)->exists()) : $eligible;
    }

    /** Unit stok baris pesanan yang dipenuhi baris penerimaan; barang pengganti memakai `replaced_quantity`. */
    private function capacity(PurchaseReceiptItem $row): float {
        if ($row->purchase_order_item_id === null && (float) $row->replaced_quantity > 0) {
            return (float) $row->replaced_quantity * (float) ($row->replacesPurchaseOrderItem?->conversion_factor ?: 1);
        }

        return (float) $row->quantity * (float) ($row->conversion_factor ?: 1);
    }

    /**
     * @param  Collection<int, PurchaseReceiptItem>  $rows
     * @return array<string, list<Allocation>> per id baris penerimaan
     */
    private function allocate(Collection $rows, ?PurchaseInvoiceItem $current = null, ?string $preferredRowId = null, bool $persist = false): array {
        if ($rows->isEmpty()) {
            return [];
        }
        // Semua baris dipakai untuk baris faktur yang menunjuknya; hanya yang eligible menerima unit lain dan nilai.
        $all        = $rows->keyBy('id');
        $eligible   = $this->eligibleRows($rows)->values();
        $rowIds     = $all->keys()->all();
        $orderItems = $all->values()->map(fn (PurchaseReceiptItem $row) => $row->purchase_order_item_id ?? $row->replaces_purchase_order_item_id)
            ->filter()->unique()->all();

        $lines = PurchaseInvoiceItem::query()->with(['purchaseInvoice' => fn ($q) => $q->withoutGlobalScope('branch')])
            ->where(fn ($q) => $q->whereIn('purchase_receipt_item_id', $rowIds)
                ->orWhere(fn ($byOrder) => $byOrder->whereNull('purchase_receipt_item_id')->whereIn('purchase_order_item_id', $orderItems)))
            ->get()
            ->filter(fn (PurchaseInvoiceItem $line) => $line->id === $current?->id || ($line->purchaseInvoice !== null
                && $line->purchaseInvoice->return_against_id === null && $this->isEffective($line->purchaseInvoice->status)))
            // Faktur yang sudah punya aset sendiri (faktur tanpa penerimaan) tidak menagih penerimaan.
            ->reject(fn (PurchaseInvoiceItem $line) => Asset::withoutGlobalScope('branch')->alive()
                ->whereNull('purchase_receipt_item_id')->where('purchase_invoice_item_id', $line->id)->exists())
            ->sortBy(fn (PurchaseInvoiceItem $line) => [(string) $line->purchaseInvoice->date, $line->id])
            ->values()
            ->keyBy('id');

        // Jumlah dihitung dalam satuan stok, supaya satuan faktur dan penerimaan boleh berbeda.
        $factor = fn ($item): float => (float) ($item->conversion_factor ?: 1);
        // Dimuat juga per baris faktur: unit yang tercatat di penerimaan yang asetnya batal tetap terpakai.
        $records = DB::table('asset_purchase_allocations')
            ->where(fn ($q) => $q->whereIn('purchase_receipt_item_id', $rowIds)->orWhereIn('purchase_invoice_item_id', $lines->keys()->all()))
            ->orderBy('id')
            ->get();
        $outside = $records->pluck('purchase_receipt_item_id')->diff($rowIds)->unique()->values();
        $gone    = $outside->diff(PurchaseReceiptItem::query()->with(['purchaseReceipt' => fn ($q) => $q->withoutGlobalScope('branch')])
            ->whereKey($outside->all())->get()->filter(fn (PurchaseReceiptItem $row) => $this->isBillableRow($row))->pluck('id'));
        // Catatan faktur atau penerimaan yang tidak berlaku lagi dibuang: unitnya kembali bebas.
        $stale = $records->filter(fn (object $record) => ! $lines->has($record->purchase_invoice_item_id)
            || $gone->contains($record->purchase_receipt_item_id));
        $records = $records->diffKeys($stale);
        if ($persist && $stale->isNotEmpty()) {
            DB::table('asset_purchase_allocations')->whereIn('id', $stale->pluck('id')->all())->delete();
        }

        // Baris tanpa PO yang menunjuk barang pengganti bersatuan barang pengganti; diubah ke unit pesanan.
        $lineUnits = $lines->map(function (PurchaseInvoiceItem $line) use ($all, $factor): float {
            $units = (float) $line->quantity * $factor($line);
            $row   = $line->purchase_order_item_id ? null : $all->get($line->purchase_receipt_item_id);
            $own   = $row ? (float) $row->quantity * $factor($row) : 0.0;

            return $own > 0 ? $units * $this->capacity($row) / $own : $units;
        })->all();
        // Unit yang diretur (penerimaan atau faktur) tidak lagi menampung atau ditagih. Harga per unit tetap dari qty asli.
        $capacity = $all->map(fn (PurchaseReceiptItem $row) => (float) $row->quantity > 0 ? $this->capacity($row) * $row->netQuantity() / (float) $row->quantity : 0.0)->all();
        $open     = $lines->map(fn (PurchaseInvoiceItem $line): float => (float) $line->quantity > 0
            ? $lineUnits[$line->id] * max(0.0, (float) $line->quantity - (float) $line->returned_quantity) / (float) $line->quantity
            : 0.0)->all();
        $records = $this->trimRecords($records, $all->keys()->all(), $open, $capacity, $persist);
        /** @var array<string, array<string, float>> $taken unit stok per baris faktur per baris penerimaan */
        $taken = [];
        foreach ($records as $record) {
            $taken[$record->purchase_invoice_item_id][$record->purchase_receipt_item_id] = (float) $record->units;
            if (isset($capacity[$record->purchase_receipt_item_id])) {
                $capacity[$record->purchase_receipt_item_id] -= (float) $record->units;
            }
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
            foreach ($eligible->whereIn('id', $linkedRows) as $row) {
                $take($line->id, $row->id);
            }
        }
        // Termasuk kelebihan baris faktur yang terikat satu penerimaan: masuk FIFO, tanpa aset baru.
        foreach ($lines as $line) {
            foreach ($eligible as $row) {
                $take($line->id, $row->id);
            }
        }

        if ($persist) {
            $write = [];
            foreach ($new as $lineId => $perRow) {
                foreach ($perRow as $rowId => $units) {
                    $write[] = ['purchase_invoice_item_id' => $lineId, 'purchase_receipt_item_id' => $rowId, 'units' => $units, 'created_at' => now(), 'updated_at' => now()];
                }
            }
            // Satu pernyataan: pemeriksaan "sudah ada" terpisah bisa membaca snapshot lama dan menabrak kunci unik.
            DB::table('asset_purchase_allocations')->upsert($write, ['purchase_invoice_item_id', 'purchase_receipt_item_id'], ['units', 'updated_at']);
        }

        $allocations = [];
        foreach ($taken as $lineId => $perRow) {
            $line  = $lines->get($lineId);
            $total = $lineUnits[$lineId];
            $net   = $line->toBaseAmount($line->basic_amount, $line->purchaseInvoice);
            $gross = app(PurchaseItemAcquisitionCost::class)->of($line);
            $done  = 0.0;
            // Pembulatan kumulatif: jumlah seluruh bagian sama persis dengan nilai barisnya.
            foreach ($perRow as $rowId => $units) {
                $before = $done / $total;
                $done += $units;
                $after = $done / $total;
                $row   = $eligible->firstWhere('id', $rowId);
                if ($row === null) {
                    continue;
                }
                $allocations[$rowId][] = [
                    'line'  => $line,
                    'units' => $units / $this->capacity($row) * (float) $row->quantity,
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
     * Pangkas catatan alokasi yang melebihi unit tertagih baris faktur atau unit bersih penerimaan, mulai dari penerimaan
     * terakhir.
     *
     * @param  Collection<int, object>  $records
     * @param  list<string>  $rowIds  urut FIFO
     * @param  array<string, float>  $lineRoom
     * @param  array<string, float>  $rowRoom
     * @return Collection<int, object>
     */
    private function trimRecords(Collection $records, array $rowIds, array $lineRoom, array $rowRoom, bool $persist): Collection {
        $position = array_flip($rowIds);

        return $records->sortBy(fn (object $record): int => $position[$record->purchase_receipt_item_id] ?? -1)
            ->map(function (object $record) use (&$lineRoom, &$rowRoom, $persist): ?object {
                $recorded = (float) $record->units;
                $units    = max(0.0, min(
                    $recorded,
                    $lineRoom[$record->purchase_invoice_item_id] ?? 0.0,
                    $rowRoom[$record->purchase_receipt_item_id] ?? $recorded,
                ));
                $lineRoom[$record->purchase_invoice_item_id] = ($lineRoom[$record->purchase_invoice_item_id] ?? 0.0) - $units;
                if (isset($rowRoom[$record->purchase_receipt_item_id])) {
                    $rowRoom[$record->purchase_receipt_item_id] -= $units;
                }

                if ($units <= 0.000001) {
                    if ($persist) {
                        DB::table('asset_purchase_allocations')->where('id', $record->id)->delete();
                    }

                    return null;
                }
                if ($recorded - $units > 0.000001) {
                    $record->units = $units;
                    if ($persist) {
                        DB::table('asset_purchase_allocations')->where('id', $record->id)->update(['units' => $units, 'updated_at' => now()]);
                    }
                }

                return $record;
            })
            ->filter()
            ->values();
    }

    /**
     * @param  list<Allocation>  $allocation
     * @return array{0: float, 1: float} net, gross seluruh baris penerimaan
     */
    private function rowValue(PurchaseReceiptItem $row, array $allocation): array {
        $unbilled = max(0.0, $row->netQuantity() - array_sum(array_column($allocation, 'units')));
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
        if ($pieces->isEmpty() && $row->netQuantity() > 0 && ! $this->assetsOfRow($row)->alive()->exists()) {
            $pieces = $this->assetsOfRow($row)->whereNull('purchase_invoice_id')->latest()->orderByDesc('id')->limit(1)->get();
        }

        [$net, $gross]  = $this->rowValue($row, $allocation);
        $received       = max(1, app(AssetPurchaseReturn::class)->netUnits($row));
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

    private function isBillableRow(PurchaseReceiptItem $row): bool {
        return $row->purchaseReceipt !== null && $row->purchaseReceipt->return_against_id === null
            && $this->isEffective($row->purchaseReceipt->status);
    }

    /** Dokumen yang efeknya berlaku: bukan draft, menunggu persetujuan, ditolak, atau batal. */
    public function isEffective(mixed $status): bool {
        return array_filter((array) $status, fn (FormStatus $value) => \in_array($value, [
            FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED,
        ], true)) === [];
    }

    private function isCanceled(string $invoiceId): bool {
        return PurchaseInvoice::query()->withoutGlobalScope('branch')->whereKey($invoiceId)
            ->whereJsonContains('status', FormStatus::CANCELED->value)->exists();
    }

    private function isVoided(?string $invoiceId): bool {
        return $invoiceId !== null && PurchaseInvoice::query()->withoutGlobalScope('branch')->whereKey($invoiceId)
            ->where(fn ($q) => $q->whereJsonContains('status', FormStatus::CANCELED->value)
                ->orWhereJsonContains('status', FormStatus::REJECTED->value))
            ->exists();
    }
}
