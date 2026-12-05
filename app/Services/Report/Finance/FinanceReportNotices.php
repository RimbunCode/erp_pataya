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
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function for(FinanceReportFilter $filter, PermissionChecker $permissions): array {
        $notices = [];
        $lag     = $this->lag->forRange($filter->range()->to, $filter->branchId());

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

        foreach ($this->dataQuality($filter) as $key => $count) {
            if ($count > 0) {
                $message = __("report.finance.notice.{$key}", ['count' => $count]);
                if ($key === 'legacy_unbalanced' && ! $filter->includeLegacyUnbalanced()) {
                    $message .= ' ' . __('report.finance.notice.legacy_excluded');
                }
                $notices[] = $this->notice($key, $message);
            }
        }

        return $notices;
    }

    /**
     * Dihitung dari tabel dasar (bukan view) agar pencarian baris bermasalah memakai indeks.
     *
     * @return array{missing_journal: int, legacy_unbalanced: int, no_period: int}
     */
    public function dataQuality(FinanceReportFilter $filter): array {
        $start = $filter->range()->from === null ? null : $this->periods->storageDayStart($filter->range()->from);
        $end   = $filter->range()->to === null ? null : $this->periods->storageDayStart($filter->range()->to, 1);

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
     * @return array{key: string, message: string, url: ?string, linkLabel: ?string}
     */
    public function notice(string $key, string $message, ?string $url = null, ?string $linkLabel = null): array {
        return ['key' => $key, 'message' => $message, 'url' => $url, 'linkLabel' => $linkLabel];
    }
}
