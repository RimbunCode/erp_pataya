<?php

namespace App\Services\Report\Finance;

/**
 * Neraca Saldo siap tampil (Finance Fase 5, Task 4.1, Requirement 2.1-2.3).
 */
final class TrialBalanceStatement {
    /**
     * @param  list<StatementNode>  $roots
     * @param  array{opening_debit: string, opening_credit: string, debit: string, credit: string, closing_debit: string, closing_credit: string}  $totals
     *                                                                                                                                                      saldo awal/akhir dipisah menurut sisi saldo tiap akun; `debit`/`credit` adalah mutasi dalam rentang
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
