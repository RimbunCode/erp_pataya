<?php

namespace App\Services\Report\Finance;

/**
 * Satu baris laporan hierarkis (Finance Fase 5, Task 4.1). Angka berupa string desimal 4 digit yang sudah disajikan
 * menurut `balance_type` akun; untuk Neraca Saldo kuncinya `opening`, `debit`, `credit`, `closing`.
 */
final class StatementNode {
    /**
     * @param  array<string, string>  $amounts
     * @param  list<StatementNode>  $children
     * @param  array<string, string>|null  $ownAmounts  bagian akun itu sendiri pada baris induk yang punya baris
     *                                                  jurnal sendiri; sama dengan Buku Besar akun itu
     */
    public function __construct(
        public readonly string $accountId,
        public readonly ?string $parentId,
        public readonly string $code,
        public readonly string $label,
        public readonly int $level,
        public readonly string $balanceType,
        public readonly array $amounts,
        public readonly array $children,
        public readonly ?array $ownAmounts = null,
    ) {}

    /** Baris induk: angkanya gabungan dirinya dan seluruh turunannya. */
    public function isTotal(): bool {
        return $this->children !== [];
    }

    /**
     * Dirinya diikuti turunannya, urut tampil.
     *
     * @return list<StatementNode>
     */
    public function flatten(): array {
        $nodes = [$this];
        foreach ($this->children as $child) {
            array_push($nodes, ...$child->flatten());
        }

        return $nodes;
    }
}
