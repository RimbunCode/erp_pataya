<?php

namespace App\Services\Report\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Satu baris Laba Rugi atau Neraca, sudah diratakan dan urut tampil (induk selalu sebelum anaknya), dipakai halaman dan
 * ekspor (Finance Fase 5, Task 5, Requirement 11.3). Uang berupa string desimal 4 digit yang sudah disajikan menurut
 * sisi bagiannya; `percent` 2 digit.
 */
final class StatementLine {
    public const SECTION = 'section';
    public const ACCOUNT = 'account';
    public const OWN     = 'own';
    public const VIRTUAL = 'virtual';
    public const TOTAL   = 'total';
    public const RESULT  = 'result';

    private function __construct(
        public readonly string $id,
        public readonly ?string $parentId,
        public readonly string $kind,
        public readonly int $level,
        public readonly string $label,
        public readonly ?string $code,
        public readonly ?string $accountId,
        public readonly bool $hasChildren,
        public readonly ?string $amount,
        public readonly ?string $comparative,
        public readonly ?string $difference,
        public readonly ?string $percent,
    ) {}

    /**
     * @param  list<BigDecimal|null>  $columns  nilai tersaji: [laporan] atau [laporan, pembanding]; kosong = baris judul
     */
    public static function make(
        string $id,
        string $kind,
        string $label,
        array $columns = [],
        ?string $parentId = null,
        int $level = 0,
        ?string $code = null,
        ?string $accountId = null,
        bool $hasChildren = false,
    ): self {
        $current     = $columns[0] ?? null;
        $comparative = $columns[1] ?? null;
        $difference  = $current === null || $comparative === null ? null : $current->minus($comparative);

        return new self(
            id: $id,
            parentId: $parentId,
            kind: $kind,
            level: $level,
            label: $label,
            code: $code,
            accountId: $accountId,
            hasChildren: $hasChildren,
            amount: $current === null ? null : (string) $current,
            comparative: $comparative === null ? null : (string) $comparative,
            difference: $difference === null ? null : (string) $difference,
            percent: self::percent($difference, $comparative),
        );
    }

    /**
     * Selisih terhadap nilai mutlak pembanding, sehingga tandanya mengikuti arah perubahan; tidak ada bila pembanding nol.
     */
    private static function percent(?BigDecimal $difference, ?BigDecimal $comparative): ?string {
        if ($difference === null || $comparative === null || $comparative->isZero()) {
            return null;
        }

        return (string) $difference->multipliedBy(100)->dividedBy($comparative->abs(), 2, RoundingMode::HalfUp);
    }

    /**
     * @return array<string, mixed> props baris halaman
     */
    public function toArray(): array {
        return get_object_vars($this);
    }
}
