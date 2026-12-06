<?php

namespace App\Services\Finances\Currency;

use App\Enums\RateType;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Models\Finances\ExchangeRate;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Menentukan kurs dan jejak kurs sebuah dokumen (Sales Invoice, Purchase Invoice, Payment Entry) dari `FxEngine`
 * (Finance Fase 4, Requirement 3.2 dan 3.5). Tipe kurs default `transaction` (D-16).
 *
 * Hasil (`array`) langsung dapat digabung ke atribut dokumen:
 * - `exchange_rate`: nilai dasar per 1 unit mata uang dokumen. Untuk kurs kebalikan (baris tersimpan `dasar -> dokumen`)
 *   nilainya `1/kurs tersimpan` pada 8 digit; jejaknya (`exchange_rate_id` menunjuk baris kebalikan, arahnya terbaca dari
 *   `from_currency_code`/`to_currency_code` baris itu).
 * - `exchange_rate_id/type/date/source`: jejak. Seluruhnya null untuk dokumen mata uang dasar.
 *
 * Kurs ketikan pengguna: sama dengan kurs master -> jejak master; berbeda, atau master tidak ada -> diterima apa adanya
 * dengan jejak `source = manual_input` dan `exchange_rate_id` null (belum merujuk kurs master). Pembatasan override ke
 * pengguna ber-izin dengan alasan tercatat (Requirement 3.5) diterapkan di luar kelas ini: hanya Payment Entry selagi
 * sakelar pelunasan nyala (`PaymentRateOverride`); Sales/Purchase Invoice menyusul (keputusan 5 Desember 2026).
 */
final class DocumentExchangeRateResolver {
    public const SOURCE_MANUAL_INPUT = 'manual_input';

    public function __construct(private readonly FxEngine $fx, private readonly FiscalPeriodService $periods) {}

    /**
     * @return array{exchange_rate: string|int, exchange_rate_id: ?string, exchange_rate_type: ?string, exchange_rate_date: ?string, exchange_rate_source: ?string}
     *
     * @throws ValidationException bila mata uang asing, tanpa kurs ketikan, dan master kurs tidak ada
     */
    public function resolve(?string $currencyCode, mixed $date, mixed $typedRate): array {
        $base = $this->fx->baseCurrency();

        if ($base === null && $currencyCode !== null && $currencyCode !== '') {
            // Mata uang dasar belum diatur: perilaku lama (kurs ketikan wajib, tanpa jejak), tidak ada dasar konversi.
            $typed = $this->typed($typedRate);
            if ($typed === null) {
                throw ValidationException::withMessages(['exchange_rate' => 'Exchange rate is required for non-default currency.']);
            }

            return ['exchange_rate' => $typed, 'exchange_rate_id' => null, 'exchange_rate_type' => null, 'exchange_rate_date' => null, 'exchange_rate_source' => null];
        }

        if ($currencyCode === null || $currencyCode === '' || $currencyCode === $base) {
            return ['exchange_rate' => 1, 'exchange_rate_id' => null, 'exchange_rate_type' => null, 'exchange_rate_date' => null, 'exchange_rate_source' => null];
        }

        // Hari kurs = hari dokumen dalam zona waktu perusahaan, sama dengan hari jurnal, periode, dan versi aturan pajak
        // (keputusan 6 Desember 2026): dokumen pukul 00.30 WIB tanggal 1 memakai kurs tanggal 1.
        $day = Carbon::parse($this->periods->documentDay($date))->startOfDay();

        try {
            $conversion = $this->fx->convert('1', $currencyCode, $base, $day, RateType::Transaction);
        } catch (NoExchangeRateException $e) {
            $conversion = null;
            $missing    = $e;
        }

        $typed = $this->typed($typedRate);

        if ($conversion !== null) {
            // Kunci baris dulu, lalu pakai NILAI dari pembacaan berkunci (current read): di MySQL REPEATABLE READ pembacaan
            // biasa (FxEngine) dapat melihat snapshot lama, sehingga `exchange_rate` dan baris yang dirujuk
            // `exchange_rate_id` akan berbeda bila kurs dikoreksi di sela keduanya.
            $row  = $this->lockRate((string) $conversion->exchangeRateId);
            $rate = $conversion->inverse ? Decimal::divide('1', $row->rate, ExchangeRate::RATE_SCALE) : $row->rate;

            if ($typed === null || Decimal::compare($typed, $rate) === 0) {
                return [
                    'exchange_rate'        => $rate,
                    'exchange_rate_id'     => (string) $row->getKey(),
                    'exchange_rate_type'   => $row->rate_type->value,
                    'exchange_rate_date'   => $row->rate_date->toDateString(),
                    'exchange_rate_source' => $row->source,
                ];
            }
        }

        if ($typed === null) {
            throw ValidationException::withMessages(['exchange_rate' => $missing->getMessage()]);
        }

        return [
            'exchange_rate'        => $typed,
            'exchange_rate_id'     => null,
            'exchange_rate_type'   => RateType::Transaction->value,
            'exchange_rate_date'   => $day->toDateString(),
            'exchange_rate_source' => self::SOURCE_MANUAL_INPUT,
        ];
    }

    /**
     * Mengunci baris kurs yang akan dirujuk dokumen di dalam transaksi dokumen (`sharedLock` (FOR SHARE): cukup agar hapus/koreksi
     * kurs yang bersamaan menunggu, dan tidak saling memblokir dokumen lain yang merujuk kurs yang sama). Pengaman
     * utamanya FK `restrictOnDelete` pada `exchange_rate_id` (SQLite mengabaikan kunci baris). Mengembalikan baris dari
     * pembacaan berkunci.
     *
     * @throws ValidationException bila kurs sudah terhapus di sela pencarian dan penguncian
     */
    private function lockRate(string $id): ExchangeRate {
        $row = ExchangeRate::query()->whereKey($id)->sharedLock()->first();
        if ($row === null) {
            throw ValidationException::withMessages(['exchange_rate' => __('finances/exchangeRate.errors.not_found')]);
        }

        return $row;
    }

    /** Kurs ketikan yang valid (> 0) sebagai string desimal, atau null bila kosong/0 (default kolom `payment_entries`). */
    private function typed(mixed $rate): ?string {
        if ($rate === null || $rate === '') {
            return null;
        }
        if (! is_numeric($rate) || (float) $rate < 0) {
            throw ValidationException::withMessages(['exchange_rate' => __('finances/exchangeRate.errors.rate_not_positive')]);
        }
        if ((float) $rate === 0.0) {
            return null;
        }

        try {
            return Decimal::normalize(\is_string($rate) ? $rate : (float) $rate);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['exchange_rate' => __('finances/exchangeRate.errors.rate_invalid_format')]);
        }
    }
}
