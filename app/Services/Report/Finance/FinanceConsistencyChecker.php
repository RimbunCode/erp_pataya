<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Log;

/**
 * Pemeriksaan konsistensi laporan keuangan menurut bentuknya (Finance Fase 5, Task 4.3, Requirement 9.2). Berbeda
 * dengan `ReportConsistencyChecker` (jumlah baris KPI vs tabel, hanya non-production), pemeriksaan ini membandingkan
 * uang secara eksak dan selalu berjalan; hasilnya tampil di halaman dan PDF.
 */
final class FinanceConsistencyChecker {
    public const TB_MOVEMENT = 'tb_movement';
    public const TB_CLOSING  = 'tb_closing';
    public const GL_CLOSING  = 'gl_closing';

    /** @var list<string> */
    public const KEYS = [self::TB_MOVEMENT, self::TB_CLOSING, self::GL_CLOSING];

    public const OK      = 'ok';
    public const FAILED  = 'failed';
    public const SKIPPED = 'skipped';

    /**
     * Neraca Saldo: total debit = total kredit, untuk mutasi dan saldo akhir (P-1).
     *
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function trialBalance(TrialBalanceStatement $statement): array {
        $totals = $statement->totals;

        return [
            $this->compare(self::TB_MOVEMENT, $totals['debit'], $totals['credit']),
            $this->compare(self::TB_CLOSING, $totals['closing_debit'], $totals['closing_credit']),
        ];
    }

    /**
     * Buku Besar: saldo akhir tiap akun = saldo akhir Neraca Saldo (P-4).
     *
     * @param  array<string, string>|null  $ledgerClosing  saldo mentah akhir per akun menurut Buku Besar; null bila filter
     *                                                     pihak/sumber membuat keduanya tidak sebanding
     * @param  array<string, array<string, string>>  $trialBalance  keluaran `BalanceReader::trialBalance`
     * @param  array<string, string>  $accountCodes
     * @return list<array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}>
     */
    public function ledger(?array $ledgerClosing, array $trialBalance, array $accountCodes): array {
        if ($ledgerClosing === null) {
            return [$this->result(self::GL_CLOSING, self::SKIPPED, null, null, __('report.finance.check.gl_closing.skipped'))];
        }

        $mismatches = [];
        foreach (array_unique([...array_keys($ledgerClosing), ...array_keys($trialBalance)]) as $accountId) {
            $expected = AccountBalanceBucket::amount($trialBalance[$accountId]['closing_balance'] ?? null);
            $actual   = AccountBalanceBucket::amount($ledgerClosing[$accountId] ?? null);
            if (! $expected->isEqualTo($actual)) {
                $mismatches[$accountId] = [$expected, $actual];
            }
        }

        if ($mismatches === []) {
            return [$this->result(self::GL_CLOSING, self::OK, null, null, null)];
        }

        Log::warning('Laporan keuangan: saldo akhir Buku Besar berbeda dari Neraca Saldo', ['accounts' => array_keys($mismatches)]);

        /** @var BigDecimal $expected */
        [$expected, $actual] = reset($mismatches);
        $accountId           = (string) array_key_first($mismatches);

        return [$this->result(self::GL_CLOSING, self::FAILED, (string) $expected, (string) $actual, __('report.finance.check.gl_closing.failed', [
            'count'   => \count($mismatches),
            'account' => $accountCodes[$accountId] ?? $accountId,
        ]))];
    }

    /**
     * @return array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}
     */
    private function compare(string $key, string $expected, string $actual): array {
        $equal = AccountBalanceBucket::amount($expected)->isEqualTo(AccountBalanceBucket::amount($actual));
        if (! $equal) {
            Log::warning('Laporan keuangan: pemeriksaan konsistensi gagal', ['check' => $key, 'expected' => $expected, 'actual' => $actual]);
        }

        return $this->result($key, $equal ? self::OK : self::FAILED, $expected, $actual, null);
    }

    /**
     * @return array{key: string, name: string, expected: ?string, actual: ?string, status: string, detail: ?string}
     */
    private function result(string $key, string $status, ?string $expected, ?string $actual, ?string $detail): array {
        return [
            'key'      => $key,
            'name'     => __("report.finance.check.{$key}.name"),
            'expected' => $expected,
            'actual'   => $actual,
            'status'   => $status,
            'detail'   => $detail,
        ];
    }
}
