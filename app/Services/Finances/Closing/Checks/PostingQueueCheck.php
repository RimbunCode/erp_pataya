<?php

namespace App\Services\Finances\Closing\Checks;

use App\Enums\FormStatus;
use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Support\Facades\DB;

/**
 * Blocking (Requirement 2.2a, D-1 opsi B): tidak boleh ada antrean posting GL yang masih `pending` atau `failed` yang
 * dibuat sampai akhir periode; dokumen yang jurnalnya tertinggal membuat saldo periode belum lengkap.
 */
final class PostingQueueCheck implements PeriodCloseCheck {
    public function __construct(private readonly FiscalPeriodService $periods) {}

    public function key(): string {
        return 'posting_queue';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        [, $end] = $this->periods->storageRange($period);

        $query = DB::table('gl_posting_statuses')
            ->whereIn('status', [FormStatus::PENDING->value, FormStatus::FAILED->value])
            ->where('created_at', '<', $end);

        $count = (clone $query)->count();
        if ($count === 0) {
            return CheckResult::pass(__('finances/periodClose.checks.posting_queue.pass'));
        }

        $byStatus = (clone $query)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($total) => (int) $total)->all();

        return CheckResult::fail(
            __('finances/periodClose.checks.posting_queue.fail', ['count' => $count]),
            ['count' => $count, 'by_status' => $byStatus, 'sample_ids' => (clone $query)->orderBy('id')->limit((int) config('finance.closing.sample_limit', 20))->pluck('id')->all()],
            [['route' => 'gl-posting-statuses.index']],
        );
    }
}
