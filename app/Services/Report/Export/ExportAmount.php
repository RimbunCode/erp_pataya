<?php

namespace App\Services\Report\Export;

use App\Services\Core\LocaleNumberFormat;

/**
 * Uang dari string desimal, diformat tanpa konversi ke `float`: minimal 2 angka desimal, selebihnya hanya bila tidak
 * nol. CSV memakai titik desimal tanpa pemisah ribuan; PDF memakai pemisah menurut bahasa
 * pengguna (`LocaleNumberFormat`) seperti ekspor laporan lain.
 */
final class ExportAmount implements ExportValue {
    private const MIN_DECIMALS = 2;

    public function __construct(private readonly string $amount) {}

    public function forExport(bool $csv): string {
        $negative             = str_starts_with($this->amount, '-');
        [$integer, $decimals] = array_pad(explode('.', ltrim($this->amount, '-'), 2), 2, '');
        $decimals             = str_pad(rtrim($decimals, '0'), self::MIN_DECIMALS, '0');

        ['group' => $group, 'decimal' => $decimal] = LocaleNumberFormat::separators(app()->getLocale());
        if (! $csv) {
            $integer = strrev(implode($group, str_split(strrev($integer), 3)));
        }

        return ($negative ? '-' : '') . $integer . ($csv ? '.' : $decimal) . $decimals;
    }
}
