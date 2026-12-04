<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Pihak Payment Entry harus pemilik invoice yang dibayar (Finance Fase 4; keputusan pemilik produk 3 Desember 2026):
 * `customer_id` pada Sales Invoice, `supplier_id` pada Purchase Invoice. Satu titik aturan yang dipakai
 * `PaymentEntryRequest` (pesan pada field pihak), `PaymentEntryService` (create dan update draft), dan laporan
 * `finance:backfill-party-lines`.
 *
 * `onApproved` memakai aturan yang sama atas data tersimpan (`conflictsWithInvoice`, keputusan 3 Desember 2026: R-1).
 * Aturan pendamping (R-2): `internal_transfer` sama sekali tidak boleh membawa pihak maupun dokumen yang dibayar
 * (`INTERNAL_TRANSFER_FIELDS`).
 *
 * Jenis invoice pada input diturunkan dari `payment_type` persis seperti `PaymentEntryService::fillRelations` menyimpannya
 * (`pay` = Purchase Invoice, selain itu Sales Invoice). Tidak ada yang dibandingkan (jadi tidak ditolak) untuk
 * `internal_transfer`, invoice yang tidak ditemukan pada jenis itu, dan invoice tanpa pemilik (kolom pihak kosong).
 *
 * Pihak yang tidak diisi diambil dari pemilik invoice (keputusan pemilik produk 4 Desember 2026, K-2): saat disimpan
 * (`ownerFor`, dari input) dan saat disetujui (`ownerForEntry`, draft lama). Hanya diisi bila jenis pihaknya serasi
 * dengan `payment_type` (`receive` = Customer dari Sales Invoice, `pay` = Supplier dari Purchase Invoice); pengembalian
 * dana retur, yang arahnya terbalik (T-3, belum diputuskan), tidak diisi.
 */
final class PaymentPartyOwnership {
    /** Field input yang tidak boleh diisi pada `internal_transfer`. */
    public const INTERNAL_TRANSFER_FIELDS = ['party_type', 'partyable', 'paymentable'];

    /**
     * @var array<class-string, array{table: string, owner: string, party: class-string, party_type: string, payment_type: string}>
     */
    private const INVOICES = [
        SalesInvoice::class    => ['table' => 'sales_invoices', 'owner' => 'customer_id', 'party' => Customer::class, 'party_type' => 'customer', 'payment_type' => 'receive'],
        PurchaseInvoice::class => ['table' => 'purchase_invoices', 'owner' => 'supplier_id', 'party' => Supplier::class, 'party_type' => 'supplier', 'payment_type' => 'pay'],
    ];

    /**
     * True bila `$partyId` BUKAN pemilik invoice `$invoiceId`. Argumen berasal dari input pengguna, jadi tipenya bebas:
     * id yang terisi tetapi bukan string (mis. array, yang oleh Query Builder diratakan pada aturan exists dan UPDATE)
     * tidak dapat dipastikan pemiliknya, jadi dianggap tidak cocok.
     */
    public function conflicts(mixed $paymentType, mixed $invoiceId, mixed $partyId): bool {
        if ($paymentType === 'internal_transfer' || \in_array($invoiceId, [null, ''], true) || \in_array($partyId, [null, ''], true)) {
            return false;
        }

        if (! \is_string($invoiceId) || ! \is_string($partyId)) {
            return true;
        }

        $invoice = self::INVOICES[$paymentType === 'pay' ? PurchaseInvoice::class : SalesInvoice::class];
        $owner   = DB::table($invoice['table'])->where('id', $invoiceId)->value($invoice['owner']);

        return $owner !== null && $partyId !== (string) $owner;
    }

    /**
     * Aturan yang sama untuk Payment Entry tersimpan terhadap invoice yang sudah dimuat (dipakai `onApproved` sesudah
     * keduanya dikunci): jenis invoice diambil dari model invoice, dan jenis pihak ikut dibandingkan.
     */
    public function conflictsWithInvoice(PaymentEntry $entry, Model $invoice): bool {
        $rule = self::INVOICES[$invoice::class] ?? null;
        if ($rule === null || $entry->payment_type === 'internal_transfer' || \in_array($entry->partyable_id, [null, ''], true)) {
            return false;
        }

        $owner = $invoice->getAttribute($rule['owner']);

        return $owner !== null && ((string) $entry->partyable_id !== (string) $owner || $entry->partyable_type !== $rule['party']);
    }

