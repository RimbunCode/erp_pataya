<?php

namespace App\Services\Report\Finance;

use Brick\Math\BigDecimal;

/**
 * Laba Rugi, Neraca, atau Arus Kas siap tampil (Finance Fase 5, Task 5.1-5.2 dan 6.2).
 */
final class FinancialStatement {
    /**
     * @param  list<StatementLine>  $lines
     * @param  array<string, list<BigDecimal|null>>  $totals  kunci => nilai tersaji per kolom (laporan, lalu pembanding)
     * @param  array<string, list<string>>  $warnings  jenis masalah klasifikasi => nomor akun yang kena
     * @param  bool  $treeInconsistent  `lft`/`rgt` tidak sejalan dengan `parent_id`
     * @param  list<list<string>>  $unclassifiedAccounts  Neraca dan Arus Kas: per kolom, nomor akun bernilai yang belum
     *                                                    terklasifikasi
     * @param  bool  $hasCashAccount  Arus Kas: ada akun berkategori kas, sehingga perubahan kas dapat dibandingkan
     * @param  list<bool>  $uncategorizedOnly  Arus Kas: per kolom, satu-satunya penyebab selisih adalah akun yang belum
     *                                         berkategori
     */
    public function __construct(
        public readonly array $lines,
        public readonly array $totals,
        public readonly array $warnings,
        public readonly bool $treeInconsistent,
        public readonly array $unclassifiedAccounts = [],
        public readonly bool $hasCashAccount = true,
        public readonly array $uncategorizedOnly = [],
    ) {}

    public function total(string $key, int $column = 0): ?BigDecimal {
        return $this->totals[$key][$column] ?? null;
    }
}
