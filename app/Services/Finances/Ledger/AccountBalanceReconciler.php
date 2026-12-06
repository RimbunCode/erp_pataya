<?php

namespace App\Services\Finances\Ledger;

use App\Models\Finances\FiscalPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi proyeksi saldo terhadap agregasi langsung ledger (Finance Fase 5, Task 2.4, Requirement 3.6-3.8).
 * Tidak mengubah data akuntansi: hanya `SELECT`, lalu mencatat hasilnya di `BalanceProjectionStatus`.
 *
 * Cermin `accounts.balance_amount` (Task 10.1) diperiksa terhadap ledger pada lintasan yang sama, tetapi selisihnya
 * dilaporkan terpisah (`mirror_*`) dan TIDAK mengubah status proyeksi: laporan tidak membaca cermin, jadi cermin yang
 * basi tidak boleh memaksa laporan kembali ke agregasi langsung.
 */
final class AccountBalanceReconciler {
    private const VIEW = 'report_ledger_line_view';

    public function __construct(
        private readonly AccountBalanceProjector $projector,
        private readonly FiscalPeriodService $periods,
        private readonly BalanceProjectionStatus $status,
    ) {}

    /**
     * @param  int  $limit  maksimum contoh selisih
     * @param  int  $chunk  jumlah akun per potongan
     * @return array{failed: bool, groups: int, mismatches: int, samples: list<array<string, mixed>>, mirror_failed: bool, mirror_mismatches: int, mirror_samples: list<array<string, string>>, lines_without_period: int, lines_without_journal: int, misaligned_lines: int, misaligned_period_ids: list<string>}
     */
    public function run(int $limit = 20, int $chunk = 200): array {
        $timezone = $this->periods->companyTimezone();

        // Satu transaksi: di MySQL (REPEATABLE READ) ledger dan proyeksi dibaca dari keadaan yang sama, sehingga posting
        // yang sedang berjalan tidak tampak sebagai selisih.
        $report = DB::transaction(function () use ($limit, $chunk, $timezone): array {
            $groups  = $mismatches = $mirrorMismatches = 0;
            $samples = $mirrorSamples = [];

            $this->projector->eachAccountChunk($chunk, function (array $accountIds) use ($limit, &$groups, &$mismatches, &$samples, &$mirrorMismatches, &$mirrorSamples): void {
                foreach ($this->projector->compareMirror($accountIds) as $accountId => $mirror) {
                    if (! $mirror['differs']) {
                        continue;
                    }
                    $mirrorMismatches++;
                    if (\count($mirrorSamples) < $limit) {
                        $mirrorSamples[] = ['account_id' => (string) $accountId, 'ledger_balance' => $mirror['expected'], 'balance_amount' => $mirror['actual']];
                    }
                }

                foreach ($this->projector->compare($accountIds) as $group) {
                    $groups++;
                    if (! $group['differs']) {
                        continue;
                    }
                    $mismatches++;
                    if (\count($samples) < $limit) {
                        $actual    = $group['actual'];
                        $samples[] = [
                            'account_id'       => $actual->accountId,
                            'fiscal_period_id' => $actual->fiscalPeriodId,
                            'branch_id'        => $actual->branchId,
                            'ledger_debit'     => (string) ($group['expected']?->debit ?? '0.0000'),
                            'ledger_credit'    => (string) ($group['expected']?->credit ?? '0.0000'),
                            'projected_debit'  => (string) $actual->debit,
                            'projected_credit' => (string) $actual->credit,
                        ];
                    }
                }
            });

            [$misalignedIds, $misalignedLines] = $this->misalignedPeriods($timezone);

            return [
                'failed'                => $mismatches > 0,
                'groups'                => $groups,
                'mismatches'            => $mismatches,
                'samples'               => $samples,
                'mirror_failed'         => $mirrorMismatches > 0,
                'mirror_mismatches'     => $mirrorMismatches,
                'mirror_samples'        => $mirrorSamples,
                'lines_without_period'  => DB::table(self::VIEW)->whereNull('fiscal_period_id')->count(),
                'lines_without_journal' => DB::table(self::VIEW)->whereNull('journal_id')->count(),
                'misaligned_lines'      => $misalignedLines,
                'misaligned_period_ids' => $misalignedIds,
            ];
        });

        $this->status->record($report['failed'], $report['mismatches'], $report['misaligned_period_ids'], $timezone);

        return $report;
    }

