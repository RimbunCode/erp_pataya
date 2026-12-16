<?php

namespace App\Services\Finances\Closing\Checks;

use App\Enums\AccountRole;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Finances\FiscalPeriod;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\FinanceConsistencyChecker;
use Brick\Math\BigDecimal;

/**
 * Warning (Requirement 12): saldo akun penampung (peran `suspense`) pada akhir periode seharusnya nol; saldo yang tersisa
 * berarti ada transaksi yang belum diklasifikasikan ke akun sebenarnya. Hanya peringatan (tidak memblokir hard close) dan
 * dapat di-override dengan alasan seperti warning lain (keputusan U-6-48).
 *
 * Akun dibaca dari akun default peran `suspense` pada profil posting aktif yang berlaku pada akhir periode (pola peran
 * penutupan periode: tanpa aturan bersyarat dan tanpa tebakan). Peran yang belum dipetakan (atau akunnya tidak dapat
 * dipakai) TIDAK menggagalkan: pemeriksaan dilewati (`pass` dengan `details.skipped`) dan pesannya menunjuk cara memetakan.
 * Saldo dibaca kumulatif sampai akhir periode, semua cabang, lewat `BalanceReader` (bukan rumus baru); selisih lebih kecil
 * dari satu satuan terkecil mata uang dasar dianggap nol. Detail hanya memuat id akun dan sisi saldo (tanpa jumlah, U-6-15).
 */
final class SuspenseBalanceCheck implements PeriodCloseCheck {
    public function __construct(
        private readonly AccountRoleResolver $roles,
        private readonly BalanceReader $balances,
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
    ) {}

    public function key(): string {
        return 'suspense_balance';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Warning;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $end = $period->end_date->toDateString();

        try {
            $account = $this->roles->resolveClosingRole(AccountRole::Suspense, $this->periods->bookingDate($end));
        } catch (UnresolvedAccountRoleException) {
            return CheckResult::pass(
                __('finances/periodClose.checks.suspense_balance.skipped'),
                ['skipped' => true, 'reason' => 'role_unmapped'],
            );
        }

        [, $minorUnit] = $this->journals->baseCurrency();
        $balance       = BigDecimal::of($this->balances->closingBalance((string) $account->getKey(), $this->periods->bookingDate($end), null));

        if ($balance->abs()->isLessThan(FinanceConsistencyChecker::tolerance($minorUnit))) {
            return CheckResult::pass(__('finances/periodClose.checks.suspense_balance.pass'), ['account_id' => (string) $account->getKey()]);
        }

        return CheckResult::warn(
            __('finances/periodClose.checks.suspense_balance.warn'),
            ['account_id' => (string) $account->getKey(), 'side' => $balance->isPositive() ? 'debit' : 'credit'],
            [['route' => 'reports.trialBalance']],
        );
    }
}
