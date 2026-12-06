<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\AccountBalanceReconciler;

/**
 * Blocking (Requirement 2.2d): proyeksi saldo (`account_balances`) periode sama dengan agregasi langsung ledger.
 * Memakai `AccountBalanceReconciler::forPeriod()` (rekonsiliasi Fase 5) yang hanya membaca; selisih di periode lain
 * tidak menghalangi periode ini. Perbaikan: jalankan `finance:rebuild-balances`.
 */
final class BalanceProjectionCheck implements PeriodCloseCheck {
    public function __construct(private readonly AccountBalanceReconciler $reconciler) {}

    public function key(): string {
        return 'balance_projection';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $report = $this->reconciler->forPeriod($period, (int) config('finance.closing.sample_limit', 20));

        if (! $report['failed']) {
            return CheckResult::pass(__('finances/periodClose.checks.balance_projection.pass'), ['groups' => $report['groups']]);
        }

        return CheckResult::fail(
            __('finances/periodClose.checks.balance_projection.fail', ['count' => $report['mismatches'] + $report['misaligned_lines']]),
            ['groups' => $report['groups'], 'mismatches' => $report['mismatches'], 'misaligned_lines' => $report['misaligned_lines'], 'samples' => $report['samples']],
        );
    }
}
