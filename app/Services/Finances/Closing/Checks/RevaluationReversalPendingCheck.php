<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use Illuminate\Support\Facades\DB;

/**
 * Blocking (design Fase 6, auto-reversal): revaluasi periode sebelumnya yang jadwal pembaliknya (`reverse_on`) sudah jatuh
 * pada atau sebelum akhir periode ini, tetapi belum dibalik (masih `posted`), menahan penutupan periode ini: jurnal
 * pembaliknya belum ada sehingga saldo awal periode memuat revaluasi lama.
 *
 * Selaras dengan `FxRevaluationService::autoReverseDue()` (Task 6.3): revaluasi yang jurnalnya sudah dibalik lewat
 * halaman Jurnal (`journals.reversed_by_journal_id` terisi) tidak dihitung walau barisnya belum disamakan; pembalikan
 * otomatis hanya berjalan bila periode tujuan `open`, selebihnya dibalik manual di halaman Revaluasi.
 */
final class RevaluationReversalPendingCheck implements PeriodCloseCheck {
    public function key(): string {
        return 'revaluation_reversal_pending';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $query = DB::table('fx_revaluations as r')
            ->join('journals as j', 'j.id', '=', 'r.journal_id')
            ->where('r.status', FxRevaluation::STATUS_POSTED)
            ->whereNull('j.reversed_by_journal_id')
            ->whereNotNull('r.reverse_on')
            ->whereDate('r.reverse_on', '<=', $period->end_date->toDateString());

        $count = (clone $query)->count();
        if ($count === 0) {
            return CheckResult::pass(__('finances/periodClose.checks.revaluation_reversal_pending.pass'));
        }

        return CheckResult::fail(
            __('finances/periodClose.checks.revaluation_reversal_pending.fail', ['count' => $count]),
            ['count' => $count, 'sample_ids' => (clone $query)->orderBy('r.id')->limit((int) config('finance.closing.sample_limit', 20))->pluck('r.id')->all()],
            [['route' => 'fxRevaluations.index', 'query' => ['period' => (string) $period->getKey()]]],
        );
    }
}