    /**
     * Pembandingan proyeksi untuk SATU periode, bagi pemeriksaan pra-penutupan (Finance Fase 6, Requirement 2.2d).
     * Hanya membaca: tidak mencatat `BalanceProjectionStatus` (hasil rekonsiliasi seluruh proyeksi tetap milik
     * `run()`), dan selisih di periode lain tidak menghalangi periode ini. Contoh hanya berisi id (akun, cabang).
     *
     * @param  int  $limit  maksimum contoh selisih
     * @param  int  $chunk  jumlah akun per potongan
     * @return array{failed: bool, groups: int, mismatches: int, misaligned_lines: int, samples: list<array{account_id: string, branch_id: string|null}>}
     */
    public function forPeriod(FiscalPeriod $period, int $limit = 20, int $chunk = 200): array {
        $timezone = $this->periods->companyTimezone();

        return DB::transaction(function () use ($period, $limit, $chunk, $timezone): array {
            $groups  = $mismatches = 0;
            $samples = [];

            $this->projector->eachAccountChunk($chunk, function (array $accountIds) use ($period, $limit, &$groups, &$mismatches, &$samples): void {
                foreach ($this->projector->compare($accountIds, [(string) $period->getKey()]) as $group) {
                    if ($group['actual']->fiscalPeriodId !== (string) $period->getKey()) {
                        continue;
                    }
                    $groups++;
                    if (! $group['differs']) {
                        continue;
                    }
                    $mismatches++;
                    if (\count($samples) < $limit) {
                        $samples[] = ['account_id' => $group['actual']->accountId, 'branch_id' => $group['actual']->branchId];
                    }
                }
            });

            $start   = $this->periods->storageDayStart($period->start_date->toDateString(), 0, $timezone);
            $end     = $this->periods->storageDayStart($period->end_date->toDateString(), 1, $timezone);
            $outside = DB::table(self::VIEW)
                ->where('fiscal_period_id', $period->getKey())
                ->where(fn ($query) => $query->where('transaction_date', '<', $start)->orWhere('transaction_date', '>=', $end))
                ->count();

            return ['failed' => $mismatches > 0 || $outside > 0, 'groups' => $groups, 'mismatches' => $mismatches, 'misaligned_lines' => $outside, 'samples' => $samples];
        });
    }

    /**
     * Periode yang memuat baris bertanggal (zona perusahaan) di luar rentangnya, mis. setelah zona waktu diubah. Bukan
     * selisih proyeksi, tetapi periode itu tidak boleh dipakai pembaca untuk menjawab rentang tanggal.
     *
     * @return array{0: list<string>, 1: int}
     */
    private function misalignedPeriods(string $timezone): array {
        $ids   = [];
        $lines = 0;
        foreach (DB::table('fiscal_periods')->get(['id', 'start_date', 'end_date']) as $period) {
            $start = $this->periods->storageDayStart(substr((string) $period->start_date, 0, 10), 0, $timezone);
            $end   = $this->periods->storageDayStart(substr((string) $period->end_date, 0, 10), 1, $timezone);

            $outside = DB::table(self::VIEW)
                ->where('fiscal_period_id', $period->id)
                ->where(fn ($query) => $query->where('transaction_date', '<', $start)->orWhere('transaction_date', '>=', $end))
                ->count();
            if ($outside > 0) {
                $ids[] = $period->id;
                $lines += $outside;
            }
        }

        return [$ids, $lines];
    }
}
