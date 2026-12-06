<?php

namespace App\Services\Finances\Closing\Checks;

use App\Enums\FormStatus;
use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use Illuminate\Support\Facades\DB;

/**
 * Blocking (Requirement 2.2a, D-1 opsi B): tidak boleh ada antrean posting GL yang masih `pending` atau `failed`, dari
 * periode mana pun (keputusan pemilik produk 7 Desember 2026: seluruh antrean menahan, tanpa batas tanggal); dokumen yang
 * jurnalnya tertinggal membuat saldo belum lengkap, dan antrean tidak menyimpan tanggal pembukuan dokumennya. Antrean
 * baru sesudah putaran membuat putaran kedaluwarsa (`FiscalPeriodService::hasLedgerActivitySince()`).
 */
final class PostingQueueCheck implements PeriodCloseCheck {
    public function key(): string {
        return 'posting_queue';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $query = DB::table('gl_posting_statuses')
            ->whereIn('status', [FormStatus::PENDING->value, FormStatus::FAILED->value]);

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
