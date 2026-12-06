<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use Illuminate\Support\Facades\DB;

/**
 * Blocking (Requirement 2.2h, D-23): periode sebelumnya dalam tahun fiskal yang sama sudah `soft_closed` atau lebih.
 * Hanya berlaku selama setting `finance_close_sequential` aktif; bila dimatikan, lulus dengan keterangan. Boleh ditunda
 * sampai hard close (Requirement 2.8).
 */
final class PreviousPeriodsClosedCheck implements PeriodCloseCheck {
    public function __construct(private readonly SettingsService $settings) {}

    public function key(): string {
        return 'previous_periods_closed';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        if (! (bool) $this->settings->getForRead(FinanceSetting::class)->close_sequential) {
            return CheckResult::pass(__('finances/periodClose.checks.previous_periods_closed.not_required'));
        }

        $open = DB::table('fiscal_periods')
            ->where('fiscal_year_id', $period->fiscal_year_id)
            ->whereDate('start_date', '<', $period->start_date->toDateString())
            ->where('status', FiscalPeriod::STATUS_OPEN)
            ->orderBy('start_date');

        $count = (clone $open)->count();
        if ($count === 0) {
            return CheckResult::pass(__('finances/periodClose.checks.previous_periods_closed.pass'));
        }

        return CheckResult::fail(
            __('finances/periodClose.checks.previous_periods_closed.fail', ['count' => $count]),
            ['count' => $count, 'sample_ids' => (clone $open)->limit((int) config('finance.closing.sample_limit', 20))->pluck('id')->all()],
            [['route' => 'fiscalPeriods.index']],
        );
    }
}
