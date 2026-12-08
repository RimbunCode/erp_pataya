<?php

namespace App\Services\Finances\Returns;

use App\Enums\FormStatus;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Finances\Settlement\PaymentStatusResolver;
use App\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Mengembalikan efek retur Sales/Purchase Invoice pada dokumen lain saat retur dibatalkan, kebalikan simetris dari
 * `onApproved`:
 * - `returned_quantity` baris faktur asal dikurangi sebesar kuantitas baris retur (agar dapat diretur lagi);
 * - `billed_quantity` baris SO/PO Item yang ditunjuk baris retur ditambah kembali (persetujuan retur menguranginya lewat
 *   listener `UpdateSalesOrderItemBilling`/`UpdatePurchaseOrderItemBilling`), dan untuk retur Purchase Invoice di luar PO
 *   `billed_quantity` baris Purchase Receipt (`PurchaseInvoiceService::reverseReceiptBilling`), tanpa batas atas sehingga
 *   over-bill yang sah tidak hilang, tetapi pembatalan ditolak lebih dulu bila hasilnya melewati toleransi kelebihan tagih
 *   yang berlaku (`assertCancelWithinBillingTolerance`, keputusan pemilik produk 8 Desember 2026);
 * - status pembayaran faktur asal dihitung ulang. Status tagihan SO/PO dihitung ulang pemanggil bila hasilnya `true`.
 *
 * Jalur tiap baris dipilih dengan aturan yang sama dengan persetujuan (relasi Eloquent yang menghormati soft-delete):
 * baris SO/PO yang sudah dihapus dilewati dan jatuh ke baris receipt; baris faktur asal atau receipt yang sudah dihapus
 * tidak disentuh. Batas yang diketahui (belum ada catatan jalur dan selisih saat persetujuan, usulan belum disetujui):
 * (1) bila persetujuan terpotong di 0 (`billed_quantity` receipt lebih kecil dari kuantitas retur, mis. akibat selisih
 * konversi satuan), pembatalan tidak dapat mengetahui selisih yang sebenarnya terpotong; (2) jalur dipilih dari keadaan
 * saat pembatalan, jadi bila PO Item di-soft-delete di antara persetujuan dan pembatalan (mis. `PurchaseOrderService::
 * syncItems` memecah item), pembatalan jatuh ke baris receipt yang tidak pernah dikurangi persetujuan.
 *
 * Hanya retur yang sudah disetujui (`returned`, belum `canceled`) yang pernah mengubah kolom-kolom itu (di `onApproved`),
 * sehingga hanya retur itu yang dikembalikan. Status dibaca ulang dari basis data di bawah kunci baris: pembatalan kedua
 * atas retur yang sama (termasuk lewat instans basi) tidak mengubah apa pun, sehingga siklus retur, batal, retur ulang
 * tidak menggeser kuantitas berulang. Penolakan tidak perlu penanganan: retur yang ditolak tidak pernah disetujui.
 *
 * Penulisan lewat query builder karena tabel diberikan pemanggil; `updated_at` diisi sendiri, sedangkan event model
 * tidak dipicu (sama dengan `increment()` pada sisi persetujuan). Harus dipanggil di dalam transaksi pembatalan, sebelum
 * status `canceled` disimpan.
 */
final class ReturnedQuantityRestorer {
    private const float EPSILON = 0.000001;

    /** @var array<string, bool> tabel => punya kolom `deleted_at` (diperiksa sekali per tabel) */
    private array $softDeleteTables = [];

    /**
     * Mengunci semua baris yang disentuh persetujuan dan pembatalan retur dalam urutan global: baris item faktur asal
     * (urut id), lalu baris SO/PO Item (urut id), lalu baris Purchase Receipt (urut id). Dipanggil sesudah
     * `PaymentAllocationService::lockReturnDocuments` (faktur lebih dulu), baik oleh persetujuan (sebelum loop baris)
     * maupun pembatalan (sebelum `reverseReturnCredits`), sehingga retur multi-baris dan retur dari faktur asal berbeda
     * tidak saling menunggu terbalik. Jalur tiap baris dipilih dengan aturan yang sama dengan pembalikannya
     * (`billingTargets`). Tidak mengubah data.
     */
    public function lockBillingTargets(Model $return, string $itemsTable, string $documentKey, string $orderItemsTable, string $orderItemColumn, bool $reverseReceiptRows = false): void {
        if ($return->getAttribute('return_against_id') === null) {
            return;
        }

        $this->lockSourceItems($return, $itemsTable, $documentKey);

        $columns = ['return_against_item_id', 'quantity', $orderItemColumn];
        if ($reverseReceiptRows) {
            $columns[] = 'purchase_receipt_item_id';
        }
        $rows                    = DB::table($itemsTable)->where($documentKey, $return->getKey())->whereNull('deleted_at')->get($columns);
        [$orderItems, $receipts] = $this->billingTargets($rows, $itemsTable, $orderItemsTable, $orderItemColumn, $reverseReceiptRows);
        foreach ([[$orderItemsTable, $orderItems], ['purchase_receipt_items', $receipts]] as [$table, $targets]) {
            if ($targets !== []) {
                DB::table($table)->whereIn('id', array_keys($targets))->orderBy('id')->lockForUpdate()->get(['id']);
            }
        }
    }

