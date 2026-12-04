<?php

namespace App\Services\Finances\Settlement;

use App\Exceptions\Finances\UnsupportedCurrencyCombinationException;
use App\Services\Finances\Currency\Decimal;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Menghitung nilai dasar dan selisih kurs terealisasi satu alokasi (Finance Fase 4, Requirement 7.4, 7.5, 7.7;
 * design.md `SettlementCalculator`). Murni: tanpa database, setting, maupun terjemahan; semua masukan lewat argumen.
 *
 * | Invoice | Pembayaran | `base_at_invoice`        | `base_at_payment`              |
 * |---------|------------|--------------------------|--------------------------------|
 * | dasar   | dasar      | `allocated`              | `payment_amount` (= allocated) |
 * | asing X | asing X    | `allocated x kurs_inv`   | `allocated x kurs_bayar`       |
 * | asing X | dasar      | `allocated x kurs_inv`   | `payment_amount` (kas aktual)  |
 * | dasar   | asing      | ditolak                                                  |
 * | asing X | asing Y    | ditolak (tiga mata uang)                                 |
 *
 * Mata uang dasar selalu berkurs 1 (kurs masukan diabaikan). `base_at_invoice` dan `base_at_payment` dibulatkan HALF_UP
 * ke minor unit dasar lebih dulu, lalu `realized_fx` = selisih keduanya (eksak, sehingga jurnal pelunasan seimbang,
 * P-2): `receive` = `base_at_payment - base_at_invoice`, `pay` = `base_at_invoice - base_at_payment`. Positif = untung.
 */
final class SettlementCalculator {
    public const RECEIVE = 'receive';
    public const PAY     = 'pay';

    /** Skala kurs (`decimal(20,8)`). */
    private const RATE_SCALE = 8;

    /**
     * @param  string  $direction  `receive` atau `pay`
     * @param  string  $allocatedAmount  jumlah dalam mata uang invoice (> 0)
     * @param  string  $paymentAmount  jumlah dalam mata uang pembayaran (> 0); sama dengan `$allocatedAmount` bila mata uangnya sama
     * @param  string  $invoiceRate  nilai dasar per 1 unit mata uang invoice (diabaikan bila invoice mata uang dasar)
     * @param  string  $paymentRate  nilai dasar per 1 unit mata uang pembayaran (diabaikan bila pembayaran mata uang dasar)
     *
     * @throws UnsupportedCurrencyCombinationException
     * @throws InvalidArgumentException bila arah, jumlah, kurs, atau minor unit tidak sah
     */
    public function calculate(
        string $direction,
        string $invoiceCurrency,
        string $paymentCurrency,
        string $baseCurrency,
        string $allocatedAmount,
        string $paymentAmount,
        string $invoiceRate,
        string $paymentRate,
        int $minorUnit,
    ): SettlementAmounts {
        if ($direction !== self::RECEIVE && $direction !== self::PAY) {
            throw new InvalidArgumentException("Unknown settlement direction: {$direction}");
        }
        if ($minorUnit < 0 || $minorUnit > 4) {
            throw new InvalidArgumentException("Base minor unit must be between 0 and 4, got {$minorUnit}.");
        }

        $allocated = $this->positive($allocatedAmount, 'allocated amount');
        $paid      = $this->positive($paymentAmount, 'payment amount');

        $invoiceIsBase = $invoiceCurrency === $baseCurrency;
        $paymentIsBase = $paymentCurrency === $baseCurrency;
        $sameCurrency  = $invoiceCurrency === $paymentCurrency;

        if (! $sameCurrency && ! $paymentIsBase) {
            // Invoice dasar dibayar asing, atau tiga mata uang berbeda (Q-P4-1).
            throw UnsupportedCurrencyCombinationException::between($invoiceCurrency, $paymentCurrency, $baseCurrency);
        }
        if ($sameCurrency && Decimal::compare($allocated, $paid) !== 0) {
            throw new InvalidArgumentException('Payment amount must equal the allocated amount when both use the same currency.');
        }

        $invoiceRate = $invoiceIsBase ? '1' : $this->positive($invoiceRate, 'invoice rate');
        $paymentRate = $paymentIsBase ? '1' : $this->positive($paymentRate, 'payment rate');

        $baseAtInvoice = Decimal::roundHalfUp(Decimal::multiply($allocated, $invoiceRate), $minorUnit);
        $baseAtPayment = Decimal::roundHalfUp(Decimal::multiply($paid, $paymentRate), $minorUnit);

        $difference = BigDecimal::of($baseAtPayment)->minus($baseAtInvoice);
        $realizedFx = $direction === self::RECEIVE ? $difference : $difference->negated();

        return new SettlementAmounts(
            invoiceRate: Decimal::roundHalfUp($invoiceRate, self::RATE_SCALE),
            paymentRate: Decimal::roundHalfUp($paymentRate, self::RATE_SCALE),
            baseAtInvoiceRate: $baseAtInvoice,
            baseAtPaymentRate: $baseAtPayment,
            realizedFx: (string) $realizedFx->toScale($minorUnit),
        );
    }

    /** Angka desimal polos > 0, dinormalkan. */
    private function positive(string $value, string $label): string {
        $normalized = Decimal::normalize($value);
        if (Decimal::compare($normalized, '0') <= 0) {
            throw new InvalidArgumentException(ucfirst($label) . " must be greater than zero, got {$value}.");
        }

        return $normalized;
    }
}
