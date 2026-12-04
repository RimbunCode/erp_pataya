<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;

/**
 * Status pembayaran dokumen dari total yang sudah diselesaikan, yaitu terbayar ditambah nota kredit
 * (`paid_amount + credited_amount`; Finance Fase 4, Requirement 5.5 dan 6; keputusan pemilik produk 4 Desember 2026, K-5
 * dan R1): dibandingkan pada skala alokasi (4 desimal). Satu aturan untuk penerapan (`UpdatePaymentableStatus`),
 * nota kredit, dan pembalikan alokasi (`PaymentAllocationService`).
 */
final class PaymentStatusResolver {
    private const SCALE = 4;

    /**
     * @return FormStatus `PAID`, `PARTIALLY_PAID`, atau `UNPAID`
     */
    public static function resolve(float $paid, float $amount): FormStatus {
        $paid = round($paid, self::SCALE);

        return match (true) {
            $paid >= round($amount, self::SCALE) => FormStatus::PAID,
            $paid > 0                            => FormStatus::PARTIALLY_PAID,
            default                              => FormStatus::UNPAID,
        };
    }
}
