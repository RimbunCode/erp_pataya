<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use Illuminate\Support\Facades\DB;

/**
 * Isi laporan Laba Rugi (Finance Fase 5, Task 5.1 dan 5.3), dipakai halaman dan ekspor.
 */
final class IncomeStatementReport {
    public const KEY = 'income_statement';

    public function __construct(
        private readonly BalanceReader $balances,
        private readonly FinancialStatementBuilder $builder,
        private readonly LedgerEarnings $earnings,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
    ) {}

    /**
     * @return array{statement: FinancialStatement, columns: array{current: string, comparative: string|null}, checks: list<array<string, mixed>>, notices: list<array<string, mixed>>}
     */
    public function build(IncomeStatementFilter $filter, PermissionChecker $permissions): array {
        // Satu transaksi agar kedua kolom, pembandingnya, dan catatan berasal dari keadaan yang sama (MySQL REPEATABLE READ).
        return DB::transaction(function () use ($filter, $permissions): array {
            $ranges   = array_values(array_filter([$filter->range(), $filter->comparison()]));
            $balances = array_map(fn (DateRange $range) => $this->balances->trialBalance($range, $filter->branchId(), $filter->includeLegacyUnbalanced()), $ranges);

            $statement = $this->builder->incomeStatement($balances, $filter->onlyActive());

            $compared = [];
            foreach ($ranges as $column => $range) {
                $compared[] = [
                    'label'    => $this->label($range),
                    'expected' => $this->earnings->net($range, $filter->branchId(), $filter->includeLegacyUnbalanced()),
                    'actual'   => $statement->total('net_profit', $column),
                ];
            }

            return [
                'statement' => $statement,
                'columns'   => ['current' => $this->label($filter->range()), 'comparative' => $filter->comparison() === null ? null : $this->label($filter->comparison())],
                'checks'    => $this->checker->incomeStatement($compared),
                'notices'   => [
                    ...$this->notices->for($filter, $permissions, $filter->comparison()),
                    ...$this->notices->statement($statement, self::KEY),
                ],
            ];
        });
    }

    private function label(DateRange $range): string {
        $key = match (true) {
            $range->from !== null && $range->to !== null => 'between',
            $range->to !== null                          => 'until',
            $range->from !== null                        => 'since',
            default                                      => 'all',
        };

        return __("report.finance.statement.period.{$key}", ['from' => $range->from, 'to' => $range->to]);
    }
}
