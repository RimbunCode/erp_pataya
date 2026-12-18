<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Pembatasan kurs ketikan pada Payment Entry (Finance Fase 4, Requirement 3.5 dan 11.2; Task 10). Kurs yang berbeda
 * dari kurs master pada tanggal pembayaran, atau diketik saat master tidak ada (`source = manual_input`), hanya diterima
 * dari pengguna berizin `override_exchange_rate` pada Payment Entry beserta alasan. Draft yang override-nya sudah
 * tercatat dan tidak berubah sama sekali (mata uang, tanggal, kurs, alasan) boleh disimpan ulang pengguna lain.
 * Persetujuan kurs berlaku untuk satu transaksi: mengganti jenis pembayaran, pihak, dokumen yang dibayar, atau faktur
 * tujuan alokasi draft menggugurkannya (keputusan pemilik produk 5 Desember 2026, N-1).
 *
 * Pelakunya dicatat server pada `exchange_rate_override_by_id` (`recordedActor`); pengajuan dan persetujuan selagi
 * sakelar pelunasan nyala menolak kurs ketikan tanpa catatan itu (`assertRecorded`; keputusan pemilik produk
 * 5 Desember 2026, P1). Draft yang disimpan selagi sakelar mati tidak punya catatan.
 */
final class PaymentRateOverride {
    public const PERMISSION          = 'override_exchange_rate';
    private const TRANSACTION_FIELDS = ['payment_type', 'party_type', 'partyable_id', 'paymentable_id', 'account_paid_from_id', 'account_paid_to_id'];

    public function __construct(
        private readonly DocumentExchangeRateResolver $resolver,
        private readonly PaymentSettlementSwitch $settlement,
    ) {}

    /**
     * Argumen berasal dari input pengguna yang sudah lolos aturan format.
     *
     * @param  array<string, mixed>  $transaction  `payment_type`, `party_type`, `partyable_id`, `paymentable_id`,
     *                                             `account_paid_from_id`, `account_paid_to_id` (hanya transfer), dan `allocation_lines` yang akan disimpan
     * @return array{0: string, 1: string}|null [field, pesan] bila ditolak
     */
    public function check(?PaymentEntry $existing, mixed $currency, mixed $date, mixed $typedRate, mixed $reason, array $transaction): ?array {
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
        if ($existing !== null && $this->keepsRecordedOverride($existing, $currency, $resolved, $reason, $transaction)) {
            return null;
        }
        if (! $this->mayOverride($existing)) {
            return ['exchange_rate', __('finances/paymentEntry.errors.override_forbidden')];
        }
        if ($reason === '') {
            return ['exchange_rate_override_reason', __('finances/paymentEntry.errors.override_reason_required')];
        }

        return null;
    }

    /**
     * Pelaku yang dicatat untuk atribut yang akan disimpan: pengguna ini bila berizin, atau pelaku tersimpan bila
     * override dan transaksinya tidak berubah. Null selain itu, termasuk selagi sakelar mati. Nilai dari input tidak
     * pernah dibaca.
     *
     * @param  array<string, mixed>  $attributes  hasil `DocumentExchangeRateResolver` beserta jenis, mata uang, alasan,
     *                                            pihak, dokumen yang dibayar, dan `allocation_lines`
     */
    public function recordedActor(?PaymentEntry $existing, array $attributes): ?string {
        $reason = (string) ($attributes['exchange_rate_override_reason'] ?? '');
        if ($reason === ''
            || ($attributes['exchange_rate_source'] ?? null) !== DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            || ! \in_array($attributes['payment_type'] ?? null, ['receive', 'pay', 'internal_transfer'], true)
            || ! $this->settlement->isEnabled()) {
            return null;
        }
        if ($this->mayOverride($existing)) {
            return (string) Auth::id();
        }

        return $existing !== null && $this->keepsRecordedOverride($existing, (string) $attributes['currency_code'], $attributes, $reason, $attributes)
            ? (string) $existing->exchange_rate_override_by_id
            : null;
    }

