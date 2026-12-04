<?php

namespace App\Services\Finances\Settlement;

/**
 * Hasil `SettlementCalculator` untuk satu alokasi (Finance Fase 4, Requirement 7.4). Semua nilai berupa string desimal;
 * `base_*` dan `realizedFx` dibulatkan ke minor unit mata uang dasar, kurs 8 desimal.
 */
final readonly class SettlementAmounts {
    public function __construct(
        public string $invoiceRate,
        public string $paymentRate,
        public string $baseAtInvoiceRate,
        public string $baseAtPaymentRate,
        public string $realizedFx,
    ) {}
}
