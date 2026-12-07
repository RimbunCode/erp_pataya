<?php

namespace App\Services\Finances\Returns;

use App\Enums\FormStatus;
use App\Services\Finances\Settlement\PaymentStatusResolver;
use App\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Mengembalikan efek retur Sales/Purchase Invoice pada faktur asal saat retur dibatalkan: `returned_quantity` baris asal
 * dikurangi sebesar kuantitas baris retur (agar dapat diretur lagi) dan status pembayaran faktur asal dihitung ulang.
 *
 * Hanya retur yang sudah disetujui (`returned`, belum `canceled`) yang pernah menambah `returned_quantity` (di
 * `onApproved`), sehingga hanya retur itu yang dikembalikan. Status dibaca ulang dari basis data di bawah kunci baris:
 * pembatalan kedua atas retur yang sama (termasuk lewat instans basi) tidak mengurangi lagi. Penolakan tidak perlu
 * penanganan: retur yang ditolak tidak pernah disetujui. Harus dipanggil di dalam transaksi pembatalan, sebelum status
 * `canceled` disimpan.
 */
final class ReturnedQuantityRestorer {
    private const float EPSILON = 0.000001;

    /**
     * @param  Model  $return  retur (SalesInvoice atau PurchaseInvoice) yang akan dibatalkan
     * @param  string  $itemsTable  mis. `sales_invoice_items`
     * @param  string  $documentKey  FK baris ke faktur, mis. `sales_invoice_id`
     */
    public function restoreOnCancel(Model $return, string $itemsTable, string $documentKey): void {
        $originId = $return->getAttribute('return_against_id');
        if ($originId === null) {
            return;
        }

        $current = DB::table($return->getTable())->where('id', $return->getKey())->lockForUpdate()->value('status');
        $status  = \is_string($current) ? (array) json_decode($current, true) : [];
        if (! \in_array(FormStatus::RETURNED->value, $status, true) || \in_array(FormStatus::CANCELED->value, $status, true)) {
            return;
        }

        $quantities = [];
        foreach (DB::table($itemsTable)->where($documentKey, $return->getKey())->whereNull('deleted_at')->whereNotNull('return_against_item_id')->get(['return_against_item_id', 'quantity']) as $row) {
            $quantities[$row->return_against_item_id] = ($quantities[$row->return_against_item_id] ?? 0.0) + (float) $row->quantity;
        }
        ksort($quantities);

        foreach ($quantities as $sourceId => $quantity) {
            $source = DB::table($itemsTable)->where('id', $sourceId)->lockForUpdate()->first(['returned_quantity']);
            if ($source === null) {
                continue;
            }

            DB::table($itemsTable)->where('id', $sourceId)->update([
                'returned_quantity' => max(0.0, round((float) $source->returned_quantity - $quantity, 6)),
            ]);
        }

        $this->recalculateOriginStatus($return, (string) $originId, $itemsTable, $documentKey);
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
