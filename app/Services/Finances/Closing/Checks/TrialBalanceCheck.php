<?php

namespace App\Services\Finances\Closing\Checks;

use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use App\Services\Report\Finance\FinanceConsistencyChecker;
use Brick\Math\BigDecimal;

/**
 * Blocking (Requirement 2.2c): Neraca Saldo seimbang sampai akhir periode (Σ saldo akhir semua akun = 0), semua cabang,
 * dibaca lewat `BalanceReader` Fase 5 (bukan rumus baru). Jurnal `legacy_unbalanced` tidak ikut: ia berstatus peringatan
 * sendiri (`LegacyUnbalancedCheck`) dan tidak boleh membuat penutupan terhenti tanpa jalan keluar (usulan U-6-12).
 * Batas kumulatif (M-7): saldo dibaca kumulatif sampai akhir periode tanpa jurnal lama tak seimbang, sedangkan peringatan
 * `LegacyUnbalancedCheck` hanya untuk jurnal bertanggal dalam periode itu; selisih jurnal lama dari periode terdahulu tidak
 * muncul lagi pada putaran periode berikutnya. Selisih lebih kecil dari satu satuan terkecil mata uang dasar dianggap seimbang (U-5-16).
 */
final class TrialBalanceCheck implements PeriodCloseCheck {
    public function __construct(
        private readonly BalanceReader $balances,
        private readonly JournalService $journals,
    ) {}

    public function key(): string {
        return 'trial_balance';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        [, $minorUnit] = $this->journals->baseCurrency();

        $rows = $this->balances->trialBalance(new DateRange(to: $period->end_date->toDateString()), null, false);

        $net = BigDecimal::zero();
        foreach ($rows as $row) {
            $net = $net->plus(BigDecimal::of($row['closing_balance']));
        }

        if ($net->abs()->isLessThan(FinanceConsistencyChecker::tolerance($minorUnit))) {
            return CheckResult::pass(__('finances/periodClose.checks.trial_balance.pass'), ['accounts' => \count($rows)]);
        }

        return CheckResult::fail(__('finances/periodClose.checks.trial_balance.fail'), ['accounts' => \count($rows)], [['route' => 'reports.trialBalance']]);
    }
}
