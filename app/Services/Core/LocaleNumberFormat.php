<?php

namespace App\Services\Core;

/**
 * Pemisah angka mengikuti bahasa pengguna; jumlah desimal tetap dari pola perusahaan (`default_number_format`).
 * Keputusan pemilik produk 24 Desember 2026 (QA T-LANG-14).
 */
final class LocaleNumberFormat {
    /** @return array{group: string, decimal: string} */
    public static function separators(?string $locale): array {
        return $locale === 'id' ? ['group' => '.', 'decimal' => ','] : ['group' => ',', 'decimal' => '.'];
    }

    /** Pola perusahaan (mis. `#.###,##`) dengan pemisah menurut bahasa. */
    public static function pattern(string $companyPattern, ?string $locale): string {
        ['group' => $group, 'decimal' => $decimal] = self::separators($locale);

        // Digit sesudah pemisah terakhir adalah desimal, kecuali satu-satunya pemisah diikuti tepat tiga digit (ribuan);
        // sama dengan `parseNumberFormat` di frontend.
        $parts    = preg_split('/[^#0]/', trim($companyPattern));
        $decimals = \count($parts) < 2 || (\count($parts) === 2 && \strlen($parts[1]) === 3) ? '' : end($parts);

        return "#{$group}###" . ($decimals === '' ? '' : $decimal . $decimals);
    }

    public static function format(float $value, int $decimals, ?string $locale = null): string {
        ['group' => $group, 'decimal' => $decimal] = self::separators($locale ?? app()->getLocale());

        return number_format($value, $decimals, $decimal, $group);
    }
}
