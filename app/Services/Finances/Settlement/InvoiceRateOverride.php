<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Pembatasan kurs ketikan pada Sales Invoice dan Purchase Invoice (Finance Fase 4, usulan U-10-2), mengikuti
 * `PaymentRateOverride` pada Payment Entry: kurs yang berbeda dari kurs master pada tanggal dokumen, atau diketik saat
 * master tidak ada (`source = manual_input`), hanya diterima dari pengguna berizin `override_exchange_rate` pada
 * dokumen itu beserta alasan. Draft yang override-nya sudah tercatat dan tidak berubah sama sekali boleh disimpan ulang
 * pengguna lain. Persetujuan kurs berlaku untuk satu transaksi: mengganti pihak, dokumen asal (SO/PO), atau faktur yang
 * diretur menggugurkannya (N-1); item dan jumlah tidak dihitung.
 *
 * Aturan ini berlaku hanya selagi sakelar pelunasan nyala, sama dengan Payment Entry (usulan, belum disetujui pemilik
 * produk): selagi mati, perilaku Sales/Purchase Invoice tidak berubah. Pelakunya dicatat server pada
 * `exchange_rate_override_by_id`; pengajuan dan persetujuan menolak kurs ketikan tanpa catatan itu (`assertRecorded`).
 */
final class InvoiceRateOverride {
    public const PERMISSION = PaymentRateOverride::PERMISSION;

    public function __construct(private readonly DocumentExchangeRateResolver $resolver, private readonly PaymentSettlementSwitch $settlement) {}

    /**
     * Argumen berasal dari input pengguna yang sudah lolos aturan format.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @param  array<string, mixed>  $transaction  pihak, dokumen asal, dan faktur yang diretur yang akan disimpan
     * @return array{0: string, 1: string}|null [field, pesan] bila ditolak
     */
    public function check(?Model $existing, string $class, mixed $currency, mixed $date, mixed $typedRate, mixed $reason, array $transaction): ?array {
        if (! $this->settlement->isEnabled() || ! \is_string($currency) || $currency === '') {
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
        if ($existing !== null && $this->keepsRecordedOverride($existing, $class, $currency, $resolved, $reason, $transaction)) {
            return null;
        }
        if (! $this->mayOverride($class, $existing)) {
            return ['exchange_rate', $this->message($class, 'override_forbidden')];
        }
        if ($reason === '') {
            return ['exchange_rate_override_reason', $this->message($class, 'override_reason_required')];
        }

        return null;
    }

    /**
     * Pelaku yang dicatat untuk atribut yang akan disimpan: pengguna ini bila berizin, atau pelaku tersimpan bila
     * override dan transaksinya tidak berubah. Null selain itu, termasuk selagi sakelar mati. Nilai dari input tidak
     * pernah dibaca.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @param  array<string, mixed>  $attributes  hasil `DocumentExchangeRateResolver` beserta mata uang, alasan, pihak,
     *                                            dokumen asal, dan faktur yang diretur
     */
    public function recordedActor(?Model $existing, string $class, array $attributes): ?string {
        $reason = (string) ($attributes['exchange_rate_override_reason'] ?? '');
        if ($reason === ''
            || ($attributes['exchange_rate_source'] ?? null) !== DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            || ! $this->settlement->isEnabled()) {
            return null;
        }
        if ($this->mayOverride($class, $existing)) {
            return (string) Auth::id();
        }

        return $existing !== null && $this->keepsRecordedOverride($existing, $class, (string) $attributes['currency_code'], $attributes, $reason, $attributes)
            ? (string) $existing->getAttribute('exchange_rate_override_by_id')
            : null;
    }

    /**
     * Kurs ketikan hanya boleh diajukan atau diterapkan bila pelaku berizin dan alasannya tercatat. Selagi sakelar
     * mati tidak memeriksa apa pun.
     *
     * @throws ValidationException pada `exchange_rate`
     */
    public function assertRecorded(Model $invoice): void {
        if (! $this->settlement->isEnabled()
            || $invoice->getAttribute('exchange_rate_source') !== DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            || (filled($invoice->getAttribute('exchange_rate_override_by_id')) && filled($invoice->getAttribute('exchange_rate_override_reason')))) {
            return;
        }

        throw ValidationException::withMessages(['exchange_rate' => $this->message($invoice::class, 'override_unrecorded')]);
    }

    /**
     * Prop form: kolom alasan hanya ditampilkan selagi aturan berlaku dan pengguna berizin pada dokumennya. Server tetap
     * memeriksa ulang saat simpan (`check`).
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @return array{canOverrideRate: bool}
     */
    public function pageProps(string $class, ?Model $document = null): array {
        return ['canOverrideRate' => $this->settlement->isEnabled() && $this->mayOverride($class, $document)];
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    private function mayOverride(string $class, ?Model $existing): bool {
        return Auth::id() !== null && FinancePermission::allows($class, self::PERMISSION, $existing);
    }

    /**
     * @param  class-string  $class
     */
    private function message(string $class, string $key): string {
        $file = $class === SalesInvoice::class ? 'salesInvoice' : 'purchaseInvoice';

        return __("finances/{$file}.validation.{$key}");
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @param  array{exchange_rate: string|int, exchange_rate_date: ?string}  $resolved
     * @param  array<string, mixed>  $transaction
     */
    private function keepsRecordedOverride(Model $existing, string $class, string $currency, array $resolved, string $reason, array $transaction): bool {
        return filled($existing->getAttribute('exchange_rate_override_by_id'))
            && $this->transactionOf($class, $existing->only($this->transactionFields($class))) === $this->transactionOf($class, $transaction)
            && $existing->getAttribute('exchange_rate_source') === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT
            && $reason !== ''
            && $existing->getAttribute('exchange_rate_override_reason') === $reason
            && $existing->getAttribute('currency_code') === $currency
            && substr((string) $existing->getAttribute('exchange_rate_date'), 0, 10) === $resolved['exchange_rate_date']
            && Decimal::compare(Decimal::normalize($existing->getAttribute('exchange_rate')), (string) $resolved['exchange_rate']) === 0;
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @return list<string>
     */
    private function transactionFields(string $class): array {
        return $class === SalesInvoice::class
            ? ['customer_id', 'return_against_id', 'sales_order_id']
            : ['supplier_id', 'return_against_id', 'purchase_order_id'];
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    private function transactionOf(string $class, array $attributes): array {
        return array_map(fn (string $field): string => \is_scalar($attributes[$field] ?? null) ? (string) $attributes[$field] : '', $this->transactionFields($class));
    }
}