    /**
     * Mengunci baris item faktur asal yang ditunjuk retur (urut id). Bagian dari `lockBillingTargets`.
     */
    private function lockSourceItems(Model $return, string $itemsTable, string $documentKey): void {
        if ($return->getAttribute('return_against_id') === null) {
            return;
        }

        $sourceIds = DB::table($itemsTable)->where($documentKey, $return->getKey())->whereNull('deleted_at')->whereNotNull('return_against_item_id')->pluck('return_against_item_id')->unique()->sort()->values()->all();
        if ($sourceIds !== []) {
            DB::table($itemsTable)->whereIn('id', $sourceIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * Menolak pembatalan retur bila pembalikan `billed_quantity` membuat baris SO/PO Item atau baris receipt melewati
     * toleransi kelebihan tagih (keputusan pemilik produk 8 Desember 2026). Aturannya sama dengan pemeriksaan saat
     * faktur disetujui (`ToleranceCalculator::exceeds`: kuantitas yang akan dikembalikan terhadap kuantitas baris dan
     * `billed_quantity` terkini); hanya kuantitas, nilai tagihan tidak diperiksa. `$tolerance` null (tidak ada batas)
     * tidak memeriksa apa pun; 0 tetap diperiksa. Baris yang diperiksa persis baris yang akan ditambah
     * `restoreBilling` (`billingTargets`).
     *
     * Dipanggil di dalam transaksi pembatalan, setelah `lockBillingTargets` (baris sudah terkunci dalam urutan global;
     * di sini hanya dibaca ulang berkunci) dan sebelum penulisan apa pun, sehingga penolakan tidak mengubah data.
     * Retur yang belum pernah disetujui atau sudah dibatalkan tidak pernah mengubah kolom itu, jadi tidak diperiksa.
     *
     * @throws ValidationException kunci galat `status`
     */
    public function assertCancelWithinBillingTolerance(Model $return, string $itemsTable, string $documentKey, string $orderItemsTable, string $orderItemColumn, ?float $tolerance, bool $reverseReceiptRows = false): void {
        if ($tolerance === null || $return->getAttribute('return_against_id') === null) {
            return;
        }

        $current = DB::table($return->getTable())->where('id', $return->getKey())->lockForUpdate()->value('status');
        $status  = \is_string($current) ? (array) json_decode($current, true) : [];
        if (! \in_array(FormStatus::RETURNED->value, $status, true) || \in_array(FormStatus::CANCELED->value, $status, true)) {
            return;
        }

        $columns = ['return_against_item_id', 'quantity', $orderItemColumn];
        if ($reverseReceiptRows) {
            $columns[] = 'purchase_receipt_item_id';
        }
        $rows                    = DB::table($itemsTable)->where($documentKey, $return->getKey())->whereNull('deleted_at')->orderBy('id')->get($columns);
        [$orderItems, $receipts] = $this->billingTargets($rows, $itemsTable, $orderItemsTable, $orderItemColumn, $reverseReceiptRows);

        $calculator = app(ToleranceCalculator::class);
        foreach ([[$orderItemsTable, $orderItems], ['purchase_receipt_items', $receipts]] as [$table, $targets]) {
            if ($targets === []) {
                continue;
            }

            $query = DB::table($table)->whereIn('id', array_keys($targets));
            if ($this->hasSoftDeletes($table)) {
                $query->whereNull('deleted_at');
            }
            foreach ($query->orderBy('id')->lockForUpdate()->get(['id', 'quantity', 'billed_quantity']) as $target) {
                if ($calculator->exceeds($targets[$target->id], (float) $target->quantity, (float) $target->billed_quantity, $tolerance)) {
                    throw ValidationException::withMessages([
                        'status' => __('finances/returnAgainst.cancel_exceeds_billing_tolerance', ['tolerance' => $tolerance]),
                    ]);
                }
            }
        }
    }

    /**
     * @param  Model  $return  retur (SalesInvoice atau PurchaseInvoice) yang akan dibatalkan
     * @param  string  $itemsTable  mis. `sales_invoice_items`
     * @param  string  $documentKey  FK baris ke faktur, mis. `sales_invoice_id`
     * @param  string  $orderItemsTable  mis. `sales_order_items`
     * @param  string  $orderItemColumn  kolom baris retur yang menunjuk baris order, mis. `sales_order_item_id`
     * @param  bool  $reverseReceiptRows  true untuk Purchase Invoice: baris di luar PO membalik baris Purchase Receipt
     * @return bool true bila retur diproses (pemanggil menghitung ulang status tagihan SO/PO)
     */
    public function restoreOnCancel(Model $return, string $itemsTable, string $documentKey, string $orderItemsTable, string $orderItemColumn, bool $reverseReceiptRows = false): bool {
        $originId = $return->getAttribute('return_against_id');
        if ($originId === null) {
            return false;
        }

        $current = DB::table($return->getTable())->where('id', $return->getKey())->lockForUpdate()->value('status');
        $status  = \is_string($current) ? (array) json_decode($current, true) : [];
        if (! \in_array(FormStatus::RETURNED->value, $status, true) || \in_array(FormStatus::CANCELED->value, $status, true)) {
            return false;
        }

        $columns = ['return_against_item_id', 'quantity', $orderItemColumn];
        if ($reverseReceiptRows) {
            $columns[] = 'purchase_receipt_item_id';
        }
        $rows = DB::table($itemsTable)->where($documentKey, $return->getKey())->whereNull('deleted_at')->orderBy('id')->get($columns);

        $returned = [];
        foreach ($rows as $row) {
            if ($row->return_against_item_id !== null) {
                $returned[$row->return_against_item_id] = ($returned[$row->return_against_item_id] ?? 0.0) + (float) $row->quantity;
            }
        }
        ksort($returned);

        foreach ($returned as $sourceId => $quantity) {
            // Baris asal yang sudah dihapus tidak pernah ditambah persetujuan (relasinya kosong), jadi tidak dikurangi.
            $source = DB::table($itemsTable)->where('id', $sourceId)->whereNull('deleted_at')->lockForUpdate()->first(['returned_quantity']);
            if ($source === null) {
                continue;
            }

            DB::table($itemsTable)->where('id', $sourceId)->update([
                'returned_quantity' => max(0.0, round((float) $source->returned_quantity - $quantity, 6)),
                'updated_at'        => now(),
            ]);
        }

        $this->restoreBilling($rows, $itemsTable, $orderItemsTable, $orderItemColumn, $reverseReceiptRows);
        $this->recalculateOriginStatus($return, (string) $originId, $itemsTable, $documentKey);

        return true;
    }

    /**
     * @param  iterable<object>  $rows  baris retur (kolom `quantity`, `return_against_item_id`, kolom baris order, dan
     *                                  `purchase_receipt_item_id` untuk Purchase Invoice)
     */
    private function restoreBilling(iterable $rows, string $itemsTable, string $orderItemsTable, string $orderItemColumn, bool $reverseReceiptRows): void {
        [$orderItems, $receipts] = $this->billingTargets($rows, $itemsTable, $orderItemsTable, $orderItemColumn, $reverseReceiptRows);

        $hasDeletedAt = $this->hasSoftDeletes($orderItemsTable);
        foreach ($orderItems as $id => $quantity) {
            $query = DB::table($orderItemsTable)->where('id', $id);
            if ($hasDeletedAt) {
                $query->whereNull('deleted_at');
            }
            $locked = (clone $query)->lockForUpdate()->first(['billed_quantity']);
            if ($locked !== null) {
                $query->update(['billed_quantity' => round((float) $locked->billed_quantity + $quantity, 6), 'updated_at' => now()]);
            }
        }

        foreach ($receipts as $id => $quantity) {
            $locked = DB::table('purchase_receipt_items')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first(['billed_quantity']);
            if ($locked !== null) {
                DB::table('purchase_receipt_items')->where('id', $id)->update([
                    'billed_quantity' => round((float) $locked->billed_quantity + $quantity, 6),
                    'updated_at'      => now(),
                ]);
            }
        }
    }

    /**
     * Baris SO/PO Item dan baris receipt yang disentuh persetujuan retur, dengan jumlah yang dikembalikan: baris SO/PO
     * yang masih ada dipakai lebih dulu, selebihnya (hanya Purchase Invoice) baris receipt (`receiptRowOf`).
     *
     * @param  iterable<object>  $rows
     * @return array{0: array<string, float>, 1: array<string, float>} [SO/PO Item id => jumlah, receipt id => jumlah], urut id
     */
    private function billingTargets(iterable $rows, string $itemsTable, string $orderItemsTable, string $orderItemColumn, bool $reverseReceiptRows): array {
        $orderItems = [];
        $receipts   = [];
        foreach ($rows as $row) {
            $quantity  = (float) $row->quantity;
            $orderItem = $row->{$orderItemColumn};
            if ($orderItem !== null && $this->rowExists($orderItemsTable, $orderItem)) {
                $orderItems[$orderItem] = ($orderItems[$orderItem] ?? 0.0) + $quantity;

                continue;
            }
            if (! $reverseReceiptRows) {
                continue;
            }

            $receiptId = $this->receiptRowOf($row, $itemsTable);
            if ($receiptId !== null) {
                $receipts[$receiptId] = ($receipts[$receiptId] ?? 0.0) + $quantity;
            }
        }
        ksort($orderItems);
        ksort($receipts);

        return [$orderItems, $receipts];
    }

    /**
     * Baris receipt yang dibalik persetujuan (`PurchaseInvoiceService::reverseReceiptBilling`): milik baris faktur asal bila
     * baris asal dan baris receipt-nya masih ada, selebihnya milik baris retur sendiri bila masih ada.
     */
    private function receiptRowOf(object $row, string $itemsTable): ?string {
        $ofOrigin = $row->return_against_item_id === null
            ? null
            : DB::table($itemsTable)->where('id', $row->return_against_item_id)->whereNull('deleted_at')->value('purchase_receipt_item_id');

        foreach ([$ofOrigin, $row->purchase_receipt_item_id] as $candidate) {
            if ($candidate !== null && $this->rowExists('purchase_receipt_items', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Baris ada dan belum soft-delete: setara relasi Eloquent `belongsTo` ke model ber-`SoftDeletes`. */
    private function rowExists(string $table, string $id): bool {
        $query = DB::table($table)->where('id', $id);
        if ($this->hasSoftDeletes($table)) {
            $query->whereNull('deleted_at');
        }

        return $query->exists();
    }

    private function hasSoftDeletes(string $table): bool {
        return $this->softDeleteTables[$table] ??= Schema::hasColumn($table, 'deleted_at');
    }

    /**
     * Status pembayaran faktur asal mengikuti aturan persetujuan retur: seluruh baris teretur menjadi `paid`, sebagian
     * teretur dan belum ada uang yang menyelesaikannya menjadi `partially_paid`, selebihnya dari uang (terbayar + nota
     * kredit). Dihitung ulang dari kuantitas teretur yang tersisa, sehingga retur lain yang masih berlaku tetap
     * diperhitungkan. Status di luar `unpaid`/`partially_paid`/`paid` tidak disentuh.
     */
    private function recalculateOriginStatus(Model $return, string $originId, string $itemsTable, string $documentKey): void {
        $origin = $return::query()->withoutGlobalScopes()->lockForUpdate()->find($originId);
        if ($origin === null) {
            return;
        }

        $paymentStatuses = [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID];
        $status          = (array) $origin->status;
        if (! array_filter($status, static fn (FormStatus $item): bool => \in_array($item, $paymentStatuses, true)) || \in_array(FormStatus::CANCELED, $status, true)) {
            return;
        }

        $totals   = DB::table($itemsTable)->where($documentKey, $originId)->whereNull('deleted_at')->selectRaw('COALESCE(SUM(returned_quantity), 0) as returned, COALESCE(SUM(quantity), 0) as quantity')->first();
        $returned = (float) $totals->returned;
        $money    = PaymentStatusResolver::resolve((float) $origin->paid_amount + (float) $origin->credited_amount, (float) $origin->amount);

        $desired = match (true) {
            $returned > self::EPSILON && abs($returned - (float) $totals->quantity) <= self::EPSILON => FormStatus::PAID,
            $returned > self::EPSILON && $money === FormStatus::UNPAID                               => FormStatus::PARTIALLY_PAID,
            default                                                                                  => $money,
        };

        $new = Utils::replaceStatus($status, $paymentStatuses, $desired, forceInsert: true);
        if ($new !== $status) {
            $origin->update(['status' => $new]);
        }
    }
}
