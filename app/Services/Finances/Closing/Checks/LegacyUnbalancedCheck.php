<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Support\Facades\DB;

/**
 * Warning (Requirement 2.3l): jurnal `legacy_unbalanced` (jurnal lama yang tak seimbang, tersisa dari backfill) bertanggal
 * dalam periode. Hanya peringatan: jurnal terposting tidak diubah, dan Neraca Saldo blocking tidak memuatnya
 * (`TrialBalanceCheck`).
 */
final class LegacyUnbalancedCheck implements PeriodCloseCheck {
    public function __construct(private readonly FiscalPeriodService $periods) {}

    public function key(): string {
        return 'legacy_unbalanced';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Warning;
    }

    public function run(FiscalPeriod $period): CheckResult {
        [$start, $end] = $this->periods->storageRange($period);

        $query = DB::table('journals')
            ->where('legacy_unbalanced', true)
            ->where('transaction_date', '>=', $start)
            ->where('transaction_date', '<', $end);

        $count = (clone $query)->count();
        if ($count === 0) {
            return CheckResult::pass(__('finances/periodClose.checks.legacy_unbalanced.pass'));
        }

        return CheckResult::warn(
            __('finances/periodClose.checks.legacy_unbalanced.warn', ['count' => $count]),
            ['count' => $count, 'sample_ids' => (clone $query)->orderBy('id')->limit((int) config('finance.closing.sample_limit', 20))->pluck('id')->all()],
            [['route' => 'journals.index']],
        );
    }
}
