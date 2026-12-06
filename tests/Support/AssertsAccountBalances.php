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

    /**
     * Cermin `accounts.balance_amount` (Finance Fase 5, Task 10.1) terhadap ledger yang diagregasi langsung dari tabel
     * dasar: (Σdebit − Σkredit) × tanda saldo normal (`credit` = −1, selain itu +1). Akun terhapus ikut diperiksa.
     */
    protected function assertMirrorMatchesLedger(string $message = 'Cermin balance_amount harus sama dengan ledger.'): void {
        $net  = [];
        $rows = DB::table('general_ledgers as gl')
            ->leftJoin('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->where(fn ($query) => $query->whereNull('j.id')->orWhereIn('j.status', ['posted', 'reversed']))
            ->get(['gl.account_id', 'gl.debit', 'gl.credit']);
        foreach ($rows as $row) {
            $net[$row->account_id] = ($net[$row->account_id] ?? 0.0) + (float) $row->debit - (float) $row->credit;
        }

        foreach (DB::table('accounts')->get(['id', 'account_number', 'balance_type', 'balance_amount']) as $account) {
            $expected = ($net[$account->id] ?? 0.0) * (strtolower(trim((string) $account->balance_type)) === 'credit' ? -1 : 1);
            $this->assertEqualsWithDelta($expected, (float) $account->balance_amount, 0.0001, "{$message} Akun {$account->account_number}.");
        }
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
