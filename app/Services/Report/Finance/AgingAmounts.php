<?php

namespace App\Services\Report\Finance;

use Brick\Math\BigDecimal;

/**
 * Jumlah umur satu baris: lima kelompok umur, uang muka, kredit terbuka, penyesuaian revaluasi, dan netonya (kelompok umur
 * dikurangi uang muka dan kredit, ditambah penyesuaian revaluasi). Uang muka dan kredit disimpan positif sebagai pengurang.
 */
final class AgingAmounts {
    public const ADVANCE     = 'advance';
    public const CREDIT      = 'credit';
    public const REVALUATION = 'revaluation';
    public const TOTAL       = 'total';

    /** Urutan kolom pada halaman dan ekspor. */
    public const COLUMNS = [...AgingBuckets::COLUMNS, self::ADVANCE, self::CREDIT, self::REVALUATION, self::TOTAL];

    private const SCALE = 4;

    /** @var array<string, BigDecimal> */
    private array $values = [];

    /** Bagian sebuah tagihan pada satu kelompok umur. */
    public function addDue(string $bucket, BigDecimal $amount): void {
        $this->plus($bucket, $amount);
        $this->plus(self::TOTAL, $amount);
    }

    /** Uang muka atau kredit terbuka: pengurang neto. */
    public function addDeduction(string $column, BigDecimal $amount): void {
        $this->plus($column, $amount);
        $this->plus(self::TOTAL, $amount->negated());
    }

    /**
     * Penyesuaian revaluasi unrealized FX (Finance Fase 6, Requirement 4.9): penyesuaian nilai dasar bertanda sesuai
     * sisi penyajian (positif = menambah yang terutang), terpisah dari kelompok umur; ikut neto.
     */
    public function addRevaluation(BigDecimal $amount): void {
        $this->plus(self::REVALUATION, $amount);
        $this->plus(self::TOTAL, $amount);
    }

    public function add(self $other): void {
        foreach ($other->values as $column => $amount) {
            $this->plus($column, $amount);
        }
    }

    public function get(string $column): BigDecimal {
        return $this->values[$column] ?? BigDecimal::zero()->toScale(self::SCALE);
    }

    /**
     * @return array<string, string> kolom => string 4 desimal
     */
    public function toArray(): array {
        $values = [];
        foreach (self::COLUMNS as $column) {
            $values[$column] = (string) $this->get($column)->toScale(self::SCALE);
        }

        return $values;
    }

    private function plus(string $column, BigDecimal $amount): void {
        $this->values[$column] = $this->get($column)->plus($amount);
    }
}
