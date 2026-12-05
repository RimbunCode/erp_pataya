<?php

namespace App\Services\Report\Finance;

use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\JournalService;
use Illuminate\Support\Facades\DB;

/**
 * Isi laporan Neraca (Finance Fase 5, Task 5.2-5.3), dipakai halaman dan ekspor.
 */
final class BalanceSheetReport {
    public const KEY = 'balance_sheet';

    public function __construct(
        private readonly BalanceReader $balances,
        private readonly FinancialStatementBuilder $builder,
        private readonly LedgerEarnings $earnings,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
        private readonly JournalService $journals,
    ) {}

    /**
     * @return array{statement: FinancialStatement, columns: array{current: string, comparative: string|null}, checks: list<array<string, mixed>>, notices: list<array<string, mixed>>}
     */
    public function build(BalanceSheetFilter $filter, PermissionChecker $permissions): array {
        // Satu transaksi agar kedua kolom, pembandingnya, dan catatan berasal dari keadaan yang sama (MySQL REPEATABLE READ).
        return DB::transaction(function () use ($filter, $permissions): array {
            $dates   = array_values(array_filter([$filter->asOf(), $filter->compareAsOf()]));
            $starts  = array_map(fn (string $day) => ReportFiscalYear::startCovering($day), $dates);
            $columns = [];
            foreach ($dates as $column => $day) {
                // Dibaca dari awal tahun fiskal: saldo awal akun laba rugi = tahun-tahun sebelumnya, mutasinya = tahun berjalan.
                $columns[] = [
                    'balances' => $this->balances->trialBalance(new DateRange($starts[$column], $day), $filter->branchId(), $filter->includeLegacyUnbalanced()),
                    'split'    => $starts[$column] !== null,
                ];
            }

            $minorUnit = $this->journals->baseCurrency()[1];
            $statement = $this->builder->balanceSheet($columns, $minorUnit, $filter->onlyActive());

            $balanced = [];
            $current  = [];
            foreach ($dates as $column => $day) {
                $balanced[] = [
                    'label'        => $this->label($day),
                    'expected'     => $statement->total('assets', $column),
                    'actual'       => $statement->total('liabilities_equity', $column),
                    'unclassified' => $statement->unclassifiedAccounts[$column],
                ];
                if ($starts[$column] !== null) {
                    $current[] = [
                        'label'    => $this->label($day),
                        'expected' => $this->earnings->net(new DateRange($starts[$column], $day), $filter->branchId(), $filter->includeLegacyUnbalanced()),
                        'actual'   => $statement->total('current_earnings', $column),
                    ];
                }
            }

            $notices = [
                ...$this->notices->for($filter, $permissions, $filter->compareAsOf() === null ? null : new DateRange(to: $filter->compareAsOf())),
                ...$this->notices->statement($statement, self::KEY),
            ];
            $unsplit = array_keys(array_filter($starts, fn (?string $start) => $start === null));
            if ($unsplit !== []) {
                $notices[] = $this->notices->notice('no_fiscal_year', __('report.finance.notice.no_fiscal_year', [
                    'dates' => implode(', ', array_map(fn (int $column) => $dates[$column], $unsplit)),
                ]));
            }

            return [
                'statement' => $statement,
                'columns'   => ['current' => $this->label($filter->asOf()), 'comparative' => $filter->compareAsOf() === null ? null : $this->label($filter->compareAsOf())],
                'checks'    => [
                    ...$this->checker->balanceSheet($balanced, $minorUnit),
                    ...$this->checker->currentEarnings($current),
                ],
                'notices' => $notices,
            ];
        });
    }

    private function label(string $day): string {
        return __('report.finance.statement.period.as_of', ['date' => $day]);
    }
}
