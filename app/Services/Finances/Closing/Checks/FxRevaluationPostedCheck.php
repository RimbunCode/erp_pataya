<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Closing\PeriodCloseCheck;

/**
 * Blocking (Requirement 2.2g): revaluasi unrealized FX periode harus lengkap. Definisinya satu dengan
 * `FxRevaluationService::preview()` (M-9, Task 6.1): lulus tepat bila tidak ada saldo valas yang perlu disesuaikan,
 * yaitu tidak ada saldo valas dalam cakupan revaluasi, atau penyesuaiannya sudah diposting (nilai tercatat sudah memuat
 * revaluasi aktif sehingga pratinjau tidak menemukan penyesuaian lagi) dan kurs `closing` tersedia. Dokumen valas yang
 * dibukukan sesudah revaluasi, atau kurs yang diubah, membuatnya tidak lengkap lagi. Pos yang tidak dapat direvaluasi
 * (jejak jumlah asing tidak lengkap) dilaporkan pada detail dan tidak menahan; pemetaan peran dan periode pembalik
 * hanya menahan posting (pesannya ada pada halaman Revaluasi), bukan pemeriksaan ini, karena tanpa penyesuaian yang
 * tersisa tidak ada yang perlu diposting.
 *
 * Pemeriksaan ini dan `PreviousPeriodsClosedCheck` boleh ditunda sampai hard close (Requirement 2.8). Detail hanya
 * hitungan; tautan ke halaman Revaluasi periode itu.
 */
final class FxRevaluationPostedCheck implements PeriodCloseCheck {
    public function __construct(private readonly FxRevaluationService $revaluations) {}

    public function key(): string {
        return 'fx_revaluation_posted';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $preview = $this->revaluations->preview($period);
        $details = [
            'positions'      => \count($preview->positions),
            'pending'        => \count($preview->pending()),
            'missing_rates'  => \count($preview->missingCurrencies),
            'non_revaluable' => \count($preview->nonRevaluable),
        ];
        $links = [['route' => 'fxRevaluations.index', 'query' => ['period' => (string) $period->getKey()]]];

        if ($preview->missingCurrencies !== []) {
            return CheckResult::fail(__('finances/periodClose.checks.fx_revaluation_posted.missing_rates', ['count' => $details['missing_rates']]), $details, $links);
        }
        if ($preview->pending() !== []) {
            return CheckResult::fail(__('finances/periodClose.checks.fx_revaluation_posted.fail', ['count' => $details['pending']]), $details, $links);
        }

        return CheckResult::pass(__($details['positions'] === 0 ? 'finances/periodClose.checks.fx_revaluation_posted.no_balance' : 'finances/periodClose.checks.fx_revaluation_posted.pass'), $details);
    }
}
