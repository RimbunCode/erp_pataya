<?php

namespace App\Services\Finances\Posting\Contexts;

use App\Enums\AccountRole;
use App\Services\Finances\Ledger\ForeignAmount;

/**
 * Satu alokasi pembayaran pada konteks jurnal pelunasan (Finance Fase 4, Requirement 7.1-7.4; design.md "Konteks dan rule
 * `payment_settlement`"). Netral-modul (P-8): dokumen hanya disebut lewat tipe morph, id, dan kodenya. Semua nilai dasar
 * berupa string desimal yang sudah dibulatkan ke minor unit mata uang dasar, sama dengan yang tersimpan pada alokasi.
 */
final readonly class AllocationLine {
    /**
     * @param  AccountRole  $controlRole  `receivable` atau `payable`, menurut jenis dokumen yang dilunasi
     * @param  string  $baseAtInvoice  nilai dasar pada kurs invoice yang dilunasi (sudah termasuk `$roundingAdjustment`)
     * @param  string  $realizedFx  positif = untung, negatif = rugi
     * @param  string  $roundingAdjustment  bagian `$baseAtInvoice` di luar `jumlah asing x kurs` (pelunasan terakhir invoice
     *                                      valas memakai sisa saldo dasar, Requirement 7.9); dijurnal pada baris tersendiri
     *                                      tanpa kolom asing
     * @param  ForeignAmount|null  $foreign  jumlah asing + kurs invoice; null untuk invoice mata uang dasar
     * @param  array{type: string, id: string}|null  $party
     * @param  string|null  $reference  kode dokumen, menjadi keterangan baris jurnal
     */
    public function __construct(
        public string $documentType,
        public string $documentId,
        public AccountRole $controlRole,
        public string $baseAtInvoice,
        public string $baseAtPayment,
        public string $realizedFx,
        public string $roundingAdjustment = '0',
        public ?ForeignAmount $foreign = null,
        public ?array $party = null,
        public ?string $reference = null,
    ) {}
}
