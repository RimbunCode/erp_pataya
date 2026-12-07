<?php

namespace App\Services\Report\Finance;

/**
 * Bagian Laba Rugi dan Neraca (Finance Fase 5, Task 5.1-5.2). Penempatan akun hanya memakai klasifikasinya
 * (`report_type`, `root_type`, `account_type`), tidak pernah nama atau nomor akun. Akun yang klasifikasinya tidak cukup
 * masuk bagian "belum terklasifikasi" supaya tetap terlihat.
 */
final class StatementSection {
    public const REVENUE              = 'revenue';
    public const COGS                 = 'cogs';
    public const EXPENSE              = 'expense';
    public const PL_UNCLASSIFIED      = 'pl_unclassified';
    public const UNREALIZED_FX        = 'unrealized_fx';
    public const ASSET                = 'asset';
    public const LIABILITY            = 'liability';
    public const EQUITY               = 'equity';
    public const BS_UNCLASSIFIED      = 'bs_unclassified';
    public const REPORT_BALANCE_SHEET = 'balance_sheet';
    public const REPORT_PROFIT_LOSS   = 'profit_and_loss';
    public const COGS_ACCOUNT_TYPE    = 'cost_of_goods_sold';

    /** `report_type` yang diharapkan untuk tiap `root_type`. */
    private const EXPECTED_REPORT = [
        'asset'     => self::REPORT_BALANCE_SHEET,
        'liability' => self::REPORT_BALANCE_SHEET,
        'equity'    => self::REPORT_BALANCE_SHEET,
        'income'    => self::REPORT_PROFIT_LOSS,
        'expense'   => self::REPORT_PROFIT_LOSS,
    ];

    /** Bagian yang disajikan kredit - debit; sisanya debit - kredit. */
    private const CREDIT_SIDE = [self::REVENUE, self::PL_UNCLASSIFIED, self::UNREALIZED_FX, self::LIABILITY, self::EQUITY];

    /**
     * Bagian Laba Rugi; null bila akun bukan akun laba rugi.
     */
    public static function profitAndLoss(?string $reportType, ?string $rootType, ?string $accountType): ?string {
        if ($reportType !== self::REPORT_PROFIT_LOSS) {
            return null;
        }
        if ($accountType === self::COGS_ACCOUNT_TYPE) {
            return self::COGS;
        }

        return match ($rootType) {
            'income'  => self::REVENUE,
            'expense' => self::EXPENSE,
            default   => self::PL_UNCLASSIFIED,
        };
    }

    /**
     * Bagian Neraca; null untuk akun laba rugi (masuk lewat baris laba virtual). Akun yang `report_type`-nya bukan salah
     * satu dari keduanya masuk "belum terklasifikasi".
     */
    public static function balanceSheet(?string $reportType, ?string $rootType): ?string {
        if ($reportType === self::REPORT_PROFIT_LOSS) {
            return null;
        }
        if ($reportType !== self::REPORT_BALANCE_SHEET) {
            return self::BS_UNCLASSIFIED;
        }

        return match ($rootType) {
            'asset'     => self::ASSET,
            'liability' => self::LIABILITY,
            'equity'    => self::EQUITY,
            default     => self::BS_UNCLASSIFIED,
        };
    }

    public static function isKnownReportType(?string $reportType): bool {
        return $reportType === self::REPORT_BALANCE_SHEET || $reportType === self::REPORT_PROFIT_LOSS;
    }

    public static function expectedReportType(?string $rootType): ?string {
        return self::EXPECTED_REPORT[$rootType] ?? null;
    }

    public static function isUnclassified(string $section): bool {
        return $section === self::PL_UNCLASSIFIED || $section === self::BS_UNCLASSIFIED;
    }

    /** Sisi penyajian bagian: `AccountBalanceSign::CREDIT` atau `DEBIT`. */
    public static function side(string $section): string {
        return \in_array($section, self::CREDIT_SIDE, true) ? AccountBalanceSign::CREDIT : AccountBalanceSign::DEBIT;
    }
}