    /**
     * Bentuk ketat aturan yang sama untuk alokasi eksplisit (Requirement 5.3): benar hanya bila dokumennya invoice yang
     * dikenal, pemiliknya terisi, Payment Entry membawa pihak, dan keduanya cocok. Tidak ada kelonggaran untuk data lama.
     */
    public function isProvenOwner(PaymentEntry $entry, Model $invoice): bool {
        $rule = self::INVOICES[$invoice::class] ?? null;

        return $rule !== null
            && $invoice->getAttribute($rule['owner']) !== null
            && ! \in_array($entry->partyable_id, [null, ''], true)
            && $entry->payment_type !== 'internal_transfer'
            && ! $this->conflictsWithInvoice($entry, $invoice);
    }

    /**
     * Pihak untuk input yang tidak mengisinya (K-2). Argumen berasal dari input pengguna, jadi tipenya bebas. Null (tidak
     * diisi) bila bukan `receive`/`pay`, invoice tidak ditemukan pada jenis menurut `payment_type`, invoice tanpa pemilik,
     * atau `party_type` yang dikirim tidak serasi dengan jenis itu.
     *
     * @return array{party_type: string, partyable_type: class-string, partyable_id: string}|null
     */
    public function ownerFor(mixed $paymentType, mixed $invoiceId, mixed $partyType): ?array {
        $rule = $this->ruleForPaymentType($paymentType, $partyType);
        if ($rule === null || ! \is_string($invoiceId) || $invoiceId === '') {
            return null;
        }

        return $this->party($rule, DB::table($rule['table'])->where('id', $invoiceId)->value($rule['owner']));
    }

    /**
     * Pihak untuk Payment Entry tersimpan yang belum berpihak, dari invoice yang sudah dimuat (dipakai `onApproved`
     * sesudah keduanya dikunci). Null bila sudah berpihak atau tidak aman diisi (aturan yang sama dengan `ownerFor`).
     *
     * @return array{party_type: string, partyable_type: class-string, partyable_id: string}|null
     */
    public function ownerForEntry(PaymentEntry $entry, Model $invoice): ?array {
        $rule = $this->ruleForPaymentType($entry->payment_type, $entry->party_type);
        if ($rule === null || self::isFilled($entry->partyable_id) || (self::INVOICES[$invoice::class] ?? null) !== $rule) {
            return null;
        }

        return $this->party($rule, $invoice->getAttribute($rule['owner']));
    }

    /**
     * @return array{table: string, owner: string, party: class-string, party_type: string, payment_type: string}|null
     */
    private function ruleForPaymentType(mixed $paymentType, mixed $partyType): ?array {
        foreach (self::INVOICES as $rule) {
            if ($rule['payment_type'] === $paymentType) {
                return \in_array($partyType, [null, '', $rule['party_type']], true) ? $rule : null;
            }
        }

        return null;
    }

    /**
     * @param  array{party: class-string, party_type: string}  $rule
     * @return array{party_type: string, partyable_type: class-string, partyable_id: string}|null
     */
    private function party(array $rule, mixed $ownerId): ?array {
        return self::isFilled($ownerId)
            ? ['party_type' => $rule['party_type'], 'partyable_type' => $rule['party'], 'partyable_id' => (string) $ownerId]
            : null;
    }

    /**
     * True bila nilai input berisi sesuatu: null, string kosong, dan array yang seluruh isinya kosong bukan isian.
     */
    public static function isFilled(mixed $value): bool {
        if (\is_array($value)) {
            return array_filter($value, self::isFilled(...)) !== [];
        }

        return $value !== null && $value !== '';
    }

    /**
     * Payment Entry tersimpan (semua status, termasuk soft-deleted) yang pihaknya tidak cocok dengan pemilik invoice yang
     * dibayar. Hanya untuk laporan; tidak mengubah apa pun. Entri tanpa pihak dan `internal_transfer` tidak dihitung.
     *
     * @return list<string> id Payment Entry, terurut menaik
     */
    public function mismatchedPaymentEntryIds(): array {
        $ids = [];

        foreach (self::INVOICES as $invoiceClass => $invoice) {
            $mismatched = DB::table('payment_entries as pe')
                ->join("{$invoice['table']} as invoice", 'invoice.id', '=', 'pe.paymentable_id')
                ->where('pe.paymentable_type', $invoiceClass)
                ->where('pe.payment_type', '<>', 'internal_transfer')
                ->whereNotNull('pe.partyable_id')
                ->whereNotNull("invoice.{$invoice['owner']}")
                ->where(fn ($query) => $query
                    ->whereColumn('pe.partyable_id', '<>', "invoice.{$invoice['owner']}")
                    ->orWhere('pe.partyable_type', '<>', $invoice['party']))
                ->pluck('pe.id');

            foreach ($mismatched as $id) {
                $ids[] = (string) $id;
            }
        }

        sort($ids);

        return $ids;
    }
}
