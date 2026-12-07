<?php

namespace App\Services\Finances\Returns;

use App\Enums\FormStatus;
use App\Services\Finances\Settlement\PaymentStatusResolver;
use App\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mengembalikan efek retur Sales/Purchase Invoice pada dokumen lain saat retur dibatalkan, kebalikan simetris dari
 * `onApproved`:
 * - `returned_quantity` baris faktur asal dikurangi sebesar kuantitas baris retur (agar dapat diretur lagi);
 * - `billed_quantity` baris SO/PO Item yang ditunjuk baris retur ditambah kembali (persetujuan retur menguranginya lewat
 *   listener `UpdateSalesOrderItemBilling`/`UpdatePurchaseOrderItemBilling`), dan untuk retur Purchase Invoice di luar PO
 *   `billed_quantity` baris Purchase Receipt (`PurchaseInvoiceService::reverseReceiptBilling`, batas atas = kuantitas baris);
 * - status pembayaran faktur asal dihitung ulang. Status tagihan SO/PO dihitung ulang pemanggil bila hasilnya `true`.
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

    /**
     * Mengunci baris item faktur asal yang ditunjuk retur (urut id) lebih dulu, sebelum dokumen faktur asal dikunci
     * `PaymentAllocationService::reverseReturnCredits`: urutannya item lalu faktur asal, sama dengan persetujuan retur
     * lain (`assertRemainingOnApprove`), sehingga dua jalur itu tidak saling menunggu terbalik. Tidak mengubah data.
     */
    public function lockSourceItems(Model $return, string $itemsTable, string $documentKey): void {
        if ($return->getAttribute('return_against_id') === null) {
            return;
        }

        $sourceIds = DB::table($itemsTable)->where($documentKey, $return->getKey())->whereNull('deleted_at')->whereNotNull('return_against_item_id')->pluck('return_against_item_id')->unique()->sort()->values()->all();
        if ($sourceIds !== []) {
            DB::table($itemsTable)->whereIn('id', $sourceIds)->orderBy('id')->lockForUpdate()->get(['id']);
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
            $source = DB::table($itemsTable)->where('id', $sourceId)->lockForUpdate()->first(['returned_quantity']);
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
        $orderItems = [];
        $receipts   = [];
        foreach ($rows as $row) {
            $quantity  = (float) $row->quantity;
            $orderItem = $row->{$orderItemColumn};
            if ($orderItem !== null) {
                $orderItems[$orderItem] = ($orderItems[$orderItem] ?? 0.0) + $quantity;

                continue;
            }
            if (! $reverseReceiptRows) {
                continue;
            }

            // Sama dengan `reverseReceiptBilling`: baris receipt milik baris faktur asal, bila tidak ada milik baris retur.
            $receiptId = $row->return_against_item_id === null ? null : DB::table($itemsTable)->where('id', $row->return_against_item_id)->value('purchase_receipt_item_id');
            $receiptId ??= $row->purchase_receipt_item_id;
            if ($receiptId !== null) {
                $receipts[$receiptId] = ($receipts[$receiptId] ?? 0.0) + $quantity;
            }
        }

        ksort($orderItems);
        $hasDeletedAt = Schema::hasColumn($orderItemsTable, 'deleted_at');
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

        ksort($receipts);
        foreach ($receipts as $id => $quantity) {
            $locked = DB::table('purchase_receipt_items')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first(['billed_quantity', 'quantity']);
            if ($locked !== null) {
                DB::table('purchase_receipt_items')->where('id', $id)->update([
                    'billed_quantity' => min((float) $locked->quantity, round((float) $locked->billed_quantity + $quantity, 6)),
                    'updated_at'      => now(),
                ]);
            }
        }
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
