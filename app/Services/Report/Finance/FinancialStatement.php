<?php

namespace App\Services\Report\Finance;

use Brick\Math\BigDecimal;

/**
 * Laba Rugi atau Neraca siap tampil (Finance Fase 5, Task 5.1-5.2).
 */
final class FinancialStatement {
    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, list<BigDecimal|null>>  $totals  kunci => nilai tersaji per kolom (laporan, lalu pembanding)
     * @param  array<string, list<string>>  $warnings  jenis masalah klasifikasi => nomor akun yang kena
     * @param  bool  $treeInconsistent  `lft`/`rgt` tidak sejalan dengan `parent_id`
     * @param  list<list<string>>  $unclassifiedAccounts  Neraca: per kolom, nomor akun bernilai yang belum terklasifikasi
     */
    public function __construct(
        public readonly array $lines,
        public readonly array $totals,
        public readonly array $warnings,
        public readonly bool $treeInconsistent,
        public readonly array $unclassifiedAccounts = [],
    ) {}

    public function total(string $key, int $column = 0): ?BigDecimal {
        return $this->totals[$key][$column] ?? null;
    }
}
