<?php

namespace App\Services\Report\Finance;

/**
 * Neraca Saldo siap tampil (Finance Fase 5, Task 4.1, Requirement 2.1-2.3).
 */
final class TrialBalanceStatement {
    /**
     * @param  list<StatementNode>  $roots
     * @param  array<string, string>  $totals  kunci `opening_debit`, `opening_credit`, `debit`, `credit`, `closing_debit`, dan
     *                                         `closing_credit` (saldo awal/akhir dipisah menurut sisi saldo tiap akun; `debit`/`credit` adalah mutasi
     *                                         dalam rentang), ditambah `closing_entry_debit` dan `closing_entry_credit` (jurnal penutup tahun buku yang
     *                                         dipisah dari mutasi, D-4) hanya bila rentang memuatnya
     * @param  list<string>  $accountsWithoutBalanceType  kode akun tanpa saldo normal yang punya nilai (disajikan sebagai debit)
     * @param  bool  $treeInconsistent  `lft`/`rgt` tidak sejalan dengan `parent_id`
     */
    public function __construct(
        public readonly array $roots,
        public readonly array $totals,
        public readonly array $accountsWithoutBalanceType,
        public readonly bool $treeInconsistent,
    ) {}

    /**
     * Ada jurnal penutup tahun buku yang dipisah dari mutasi pada rentang ini (kolom penutup tampil bila ya).
     */
    public function hasClosingEntries(): bool {
        return \array_key_exists('closing_entry_debit', $this->totals);
    }

    /**
     * @return list<StatementNode>
     */
    public function nodes(): array {
        $nodes = [];
        foreach ($this->roots as $root) {
            array_push($nodes, ...$root->flatten());
        }

        return $nodes;
    }
}
