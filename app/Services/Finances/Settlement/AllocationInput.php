<?php

namespace App\Services\Finances\Settlement;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu permintaan alokasi untuk `PaymentAllocationService::allocate()` (Finance Fase 4, Requirement 5.2-5.3). Nilai
 * sengaja bertipe bebas karena kelak berasal dari input pengguna (Task 10); seluruhnya divalidasi service, bukan di sini.
 */
final readonly class AllocationInput {
    /**
     * @param  mixed  $documentType  FQCN `SalesInvoice` atau `PurchaseInvoice`
     * @param  mixed  $documentId  id dokumen (string)
     * @param  mixed  $amount  jumlah dalam mata uang invoice: string/int/float > 0, maksimum 4 desimal
     * @param  mixed  $paymentAmount  jumlah dalam mata uang pembayaran; wajib hanya bila berbeda mata uang dengan invoice
     * @param  mixed  $overrideReason  alasan memakai kurs tersirat di luar toleransi; hanya dibaca pemakaian uang muka
     */
    public function __construct(
        public mixed $documentType,
        public mixed $documentId,
        public mixed $amount,
        public mixed $paymentAmount = null,
        public mixed $overrideReason = null,
    ) {}

    public static function for(Model $document, mixed $amount, mixed $paymentAmount = null): self {
        return new self($document->getMorphClass(), $document->getKey(), $amount, $paymentAmount);
    }

    /**
     * Baris yang disimpan pada draft Payment Entry (`allocation_lines`, Task 10), berurutan.
     *
     * @param  array<array<string, mixed>>|null  $lines
     * @return list<self>
     */
    public static function fromStored(?array $lines): array {
        return array_values(array_map(
            fn (array $line): self => new self($line['document_type'] ?? null, $line['document_id'] ?? null, $line['amount'] ?? null, $line['payment_amount'] ?? null),
            $lines ?? [],
        ));
    }
}
