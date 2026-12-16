<?php

namespace App\Services\Report\Finance;

use App\Enums\CashFlowCategory;
use App\Enums\Permission;
use App\Models\Finances\Account;
use App\Services\Core\PermissionChecker;
use Illuminate\Support\Facades\DB;

/**
 * Isi laporan Arus Kas metode tidak langsung (Finance Fase 5, Task 6.2, Requirement 6 dan 9), dipakai halaman dan
 * ekspor.
 */
final class CashFlowReport {
    public const KEY = 'cash_flow';

    /** Jumlah nomor akun yang ditulis pada banner dan keterangan pemeriksaan di halaman; ekspor memuat semuanya. */
    public const BANNER_ACCOUNT_LIMIT = 20;

    /** Peringatan yang diselesaikan di bagan akun, sehingga diberi tautan ke sana. */
    private const ACCOUNT_NOTICES = ['cash_flow_no_cash_account', 'cash_flow_uncategorized', 'cash_flow_cash_suggested', 'cash_flow_category_ignored'];

    public function __construct(
        private readonly BalanceReader $balances,
        private readonly FinancialStatementBuilder $builder,
        private readonly LedgerEarnings $earnings,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
        private readonly DisposalAccountSet $disposalAccounts,
    ) {}

    /**
     * @param  int|null  $accountLimit  batas daftar akun belum berkategori dan akun penyebab selisih; null = semua
     * @return array{statement: FinancialStatement, columns: array{current: string, comparative: string|null}, checks: list<array<string, mixed>>, notices: list<array<string, mixed>>}
     */
    public function build(CashFlowFilter $filter, PermissionChecker $permissions, ?int $accountLimit = null): array {
        $changes = []; // masukan pemeriksaan perubahan kas, dicatat ke log sesudah transaksi
        // Satu transaksi agar kedua kolom, pembandingnya, dan catatan berasal dari keadaan yang sama (MySQL REPEATABLE READ).
        $report = DB::transaction(function () use ($filter, $permissions, $accountLimit, &$changes): array {
            $ranges   = array_values(array_filter([$filter->range(), $filter->comparison()]));
            $balances = array_map(fn (DateRange $range) => $this->balances->trialBalance($range, $filter->branchId(), $filter->includeLegacyUnbalanced(), null, ! $filter->includeClosing()), $ranges);

            $singleBranch = $filter->branchId() !== null;
            $disposalIds  = $this->disposalAccounts->ids();
            // Revaluasi hanya dibaca pada akun berkategori kas: memakai indeks (account_id, transaction_date).
            $cashIds = DB::table('accounts')->where('cash_flow_category', CashFlowCategory::Cash->value)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            // Penyajian ulang tingkat baris jurnal (Task 6.4): pelepasan aset ke investasi, revaluasi kas valas ke pengaruh kurs.
            $reclass = array_map(fn (DateRange $range) => [
                'disposal'    => $this->balances->journalMovements($range, $filter->branchId(), $filter->includeLegacyUnbalanced(), BalanceReader::JOURNAL_DISPOSAL, $disposalIds),
                'revaluation' => $this->balances->journalMovements($range, $filter->branchId(), $filter->includeLegacyUnbalanced(), BalanceReader::JOURNAL_REVALUATION, $cashIds),
            ], $ranges);
            $statement = $this->builder->cashFlow($balances, $singleBranch, $reclass);

            $changes = [];
            $details = [];
            $profits = [];
            foreach ($ranges as $column => $range) {
                $label     = ComparativePeriodFilter::periodLabel($range);
                $changes[] = [
                    'label'     => $label,
                    'expected'  => $statement->total('cash_change', $column),
                    'actual'    => $statement->total('activities', $column)->plus($statement->total('fx_effect', $column)),
                    'accounts'  => $statement->unclassifiedAccounts[$column],
                    'imbalance' => $statement->total('imbalance', $column),

                    'uncategorizedOnly' => $statement->uncategorizedOnly[$column],
                ];
                $details[] = [
                    'label'    => $label,
                    'expected' => $statement->total('unclassified', $column),
                    'actual'   => $statement->total('unclassified_detail', $column),
                ];
                $profits[] = [
                    'label'    => $label,
                    'expected' => $this->earnings->net($range, $filter->branchId(), $filter->includeLegacyUnbalanced(), ! $filter->includeClosing()),
                    'actual'   => $statement->total('net_profit', $column),
                ];
            }

            return [
                'statement' => $statement,
                'columns'   => [
                    'current'     => ComparativePeriodFilter::periodLabel($filter->range()),
                    'comparative' => $filter->comparison() === null ? null : ComparativePeriodFilter::periodLabel($filter->comparison()),
                ],
                'checks' => [
                    ...$this->checker->cashChange($changes, $statement->hasCashAccount, $singleBranch, $accountLimit),
                    ...$this->checker->unclassifiedDetail($details),
                    ...$this->checker->cashFlowEarnings($profits),
                ],
                'notices' => [
                    ...$this->notices->for($filter, $permissions, $filter->comparison(), openingBalance: true),
                    ...$this->accountLinks($this->notices->statement($statement, self::KEY, $accountLimit), $permissions),
                ],
            ];
        });
        $this->checker->logCashChange($changes);

        return $report;
    }

    /**
     * Tautan ke bagan akun hanya bagi pengguna yang boleh membukanya.
     *
     * @param  list<array{key: string, message: string, url: ?string, linkLabel: ?string}>  $notices
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    private function accountLinks(array $notices, PermissionChecker $permissions): array {
        if (! $permissions->can(Account::class, Permission::Select)) {
            return $notices;
        }

        return array_map(fn (array $notice) => \in_array($notice['key'], self::ACCOUNT_NOTICES, true)
            ? [...$notice, 'url' => route('accounts.index'), 'linkLabel' => __('report.finance.notice.accounts_link')]
            : $notice, $notices);
    }
}
