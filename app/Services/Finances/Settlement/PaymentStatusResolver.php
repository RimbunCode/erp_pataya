<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Services\Finances\Currency\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Status pembayaran dokumen dari total yang sudah diselesaikan, yaitu terbayar ditambah nota kredit
 * (`paid_amount + credited_amount`; Finance Fase 4, Requirement 5.5 dan 6; keputusan pemilik produk 4 Desember 2026, K-5
 * dan R1): dibandingkan pada skala alokasi (4 desimal). Satu aturan untuk penerapan (`UpdatePaymentableStatus`),
 * nota kredit, dan pembalikan alokasi (`PaymentAllocationService`).
 *
 * Hitungan memakai desimal presisi (bukan float), jadi selisih biner seperti 0,1 + 0,2 tidak menggeser status.
 */
final class PaymentStatusResolver {
    private const SCALE = 4;

    /**
     * Jumlah terselesaikan (terbayar ditambah kredit) sebagai desimal pada skala alokasi.
     */
    public static function settled(float|int|string|null $paid, float|int|string|null $credited): BigDecimal {
        return self::decimal($paid)->plus(self::decimal($credited))->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * @return FormStatus `PAID`, `PARTIALLY_PAID`, atau `UNPAID`
     */
    public static function resolve(float|int|string|BigDecimal|null $paid, float|int|string|BigDecimal|null $amount): FormStatus {
        $paid   = self::decimal($paid)->toScale(self::SCALE, RoundingMode::HalfUp);
        $amount = self::decimal($amount)->toScale(self::SCALE, RoundingMode::HalfUp);

        return match (true) {
            $paid->isGreaterThanOrEqualTo($amount) => FormStatus::PAID,
            $paid->isPositive()                    => FormStatus::PARTIALLY_PAID,
            default                                => FormStatus::UNPAID,
        };
    }

    private static function decimal(float|int|string|BigDecimal|null $value): BigDecimal {
        return $value instanceof BigDecimal ? $value : BigDecimal::of(Decimal::normalize($value ?? 0));
    }
}
