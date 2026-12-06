<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\LedgerReconciliationService;

/**
 * Blocking (Requirement 2.2b): invarian ledger jurnal periode terpenuhi (jurnal seimbang, total sama dengan baris,
 * tidak ada baris tanpa jurnal, tidak ada jurnal terposting tanpa baris). Memakai `LedgerReconciliationService`
 * (rekonsiliasi Fase 1) yang dibatasi ke periode; jurnal `legacy_unbalanced` hanya peringatan (`LegacyUnbalancedCheck`).
 */
final class LedgerIntegrityCheck implements PeriodCloseCheck {
    public function __construct(private readonly LedgerReconciliationService $reconciliation) {}

    public function key(): string {
        return 'ledger_integrity';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $limit  = (int) config('finance.closing.sample_limit', 20);
        $report = $this->reconciliation->run($limit, false, $period);

        $counts = collect($report['violations'])->map(fn (array $violation): int => $violation['count'])->all();
        if (! $report['failed']) {
            return CheckResult::pass(__('finances/periodClose.checks.ledger_integrity.pass'), ['counts' => $counts]);
        }

        // Hanya id: kode jurnal dan jumlahnya tidak ikut disimpan.
        $samples = collect($report['violations'])->map(fn (array $violation): array => collect($violation['samples'])->pluck('id')->filter()->values()->all())->all();

        return CheckResult::fail(
            __('finances/periodClose.checks.ledger_integrity.fail', ['count' => array_sum($counts)]),
            ['counts' => $counts, 'sample_ids' => $samples],
            [['route' => 'journals.index']],
        );
    }
}
