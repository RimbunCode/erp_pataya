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
 * Jenis invoice pada input ditentukan `party_type` (`invoiceClass`), persis seperti `PaymentEntryService` menyimpannya:
 * pada pengembalian dana retur arah uang terbalik, jadi `payment_type` tidak dapat dipakai (keputusan pemilik produk
 * 4 Desember 2026, R2). Tidak ada yang dibandingkan (jadi tidak ditolak) untuk `internal_transfer`, invoice yang tidak
 * ditemukan pada jenis itu, dan invoice tanpa pemilik (kolom pihak kosong).
 *
 * Pihak yang tidak diisi diambil dari pemilik invoice (keputusan pemilik produk 4 Desember 2026, K-2): saat disimpan
 * (`ownerFor`, dari input) dan saat disetujui (`ownerForEntry`, draft lama). Hanya diisi bila jenis pihaknya serasi
 * dan arah uangnya benar (`paymentTypeFor`): faktur penjualan `receive` dan retur penjualan `pay` ke Customer; faktur
 * pembelian `pay` dan retur pembelian `receive` ke Supplier.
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
     * Arah uang yang benar untuk sebuah invoice: penjualan diterima dan pembelian dibayar; retur kebalikannya.
     * Null bila kelasnya bukan invoice yang dikenal.
     */
    public static function paymentTypeFor(string $invoiceClass, bool $isReturn): ?string {
        $rule = self::INVOICES[$invoiceClass] ?? null;
        if ($rule === null) {
            return null;
        }

        return ! $isReturn ? $rule['payment_type'] : ($rule['payment_type'] === 'receive' ? 'pay' : 'receive');
    }

    /** Kelas pihak (Customer/Supplier) untuk sebuah kelas invoice. */
    public static function partyClassFor(string $invoiceClass): string {
        return self::INVOICES[$invoiceClass]['party'];
    }

    /**
     * Jenis invoice yang ditunjuk input. `party_type` yang menentukan. Tanpa `party_type`: jenis menurut `payment_type`,
     * kecuali id-nya ternyata retur pada jenis satunya (pengembalian dana). Argumen berasal dari input pengguna.
     *
     * @return class-string<Model>
     */
    public function invoiceClass(mixed $paymentType, mixed $invoiceId, mixed $partyType): string {
        foreach (self::INVOICES as $class => $rule) {
            if ($rule['party_type'] === $partyType) {
                return $class;
            }
        }

        [$default, $other] = $paymentType === 'pay' ? [PurchaseInvoice::class, SalesInvoice::class] : [SalesInvoice::class, PurchaseInvoice::class];

        if (\is_string($invoiceId) && $invoiceId !== ''
            && ! DB::table(self::INVOICES[$default]['table'])->where('id', $invoiceId)->exists()
            && DB::table(self::INVOICES[$other]['table'])->where('id', $invoiceId)->whereNotNull('return_against_id')->exists()) {
            return $other;
        }

        return $default;
    }

    /**
     * True bila `$partyId` BUKAN pemilik invoice `$invoiceId`. Argumen berasal dari input pengguna, jadi tipenya bebas:
     * id yang terisi tetapi bukan string (mis. array, yang oleh Query Builder diratakan pada aturan exists dan UPDATE)
     * tidak dapat dipastikan pemiliknya, jadi dianggap tidak cocok.
     */
    public function conflicts(mixed $paymentType, mixed $invoiceId, mixed $partyId, mixed $partyType = null): bool {
        if ($paymentType === 'internal_transfer' || \in_array($invoiceId, [null, ''], true) || \in_array($partyId, [null, ''], true)) {
            return false;
        }

        if (! \is_string($invoiceId) || ! \is_string($partyId)) {
            return true;
        }

        $invoice = self::INVOICES[$this->invoiceClass($paymentType, $invoiceId, $partyType)];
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
     * diisi) bila bukan `receive`/`pay`, invoice tidak ditemukan pada jenisnya, invoice tanpa pemilik, arah uangnya tidak
     * cocok dengan invoice (atau returnya), atau `party_type` yang dikirim tidak serasi dengan jenis itu.
     *
     * @return array{party_type: string, partyable_type: class-string, partyable_id: string}|null
     */
    public function ownerFor(mixed $paymentType, mixed $invoiceId, mixed $partyType): ?array {
        if (! \in_array($paymentType, ['receive', 'pay'], true) || ! \is_string($invoiceId) || $invoiceId === '') {
            return null;
        }

        $class   = $this->invoiceClass($paymentType, $invoiceId, $partyType);
        $rule    = self::INVOICES[$class];
        $invoice = DB::table($rule['table'])->where('id', $invoiceId)->first([$rule['owner'] . ' as owner_id', 'return_against_id']);
        if ($invoice === null || ! $this->serves($class, $paymentType, $partyType, $invoice->return_against_id !== null)) {
            return null;
        }

        return $this->party($rule, $invoice->owner_id);
    }

    /**
     * Pihak untuk Payment Entry tersimpan yang belum berpihak, dari invoice yang sudah dimuat (dipakai `onApproved`
     * sesudah keduanya dikunci). Null bila sudah berpihak atau tidak aman diisi (aturan yang sama dengan `ownerFor`).
     *
     * @return array{party_type: string, partyable_type: class-string, partyable_id: string}|null
     */
    public function ownerForEntry(PaymentEntry $entry, Model $invoice): ?array {
        $rule = self::INVOICES[$invoice::class] ?? null;
        if ($rule === null || self::isFilled($entry->partyable_id)
            || ! $this->serves($invoice::class, $entry->payment_type, $entry->party_type, $invoice->getAttribute('return_against_id') !== null)) {
            return null;
        }

        return $this->party($rule, $invoice->getAttribute($rule['owner']));
    }

    private function serves(string $invoiceClass, mixed $paymentType, mixed $partyType, bool $isReturn): bool {
        return $paymentType === self::paymentTypeFor($invoiceClass, $isReturn)
            && \in_array($partyType, [null, '', self::INVOICES[$invoiceClass]['party_type']], true);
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
