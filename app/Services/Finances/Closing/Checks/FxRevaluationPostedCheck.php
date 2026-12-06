<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalService;
use Illuminate\Support\Facades\DB;

/**
 * Blocking (Requirement 2.2g): bila sampai akhir periode ada saldo bermata uang asing (jumlah asing bersih per akun dan
 * mata uang tidak nol pada baris `foreign_*`), revaluasi unrealized FX periode itu harus sudah diposting (`posted`, atau
 * `reversed` bila sudah dibalik). Tanpa saldo valas, lulus. Revaluasi dibangun di Task 6; sebelum itu periode yang punya
 * saldo valas tidak dapat lulus (gagal tertutup). Baris kas/bank valas yang belum membawa `foreign_*` belum terlihat di
 * sini (prasyarat U-7-8, dibahas sebelum Task 6).
 *
 * Definisi "saldo valas" di sini sederhana (jumlah asing bersih per akun dan mata uang); `FxRevaluationService::preview()`
 * (Task 6) harus diselaraskan dengannya atau sebaliknya (M-9, dicatat di `tasks.md` Task 6).
 *
 * Pemeriksaan ini dan `PreviousPeriodsClosedCheck` boleh ditunda sampai hard close (Requirement 2.8).
 */
final class FxRevaluationPostedCheck implements PeriodCloseCheck {
    public function __construct(
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
    ) {}

    public function key(): string {
        return 'fx_revaluation_posted';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        [, $end]        = $this->periods->storageRange($period);
        [$baseCurrency] = $this->journals->baseCurrency();

        $balances = DB::table('general_ledgers')
            ->whereNull('deleted_at')
            ->whereNotNull('foreign_currency_code')
            ->where('foreign_currency_code', '!=', $baseCurrency)
            ->where('transaction_date', '<', $end)
            ->selectRaw('account_id, foreign_currency_code, SUM(COALESCE(foreign_debit, 0) - COALESCE(foreign_credit, 0)) as net')
            ->groupBy('account_id', 'foreign_currency_code')
            ->get()
            ->filter(fn (object $row): bool => abs((float) $row->net) > 0.00005);

        if ($balances->isEmpty()) {
            return CheckResult::pass(__('finances/periodClose.checks.fx_revaluation_posted.no_balance'));
        }

        $posted = DB::table('fx_revaluations')
            ->where('fiscal_period_id', $period->getKey())
            ->whereIn('status', [FxRevaluation::STATUS_POSTED, FxRevaluation::STATUS_REVERSED])
            ->exists();

        if ($posted) {
            return CheckResult::pass(__('finances/periodClose.checks.fx_revaluation_posted.pass'), ['foreign_balances' => $balances->count()]);
        }

        return CheckResult::fail(__('finances/periodClose.checks.fx_revaluation_posted.fail', ['count' => $balances->count()]), ['foreign_balances' => $balances->count()]);
    }
}
