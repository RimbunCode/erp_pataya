<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laba bersih langsung dari baris jurnal (`report_ledger_line_view`), tanpa proyeksi saldo dan tanpa pohon akun: pembanding
 * bebas untuk Laba Rugi dan baris laba pada Neraca (Finance Fase 5, Task 5.3, Requirement 4.4 dan 9.2).
 */
final class LedgerEarnings {
    public function __construct(private readonly FiscalPeriodService $periods) {}

    /**
     * @param  string|null  $branchId  cabang efektif laporan; null = semua cabang
     * @param  bool  $excludeClosing  mengecualikan baris jurnal penutup tahun buku dengan penyaring SENDIRI pada query ini (tidak
     *                                berbagi kode dengan `BalanceReader`): bila pengecualian pada isi laporan terlepas, pembanding tetap
     *                                mengecualikannya dan pemeriksaan `pl_earnings` gagal (Finance Fase 6, Requirement 6.10)
     * @return BigDecimal kredit - debit seluruh akun laba rugi dalam rentang
     */
    public function net(DateRange $range, ?string $branchId, bool $includeLegacyUnbalanced = true, bool $excludeClosing = false): BigDecimal {
        $rows = DB::table('report_ledger_line_view')
            ->where('report_type', StatementSection::REPORT_PROFIT_LOSS)
            ->when($range->from, fn (Builder $query, string $day) => $query->where('transaction_date', '>=', $this->periods->storageDayStart($day)))
            ->when($range->to, fn (Builder $query, string $day) => $query->where('transaction_date', '<', $this->periods->storageDayStart($day, 1)))
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when(! $includeLegacyUnbalanced, fn (Builder $query) => $query->where('legacy_unbalanced', 0))
            ->when($excludeClosing, fn (Builder $query) => $query->where('is_closing', 0))
            ->selectRaw('account_id, SUM(debit) as debit, SUM(credit) as credit')
            ->groupBy('account_id')
            ->get();

        $net = AccountBalanceBucket::amount(null);
        foreach ($rows as $row) {
            $net = $net->plus(AccountBalanceBucket::amount($row->credit))->minus(AccountBalanceBucket::amount($row->debit));
        }

        return $net;
    }
}
