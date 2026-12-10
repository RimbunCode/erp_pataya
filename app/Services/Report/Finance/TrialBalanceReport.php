<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use Illuminate\Support\Facades\DB;

/**
 * Isi laporan Neraca Saldo (Finance Fase 5, Task 4.1-4.3), dipakai halaman dan ekspor.
 */
final class TrialBalanceReport {
    public const KEY = 'trial_balance';

    public function __construct(
        private readonly BalanceReader $balances,
        private readonly FinancialStatementBuilder $builder,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
    ) {}

    /**
     * @return array{statement: TrialBalanceStatement, checks: list<array<string, mixed>>, notices: list<array<string, mixed>>}
     */
    public function build(TrialBalanceFilter $filter, PermissionChecker $permissions): array {
        // Satu transaksi agar saldo, pohon, dan catatan berasal dari keadaan yang sama (MySQL REPEATABLE READ).
        return DB::transaction(function () use ($filter, $permissions): array {
            $statement = $this->builder->trialBalance(
                $this->balances->trialBalance($filter->range(), $filter->branchId(), $filter->includeLegacyUnbalanced(), null, ! $filter->includeClosing()),
                $filter->onlyActive(),
            );
            $notices = $this->notices->for($filter, $permissions, openingBalance: true);

            if ($statement->accountsWithoutBalanceType !== []) {
                $notices[] = $this->notices->notice('no_balance_type', __('report.finance.notice.no_balance_type', [
                    'accounts' => implode(', ', $statement->accountsWithoutBalanceType),
                ]));
            }
            if ($statement->treeInconsistent) {
                $notices[] = $this->notices->notice('tree', __('report.finance.notice.tree'));
            }

            return ['statement' => $statement, 'checks' => $this->checker->trialBalance($statement), 'notices' => $notices];
        });
    }
}
