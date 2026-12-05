<?php

namespace App\Services\Report\Finance;

use App\Enums\CashFlowCategory;

/**
 * Tempat sebuah akun pada Arus Kas metode tidak langsung (Finance Fase 5, Task 6.2, Requirement 6.2-6.4). Setiap akun
 * masuk tepat satu tempat, sehingga perubahan kas selalu dapat dijelaskan seluruhnya. Hanya `report_type` dan
 * `cash_flow_category` yang dipakai, tidak pernah nama, nomor, atau jenis akun.
 *
 * Akun laba rugi selalu bagian dari laba bersih, apa pun kategorinya. Selain itu, yang tidak berkategori, berkategori
 * `none`, atau tidak diketahui jenis laporannya menjadi "belum terklasifikasi".
 */
final class CashFlowPlacement {
    public const PROFIT_LOSS     = 'cf_profit_loss';
    public const CASH            = 'cf_cash';
    public const NON_CASH        = 'cf_non_cash';
    public const WORKING_CAPITAL = 'cf_working_capital';
    public const INVESTING       = 'cf_investing';
    public const FINANCING       = 'cf_financing';
    public const UNCLASSIFIED    = 'cf_unclassified';

    public static function of(?string $reportType, ?string $category): string {
        if ($reportType === StatementSection::REPORT_PROFIT_LOSS) {
            return self::PROFIT_LOSS;
        }
        if (! CashFlowCategory::appliesTo($reportType)) {
            return self::UNCLASSIFIED;
        }

        return match (CashFlowCategory::tryFrom((string) $category)) {
            CashFlowCategory::Cash              => self::CASH,
            CashFlowCategory::NonCashAdjustment => self::NON_CASH,
            CashFlowCategory::Operating         => self::WORKING_CAPITAL,
            CashFlowCategory::Investing         => self::INVESTING,
            CashFlowCategory::Financing         => self::FINANCING,
            default                             => self::UNCLASSIFIED,
        };
    }
}
