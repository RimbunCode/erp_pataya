<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Settlement\SubledgerReconciliationService;

/**
 * Blocking (Requirement 2.2e): sub-ledger piutang/utang cocok dengan buku besar pada akhir periode. Memakai
 * `SubledgerReconciliationService` (rekonsiliasi Fase 4) dengan tanggal akhir periode; pemeriksaan dokumen, alokasi, dan
 * retur selalu keadaan sekarang (aturan rekonsiliasi itu), sehingga pelanggaran di periode lain ikut menahan; itu disengaja
 * (gagal tertutup, M-8). Hanya hitungan per pemeriksaan yang disimpan, tanpa contoh
 * teks (memuat kode dokumen dan nama pihak).
 */
final class SubledgerCheck implements PeriodCloseCheck {
    public function __construct(private readonly SubledgerReconciliationService $reconciliation) {}

    public function key(): string {
        return 'subledger';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $report = $this->reconciliation->run($period->end_date->toDateString(), true, 1);

        if (! $report['failed']) {
            return CheckResult::pass(__('finances/periodClose.checks.subledger.pass'));
        }

        $counts = collect($report['checks'])->map(fn (array $check): int => $check['count'])->all();
        if ($report['switch_on'] && $report['returns'] !== null) {
            $counts['returns'] = $report['returns']['blocking']['count'];
        }

        return CheckResult::fail(__('finances/periodClose.checks.subledger.fail', ['count' => array_sum($counts)]), ['counts' => $counts], [['route' => 'reports.receivableAging'], ['route' => 'reports.payableAging']]);
    }
}
