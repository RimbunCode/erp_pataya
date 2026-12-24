<?php

namespace App\Enums;

use App\Services\Report\Finance\StatementSection;

/**
 * Kategori arus kas akun neraca (Finance Fase 5, Task 6.1, Requirement 6.1; D-20). Nilainya diisi pengguna, dengan isian
 * awal akun bawaan dari `AccountSeeder`; akun tanpa nilai dianggap belum berkategori.
 *
 * - Operating: perubahan saldonya masuk perubahan modal kerja pada aktivitas operasi.
 * - Investing / Financing: perubahan saldonya masuk aktivitas investasi / pendanaan.
 * - Cash: akun kas dan setara kas; perubahan saldonya adalah angka yang harus dijelaskan laporan.
 * - NonCashAdjustment: penyesuaian non-kas pada aktivitas operasi (mis. Akumulasi Penyusutan).
 * - None: sengaja tidak masuk aktivitas mana pun; bila saldonya berubah, perubahannya tampil sebagai belum
 *   terklasifikasi.
 */
enum CashFlowCategory: string {
    case Operating         = 'operating';
    case Investing         = 'investing';
    case Financing         = 'financing';
    case Cash              = 'cash';
    case NonCashAdjustment = 'non_cash_adjustment';
    case None              = 'none';

    /** `account_type` yang disarankan berkategori `Cash`. */
    public const SUGGESTED_CASH_ACCOUNT_TYPES = ['cash', 'bank'];

    /** @return list<string> */
    public static function values(): array {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Kategori hanya berarti pada akun neraca: akun laba rugi sudah terhitung dalam laba bersih, sehingga memberinya
     * kategori akan menghitungnya dua kali.
     */
    public static function appliesTo(?string $reportType): bool {
        return $reportType === StatementSection::REPORT_BALANCE_SHEET;
    }
}
