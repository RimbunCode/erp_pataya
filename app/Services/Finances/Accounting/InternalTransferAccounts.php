<?php

namespace App\Services\Finances\Accounting;

use App\Models\Finances\Account;
use App\Services\Finances\Currency\FxEngine;
use Illuminate\Validation\ValidationException;

/**
 * Aturan akun asal dan akun tujuan Payment Entry `internal_transfer` (pemindahan dana antar rekening; keputusan pemilik
 * produk 13 Desember 2026, T-4). Satu titik aturan dipakai `PaymentEntryRequest` (saat menyimpan) dan
 * `PaymentEntryService` (jaring pengaman saat menyimpan, mengajukan, dan menyetujui, di bawah kunci baris):
 *
 * - kedua akun wajib diisi dan tidak boleh sama;
 * - akun harus ada, tidak terhapus, bukan akun induk (group), tidak nonaktif, dan berjenis `cash` atau `bank`;
 * - mata uang akun harus sama dengan mata uang pembayaran; `currency_code` akun yang kosong berarti mata uang dasar
 *   perusahaan (sama dengan `FxRevaluationService`). Transfer lintas mata uang (selisih kurs sungguhan) belum didukung
 *   (T-4a), sehingga transfer valas wajib memakai dua akun bermata uang itu.
 *
 * Kolom `account_paid_from_id` (asal, dikredit) dan `account_paid_to_id` (tujuan, didebit) pada jenis ini adalah isian
 * pengguna, tidak seperti `receive`/`pay` yang kolom akunnya diisi engine (Q-P2-23).
 */
final class InternalTransferAccounts {
    /** Nilai `accounts.account_type` yang dianggap rekening kas/bank. */
    public const ACCOUNT_TYPES = ['cash', 'bank'];

    public function __construct(private readonly FxEngine $fx) {}

    /**
     * Masalah pertama yang ditemukan, atau null bila akun sah. Kunci pesan di bawah `finances/paymentEntry.errors`.
     *
     * @return array{0: string, 1: string}|null [field, kunci pesan]
     */
    public function problem(mixed $fromId, mixed $toId, ?string $currencyCode): ?array {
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

        $currency = $currencyCode === null || $currencyCode === '' ? $this->fx->baseCurrency() : $currencyCode;
        foreach ([['account_paid_from', $from], ['account_paid_to', $to]] as [$field, $id]) {
            $account = Account::query()->withoutGlobalScopes()->find($id);
            if ($account === null || $account->deleted_at !== null || $account->is_group || $account->is_disabled || ! \in_array($account->account_type, self::ACCOUNT_TYPES, true)) {
                return [$field, 'transfer_account_not_cash_bank'];
            }
            $accountCurrency = $account->currency_code === null || $account->currency_code === '' ? $this->fx->baseCurrency() : $account->currency_code;
            if ($currency !== null && $accountCurrency !== $currency) {
                return [$field, 'transfer_account_currency'];
            }
        }

        return null;
    }

    /**
     * @throws ValidationException pada field akun yang bermasalah
     */
    public function assert(mixed $fromId, mixed $toId, ?string $currencyCode): void {
        $problem = $this->problem($fromId, $toId, $currencyCode);
        if ($problem !== null) {
            throw ValidationException::withMessages([$problem[0] => __("finances/paymentEntry.errors.{$problem[1]}")]);
        }
    }

    private function filled(mixed $value): bool {
        return \is_string($value) && $value !== '';
    }
}
