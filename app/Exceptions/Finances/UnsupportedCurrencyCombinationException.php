<?php

namespace App\Exceptions\Finances;

use RuntimeException;

/**
 * Kombinasi mata uang invoice, pembayaran, dan dasar yang tidak didukung (Finance Fase 4, Requirement 7.7; Q-P4-1):
 * tiga mata uang berbeda, atau invoice mata uang dasar yang dibayar dengan mata uang asing. Dilempar
 * `SettlementCalculator` (tanpa DB maupun terjemahan); `PaymentAllocationService` mengubahnya menjadi galat validasi
 * berterjemahan (`finances/paymentAllocation.errors.unsupported_currencies`).
 */
class UnsupportedCurrencyCombinationException extends RuntimeException {
    public static function between(string $invoiceCurrency, string $paymentCurrency, string $baseCurrency): self {
        return new self("Unsupported currency combination: invoice {$invoiceCurrency}, payment {$paymentCurrency}, base {$baseCurrency}.");
    }
}
