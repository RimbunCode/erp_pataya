<?php

namespace Tests\Support;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use Illuminate\Support\Facades\DB;

/**
 * Pembanding proyeksi saldo (Finance Fase 5, P-3) yang berdiri sendiri: ledger diagregasi langsung dari tabel dasar,
 * bukan lewat `report_ledger_line_view` maupun kelas produksi pembandingnya.
 */
trait AssertsAccountBalances {
    /**
     * @return array<string, string> "akun|periode|cabang" => "debit/kredit", kelompok bernilai nol dibuang
     */
    protected function ledgerTotals(): array {
        $rows = DB::table('general_ledgers as gl')
            ->leftJoin('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->where(fn ($query) => $query->whereNull('j.id')->orWhereIn('j.status', ['posted', 'reversed']))
            ->get(['gl.account_id', 'j.fiscal_period_id', 'gl.branch_id', 'gl.debit', 'gl.credit']);

        return $this->foldTotals($rows, 'debit', 'credit');
    }

    /**
     * @return array<string, string>
     */
    protected function projectionTotals(): array {
        return $this->foldTotals(DB::table('account_balances')->get(), 'debit_total', 'credit_total');
    }

    protected function assertProjectionMatchesLedger(string $message = 'Proyeksi saldo harus sama dengan ledger.'): void {
        $this->assertSame($this->ledgerTotals(), $this->projectionTotals(), $message);
        $this->assertNoDuplicateBalanceGroups();
    }

    /** Termasuk kelompok ber-NULL, yang tidak dijaga indeks unik tiga kolom. */
    protected function assertNoDuplicateBalanceGroups(): void {
        $keys = DB::table('account_balances')->get()->map(fn (object $row) => AccountBalanceBucket::keyFor($row->account_id, $row->fiscal_period_id, $row->branch_id));

        $this->assertSame($keys->unique()->count(), $keys->count(), 'Kelompok proyeksi tidak boleh ganda.');
    }

    /**
     * @return array<string, string>
     */
    private function foldTotals(iterable $rows, string $debitColumn, string $creditColumn): array {
        $buckets = [];
        foreach ($rows as $row) {
            $key = AccountBalanceBucket::keyFor($row->account_id, $row->fiscal_period_id, $row->branch_id);
            $buckets[$key] ??= new AccountBalanceBucket($row->account_id, $row->fiscal_period_id, $row->branch_id);
            $buckets[$key]->add($row->{$debitColumn}, $row->{$creditColumn});
        }

        $totals = [];
        foreach ($buckets as $key => $bucket) {
            if (! $bucket->debit->isZero() || ! $bucket->credit->isZero()) {
                $totals[$key] = "{$bucket->debit}/{$bucket->credit}";
            }
        }
        ksort($totals);

        return $totals;
    }
}
