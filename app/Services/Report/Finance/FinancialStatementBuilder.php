<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Merakit laporan hierarkis dari pohon akun dan saldo `BalanceReader` (Finance Fase 5, Task 4.1: bagian Neraca Saldo).
 *
 * Rollup menjumlahkan saldo mentah (debit - kredit) akun itu sendiri dan seluruh turunannya, baru kemudian disajikan
 * menurut `balance_type` tiap baris; dengan begitu anak yang saldo normalnya berbeda dari induknya (mis. akun kontra)
 * otomatis mengurangi induk. Pohon disusun dari `parent_id`; `lft`/`rgt` diturunkan darinya dan hanya diperiksa
 * kesesuaiannya. Akun yang sudah dihapus (soft delete) ikut selama dirinya atau turunannya punya nilai, karena baris
 * jurnalnya masih ada di buku besar.
 */
final class FinancialStatementBuilder {
    private const AMOUNTS = ['opening', 'debit', 'credit', 'closing'];

    /**
     * @param  array<string, array<string, string>>  $balances  keluaran `BalanceReader::trialBalance`
     */
    public function trialBalance(array $balances, bool $onlyActive = false): TrialBalanceStatement {
        $accounts = DB::table('accounts')
            ->orderBy('lft')
            ->orderBy('account_number')
            ->get(['id', 'parent_id', 'lft', 'rgt', 'account_number', 'account_name', 'balance_type', 'deleted_at'])
            ->keyBy('id')
            ->all();

        $children = [];
        $rootIds  = [];
        foreach ($accounts as $id => $account) {
            if ($account->parent_id !== null && $account->parent_id !== $account->id && isset($accounts[$account->parent_id])) {
                $children[$account->parent_id][] = $id;
            } else {
                $rootIds[] = $id;
            }
        }

        $visited = [];
        $roots   = [];
        $build   = function (string $id, ?string $parentId, int $level) use (&$build, &$visited, $accounts, $children, $balances, $onlyActive): ?array {
            $visited[$id] = true;
            $account      = $accounts[$id];
            $own          = $balances[$id] ?? null;
            $raw          = [
                'opening' => AccountBalanceBucket::amount($own['opening_balance'] ?? null),
                'debit'   => AccountBalanceBucket::amount($own['debit'] ?? null),
                'credit'  => AccountBalanceBucket::amount($own['credit'] ?? null),
                'closing' => AccountBalanceBucket::amount($own['closing_balance'] ?? null),
            ];
            $ownRaw = $raw;
            $active = $own !== null;
            $nodes  = [];

            foreach ($children[$id] ?? [] as $childId) {
                if (isset($visited[$childId])) {
                    continue;
                }
                $child = $build($childId, $id, $level + 1);
                if ($child === null) {
                    continue;
                }
                foreach (self::AMOUNTS as $key) {
                    $raw[$key] = $raw[$key]->plus($child['raw'][$key]);
                }
                $active  = $active || $child['active'];
                $nodes[] = $child['node'];
            }

            $keep = $active || (! $onlyActive && ($account->deleted_at === null || $nodes !== []));
            if (! $keep) {
                return null;
            }

            return [
                'raw'    => $raw,
                'active' => $active,
                'node'   => new StatementNode(
                    accountId: $id,
                    parentId: $parentId,
                    code: (string) $account->account_number,
                    label: (string) $account->account_name,
                    level: $level,
                    balanceType: $account->balance_type === AccountBalanceSign::CREDIT ? AccountBalanceSign::CREDIT : AccountBalanceSign::DEBIT,
                    amounts: $this->present($raw, $account->balance_type),
                    children: $nodes,
                    ownAmounts: $nodes !== [] && $this->hasValue($ownRaw) ? $this->present($ownRaw, $account->balance_type) : null,
                ),
            ];
        };

        // Akar dulu; akun yang tidak tercapai (rantai induk melingkar) tetap dimunculkan sebagai akar.
        foreach ([...$rootIds, ...array_keys($accounts)] as $id) {
            if (isset($visited[$id])) {
                continue;
            }
            $root = $build((string) $id, null, 0);
            if ($root !== null) {
                $roots[] = $root['node'];
            }
        }

        return new TrialBalanceStatement(
            roots: $roots,
            totals: $this->totals($balances),
            accountsWithoutBalanceType: $this->withoutBalanceType($accounts, $balances),
            treeInconsistent: $this->treeInconsistent($accounts),
        );
    }

    /**
     * Saldo mentah (debit - kredit) yang disajikan menurut saldo normal akun; mutasi tetap apa adanya.
     *
     * @param  array<string, BigDecimal>  $raw
     * @return array<string, string>
     */
    private function present(array $raw, ?string $balanceType): array {
        return [
            'opening' => (string) AccountBalanceSign::present($raw['opening'], $balanceType),
            'debit'   => (string) $raw['debit'],
            'credit'  => (string) $raw['credit'],
            'closing' => (string) AccountBalanceSign::present($raw['closing'], $balanceType),
        ];
    }

    /**
     * @param  array<string, BigDecimal>  $raw
     */
    private function hasValue(array $raw): bool {
        foreach ($raw as $amount) {
            if (! $amount->isZero()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Total dihitung dari saldo per akun (bukan dari baris pohon), sehingga tidak ada yang terhitung dua kali.
     *
     * @param  array<string, array<string, string>>  $balances
     * @return array{opening_debit: string, opening_credit: string, debit: string, credit: string, closing_debit: string, closing_credit: string}
     */
    private function totals(array $balances): array {
        $zero   = AccountBalanceBucket::amount(null);
        $totals = array_fill_keys(['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'], $zero);

        foreach ($balances as $balance) {
            foreach (['opening', 'closing'] as $side) {
                $value = AccountBalanceBucket::amount($balance["{$side}_balance"]);
                $key   = $value->isNegative() ? "{$side}_credit" : "{$side}_debit";

                $totals[$key] = $totals[$key]->plus($value->abs());
            }
            $totals['debit']  = $totals['debit']->plus(AccountBalanceBucket::amount($balance['debit']));
            $totals['credit'] = $totals['credit']->plus(AccountBalanceBucket::amount($balance['credit']));
        }

        return array_map(fn (BigDecimal $total) => (string) $total, $totals);
    }

    /**
     * @param  array<string, stdClass>  $accounts
     * @param  array<string, array<string, string>>  $balances
     * @return list<string>
     */
    private function withoutBalanceType(array $accounts, array $balances): array {
        $codes = [];
        foreach (array_keys($balances) as $id) {
            if (isset($accounts[$id]) && ! \in_array($accounts[$id]->balance_type, [AccountBalanceSign::DEBIT, AccountBalanceSign::CREDIT], true)) {
                $codes[] = (string) $accounts[$id]->account_number;
            }
        }

        return $codes;
    }

    /**
     * @param  array<string, stdClass>  $accounts
     */
    private function treeInconsistent(array $accounts): bool {
        foreach ($accounts as $account) {
            $parent = $account->parent_id === null ? null : ($accounts[$account->parent_id] ?? null);
            if ($parent !== null && ! ($parent->lft < $account->lft && $account->rgt < $parent->rgt)) {
                return true;
            }
        }

        return false;
    }
}
