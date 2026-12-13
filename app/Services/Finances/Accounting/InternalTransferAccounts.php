<?php

namespace App\Services\Finances\Accounting;

use App\Enums\RateType;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Models\Finances\Account;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxConversion;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Aturan akun asal dan akun tujuan Payment Entry `internal_transfer` (pemindahan dana antar rekening; keputusan pemilik
 * produk 13 Desember 2026, T-4 dan T-4a). Satu titik aturan dipakai `PaymentEntryRequest` (saat menyimpan) dan
 * `PaymentEntryService` (jaring pengaman saat menyimpan, mengajukan, dan menyetujui, di bawah kunci baris):
 *
 * - kedua akun wajib diisi dan tidak boleh sama;
 * - akun harus ada, tidak terhapus, bukan akun induk (group), tidak nonaktif, dan berjenis `cash` atau `bank`;
 * - mata uang akun ASAL harus sama dengan mata uang pembayaran; `currency_code` akun yang kosong berarti mata uang dasar
 *   perusahaan (sama dengan `FxRevaluationService`);
 * - akun TUJUAN boleh bermata uang lain (T-4a). Bila berbeda dari mata uang pembayaran, `transfer_received_amount`
 *   (jumlah diterima, dalam mata uang akun tujuan) wajib lebih dari 0 dengan presisi tidak melebihi minor unit mata uang
 *   itu, dan kurs master mata uang tujuan harus tersedia pada tanggal pembayaran (tipe `transaction`). Bila sama, jumlah
 *   diterima tidak dipakai (service menyimpannya null).
 *
 * Kolom `account_paid_from_id` (asal, dikredit) dan `account_paid_to_id` (tujuan, didebit) pada jenis ini adalah isian
 * pengguna, tidak seperti `receive`/`pay` yang kolom akunnya diisi engine (Q-P2-23).
 */
final class InternalTransferAccounts {
    /** Nilai `accounts.account_type` yang dianggap rekening kas/bank. */
    public const ACCOUNT_TYPES = ['cash', 'bank'];

    /** Nama kolom/isian jumlah diterima rekening tujuan. */
    public const RECEIVED_FIELD = 'transfer_received_amount';

    public function __construct(private readonly FxEngine $fx) {}

    /**
     * Mata uang sebuah akun; `currency_code` kosong = mata uang dasar perusahaan.
     */
    public function currencyOf(Account $account): ?string {
        return $account->currency_code === null || $account->currency_code === '' ? $this->fx->baseCurrency() : $account->currency_code;
    }

    /**
     * Mata uang rekening tujuan, atau null bila akunnya tidak ditemukan.
     */
    public function destinationCurrency(mixed $toId): ?string {
        $account = $this->filled($toId) ? Account::query()->withoutGlobalScopes()->find($toId) : null;

        return $account === null ? null : $this->currencyOf($account);
    }

    /**
     * Apakah transfer ini lintas mata uang (mata uang rekening tujuan berbeda dari mata uang pembayaran).
     */
    public function isCrossCurrency(mixed $toId, ?string $currencyCode): bool {
        $destination = $this->destinationCurrency($toId);
        $currency    = $currencyCode === null || $currencyCode === '' ? $this->fx->baseCurrency() : $currencyCode;

        return $destination !== null && $currency !== null && $destination !== $currency;
    }

    /**
     * Konversi jumlah diterima ke mata uang dasar pada kurs master hari dokumen (tipe `transaction`).
     *
     * @throws NoExchangeRateException
     */
    public function convertReceived(string $amount, string $destinationCurrency, mixed $date): FxConversion {
        $base = (string) $this->fx->baseCurrency();
        $day  = Carbon::parse(app(FiscalPeriodService::class)->documentDay($date))->startOfDay();

        return $this->fx->convert($amount, $destinationCurrency, $base, $day, RateType::Transaction);
    }

    /**
     * Masalah pertama yang ditemukan, atau null bila akun sah. Kunci pesan di bawah `finances/paymentEntry.errors`.
     *
     * @param  mixed  $date  tanggal pembayaran; null = pemeriksaan kurs master tujuan dilewati
     * @return array{0: string, 1: string}|null [field, kunci pesan]
     */
    public function problem(mixed $fromId, mixed $toId, ?string $currencyCode, mixed $receivedAmount = null, mixed $date = null): ?array {
        $from = $this->filled($fromId) ? (string) $fromId : null;
        $to   = $this->filled($toId) ? (string) $toId : null;

        if ($from === null) {
            return ['account_paid_from', 'transfer_account_required'];
        }
        if ($to === null) {
            return ['account_paid_to', 'transfer_account_required'];
        }
        if ($from === $to) {
            return ['account_paid_to', 'transfer_same_account'];
        }

        $currency    = $currencyCode === null || $currencyCode === '' ? $this->fx->baseCurrency() : $currencyCode;
        $destination = null;
        foreach ([['account_paid_from', $from], ['account_paid_to', $to]] as [$field, $id]) {
            $account = Account::query()->withoutGlobalScopes()->find($id);
            if ($account === null || $account->deleted_at !== null || $account->is_group || $account->is_disabled || ! \in_array($account->account_type, self::ACCOUNT_TYPES, true)) {
                return [$field, 'transfer_account_not_cash_bank'];
            }
            $accountCurrency = $this->currencyOf($account);
            if ($field === 'account_paid_to') {
                $destination = $accountCurrency;

                continue;
            }
            if ($currency !== null && $accountCurrency !== $currency) {
                return [$field, 'transfer_account_currency'];
            }
        }

        if ($destination === null || $currency === null || $destination === $currency) {
            return null;
        }

        return $this->crossCurrencyProblem($destination, $receivedAmount, $date);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function crossCurrencyProblem(string $destination, mixed $receivedAmount, mixed $date): ?array {
        $received = $this->numeric($receivedAmount);
        if ($receivedAmount !== null && $receivedAmount !== '' && $received === null) {
            return [self::RECEIVED_FIELD, 'transfer_received_format'];
        }
        if ($received === null || Decimal::compare($received, '0') <= 0) {
            return [self::RECEIVED_FIELD, 'transfer_received_required'];
        }
        $minorUnit = DocumentTaxSnapshot::minorUnitFor($destination);
        if (Decimal::compare(Decimal::roundHalfUp($received, $minorUnit), $received) !== 0) {
            return [self::RECEIVED_FIELD, 'transfer_received_precision'];
        }

        if ($date !== null && $destination !== $this->fx->baseCurrency()) {
            try {
                $this->convertReceived($received, $destination, $date);
            } catch (NoExchangeRateException) {
                return ['account_paid_to', 'transfer_destination_rate_missing'];
            }
        }

        return null;
    }

    /**
     * @throws ValidationException pada field yang bermasalah
     */
    public function assert(mixed $fromId, mixed $toId, ?string $currencyCode, mixed $receivedAmount = null, mixed $date = null): void {
        $problem = $this->problem($fromId, $toId, $currencyCode, $receivedAmount, $date);
        if ($problem !== null) {
            throw ValidationException::withMessages([$problem[0] => __("finances/paymentEntry.errors.{$problem[1]}")]);
        }
    }

    private function numeric(mixed $value): ?string {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        try {
            return Decimal::normalize(\is_string($value) ? $value : (float) $value);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function filled(mixed $value): bool {
        return \is_string($value) && $value !== '';
    }
}
