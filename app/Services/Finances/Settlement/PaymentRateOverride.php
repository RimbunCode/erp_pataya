<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use Illuminate\Validation\ValidationException;

/**
 * Pembatasan kurs ketikan pada Payment Entry (Finance Fase 4, Requirement 3.5 dan 11.2; Task 10). Kurs yang berbeda
 * dari kurs master pada tanggal pembayaran, atau diketik saat master tidak ada (`source = manual_input`), hanya diterima
 * dari pengguna berizin `override_exchange_rate` pada Payment Entry beserta alasan. Draft yang override-nya tidak
 * berubah sama sekali (mata uang, tanggal, kurs, alasan) boleh disimpan ulang pengguna lain.
 */
final class PaymentRateOverride {
    public const PERMISSION = 'override_exchange_rate';

    public function __construct(private readonly DocumentExchangeRateResolver $resolver) {}

    /**
     * Argumen berasal dari input pengguna yang sudah lolos aturan format.
     *
     * @return array{0: string, 1: string}|null [field, pesan] bila ditolak
     */
    public function check(?PaymentEntry $existing, mixed $currency, mixed $date, mixed $typedRate, mixed $reason): ?array {
        if (! \is_string($currency) || $currency === '') {
            return null;
        }

        try {
            $resolved = $this->resolver->resolve($currency, $date, $typedRate);
        } catch (ValidationException) {
            // Kurs tidak ada dan tidak diketik: service yang menolaknya dengan pesannya.
            return null;
        }
        if ($resolved['exchange_rate_source'] !== DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT) {
            return null;
        }

        $reason = trim(\is_string($reason) ? $reason : '');
        if ($existing !== null && $this->isUnchanged($existing, $currency, $resolved, $reason)) {
            return null;
        }
        if (! FinancePermission::allows(PaymentEntry::class, self::PERMISSION, $existing)) {
            return ['exchange_rate', __('finances/paymentEntry.errors.override_forbidden')];
        }
        if ($reason === '') {
            return ['exchange_rate_override_reason', __('finances/paymentEntry.errors.override_reason_required')];
        }

        return null;
    }

    /**
     * @param  array{exchange_rate: string|int, exchange_rate_date: ?string}  $resolved
     */
    private function isUnchanged(PaymentEntry $existing, string $currency, array $resolved, string $reason): bool {
        return $existing->exchange_rate_source === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            && $reason !== ''
            && $existing->exchange_rate_override_reason === $reason
            && $existing->currency_code === $currency
            && substr((string) $existing->exchange_rate_date, 0, 10) === $resolved['exchange_rate_date']
            && Decimal::compare(Decimal::normalize($existing->exchange_rate), (string) $resolved['exchange_rate']) === 0;
    }
}