    /**
     * Pelaku untuk alasan yang menyertai kurs tersirat alokasi di luar toleransi (keputusan 17 Desember 2026): pengguna
     * ini bila berizin, atau pelaku tersimpan bila baris alokasi dan alasannya tidak berubah. Null selain itu.
     */
    public function recordedImpliedActor(?PaymentEntry $existing, string $reason, array $attributes, bool $sameAllocationRows): ?string {
        if ($reason === '' || ! $this->settlement->isEnabled()) {
            return null;
        }
        if ($this->mayOverride($existing)) {
            return (string) Auth::id();
        }

        return $existing !== null && $this->keepsImpliedActor($existing, $attributes, $sameAllocationRows) && $existing->exchange_rate_override_reason === $reason
            ? (string) $existing->exchange_rate_override_by_id
            : null;
    }

    /**
     * Apakah pelaku tersimpan masih berlaku untuk kurs tersirat: baris alokasi sama, mata uang pembayaran sama, hari
     * dokumen sama (pembanding kurs master), dan field transaksi (jenis, pihak, dokumen yang dibayar) sama. Persetujuan
     * melekat pada transaksinya; perubahan salah satunya menggugurkannya.
     *
     * @param  array<string, mixed>  $attributes  atribut yang akan disimpan (`currency_code`, `date`, kolom pihak)
     */
    public function keepsImpliedActor(PaymentEntry $existing, array $attributes, bool $sameAllocationRows): bool {
        if (! $sameAllocationRows || ! filled($existing->exchange_rate_override_by_id)) {
            return false;
        }

        $periods = app(FiscalPeriodService::class);
        $text    = fn (mixed $value): string => \is_scalar($value) ? (string) $value : '';
        foreach (self::TRANSACTION_FIELDS as $field) {
            if ($text($existing->{$field}) !== $text($attributes[$field] ?? null)) {
                return false;
            }
        }

        return (string) $existing->currency_code === $text($attributes['currency_code'] ?? null)
            && $periods->documentDay($existing->date) === $periods->documentDay($attributes['date'] ?? null);
    }

    /**
     * Kurs ketikan hanya boleh diajukan atau diterapkan bila pelaku berizin dan alasannya tercatat. Pemanggil
     * memastikan sakelar pelunasan nyala.
     *
     * @throws ValidationException pada `exchange_rate`
     */
    public function assertRecorded(PaymentEntry $payment): void {
        if ($payment->exchange_rate_source !== DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            || (filled($payment->exchange_rate_override_by_id) && filled($payment->exchange_rate_override_reason))) {
            return;
        }

        throw ValidationException::withMessages(['exchange_rate' => __('finances/paymentEntry.errors.override_unrecorded')]);
    }

    private function mayOverride(?PaymentEntry $existing): bool {
        return Auth::id() !== null && FinancePermission::allows(PaymentEntry::class, self::PERMISSION, $existing);
    }

    /**
     * @param  array{exchange_rate: string|int, exchange_rate_date: ?string}  $resolved
     * @param  array<string, mixed>  $transaction
     */
    private function keepsRecordedOverride(PaymentEntry $existing, string $currency, array $resolved, string $reason, array $transaction): bool {
        return filled($existing->exchange_rate_override_by_id)
            && $this->transactionOf($existing->only([...self::TRANSACTION_FIELDS, 'allocation_lines'])) === $this->transactionOf($transaction)
            && $existing->exchange_rate_source === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            && $reason !== ''
            && $existing->exchange_rate_override_reason === $reason
            && $existing->currency_code === $currency
            && substr((string) $existing->exchange_rate_date, 0, 10) === $resolved['exchange_rate_date']
            && Decimal::compare(Decimal::normalize($existing->exchange_rate), (string) $resolved['exchange_rate']) === 0;
    }

    /**
     * Bagian transaksi yang melekat pada persetujuan kurs. Faktur tujuan alokasi dibandingkan sebagai himpunan: urutan
     * dan jumlahnya tidak dihitung.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: list<string>, 1: list<string>}
     */
    private function transactionOf(array $attributes): array {
        $text    = fn (mixed $value): string => \is_scalar($value) ? (string) $value : '';
        $targets = array_map(fn (mixed $line): string => $text(data_get($line, 'document_id')), array_values((array) ($attributes['allocation_lines'] ?? [])));
        sort($targets);

        return [array_map(fn (string $field): string => $text($attributes[$field] ?? null), self::TRANSACTION_FIELDS), $targets];
    }
}
