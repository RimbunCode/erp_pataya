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
     */
    public function __construct(
        public mixed $documentType,
        public mixed $documentId,
        public mixed $amount,
        public mixed $paymentAmount = null,
    ) {}

    public static function for(Model $document, mixed $amount, mixed $paymentAmount = null): self {
        return new self($document->getMorphClass(), $document->getKey(), $amount, $paymentAmount);
    }
}
