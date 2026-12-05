<?php

namespace App\Services\Report\Finance;

use App\Enums\Permission;
use App\Models\Core\GlPostingStatus;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Banner laporan keuangan: posting lag (Requirement 9.1), proyeksi saldo yang tidak dipakai (Requirement 3.7), dan
 * catatan kualitas data dalam rentang dan cabang laporan (Requirement 1.3, 3.8, dan 9.3). Dipakai halaman dan PDF.
 */
final class FinanceReportNotices {
    public function __construct(
        private readonly PostingLagIndicator $lag,
        private readonly BalanceReader $balances,
        private readonly FiscalPeriodService $periods,
    ) {}

    /**
     * @param  DateRange|null  $comparison  rentang pembanding laporan; posting lag dihitung sampai akhir yang paling jauh,
     *                                      dan catatan kualitas datanya ditambahkan bila tidak tercakup rentang laporan
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function for(FinanceReportFilter $filter, PermissionChecker $permissions, ?DateRange $comparison = null): array {
        $notices = [];
        $end     = $filter->range()->to;
        if ($comparison !== null && $end !== null && ($comparison->to === null || $comparison->to > $end)) {
            $end = $comparison->to;
        }
        $lag = $this->lag->forRange($end, $filter->branchId());

        $total = $lag['pending'] + $lag['failed'];

        if ($total > 0 || $lag['undetermined']) {
            $messages = [];
            if ($total > 0) {
                $messages[] = __('report.finance.notice.posting_lag', ['total' => $total, 'pending' => $lag['pending'], 'failed' => $lag['failed']]);
            }
            if ($lag['undetermined']) {
                $messages[] = __('report.finance.notice.posting_lag_undetermined');
            }
            $canMonitor = $permissions->can(GlPostingStatus::class, Permission::Select);
            $notices[]  = $this->notice(
                'posting_lag',
                implode(' ', $messages),
                $canMonitor ? route('gl-posting-statuses.index') : null,
                $canMonitor ? __('report.finance.notice.posting_lag_link') : null,
            );
        }

        $state = $this->balances->projectionState();
        if ($state !== BalanceProjectionStatus::STATE_OK) {
            $notices[] = $this->notice('projection', __("report.finance.notice.projection.{$state}"));
        }

        array_push($notices, ...$this->dataQualityNotices($filter, $filter->range(), ''));
        if ($comparison !== null && ! $this->covers($filter->range(), $comparison)) {
            array_push($notices, ...$this->dataQualityNotices($filter, $comparison, 'compare_'));
        }

        return $notices;
    }

    /**
     * Masalah klasifikasi akun pada Laba Rugi dan Neraca (Task 5).
     *
     * @param  string  $report  kunci laporan; akun tanpa jenis laporan diperlakukan berbeda oleh keduanya
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function statement(FinancialStatement $statement, string $report): array {
        $notices = [];
        foreach ($statement->warnings as $key => $accounts) {
            $message   = $key === 'unknown_report_type' ? "{$key}.{$report}" : $key;
            $notices[] = $this->notice($key, __("report.finance.notice.statement.{$message}", ['accounts' => implode(', ', $accounts)]));
        }
        if ($statement->treeInconsistent) {
            $notices[] = $this->notice('tree', __('report.finance.notice.tree'));
        }

        return $notices;
    }

    /**
     * Dihitung dari tabel dasar (bukan view) agar pencarian baris bermasalah memakai indeks.
     *
     * @return array{missing_journal: int, legacy_unbalanced: int, no_period: int}
     */
    public function dataQuality(FinanceReportFilter $filter, ?DateRange $range = null): array {
        $range ??= $filter->range();
        $start = $range->from === null ? null : $this->periods->storageDayStart($range->from);
        $end   = $range->to === null ? null : $this->periods->storageDayStart($range->to, 1);

        $lines = fn (): Builder => DB::table('general_ledgers as gl')
            ->whereNull('gl.deleted_at')
            ->when($start !== null, fn (Builder $q) => $q->where('gl.transaction_date', '>=', $start))
            ->when($end !== null, fn (Builder $q) => $q->where('gl.transaction_date', '<', $end))
            ->when($filter->branchId() !== null, fn (Builder $q) => $q->where('gl.branch_id', $filter->branchId()));

        $journalLines = fn (): Builder => $lines()
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereIn('j.status', ['posted', 'reversed']);

        return [
            'missing_journal'   => $lines()->whereNull('gl.journal_id')->count(),
            'legacy_unbalanced' => $journalLines()->where('j.legacy_unbalanced', true)->distinct()->count('j.id'),
            'no_period'         => $journalLines()->whereNull('j.fiscal_period_id')->count(),
        ];
    }

    /**
     * @param  string  $prefix  kosong untuk rentang laporan, `compare_` untuk rentang pembanding
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    private function dataQualityNotices(FinanceReportFilter $filter, DateRange $range, string $prefix): array {
        $notices = [];
        foreach ($this->dataQuality($filter, $range) as $key => $count) {
            if ($count === 0) {
                continue;
            }
            $message = __("report.finance.notice.{$key}", ['count' => $count]);
            if ($key === 'legacy_unbalanced' && ! $filter->includeLegacyUnbalanced()) {
                $message .= ' ' . __('report.finance.notice.legacy_excluded');
            }
            if ($prefix !== '') {
                $message = __('report.finance.notice.comparison', ['message' => $message]);
            }
            $notices[] = $this->notice($prefix . $key, $message);
        }

        return $notices;
    }

    private function covers(DateRange $outer, DateRange $inner): bool {
        return ($outer->from === null || ($inner->from !== null && $inner->from >= $outer->from))
            && ($outer->to === null || ($inner->to !== null && $inner->to <= $outer->to));
    }

    /**
     * @return array{key: string, message: string, url: ?string, linkLabel: ?string}
     */
    public function notice(string $key, string $message, ?string $url = null, ?string $linkLabel = null): array {
        return ['key' => $key, 'message' => $message, 'url' => $url, 'linkLabel' => $linkLabel];
    }
}
