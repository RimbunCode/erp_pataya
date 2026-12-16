<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pembaca saldo akun untuk laporan keuangan (Finance Fase 5, Task 3.1, Requirement 2.1-2.2 dan 2.6).
 *
 * Dua jalur dengan hasil identik: agregasi langsung `report_ledger_line_view`, atau proyeksi `account_balances` untuk
 * periode fiskal yang seluruhnya berada di satu sisi batas rentang, ditambah view untuk sisanya (periode yang terpotong
 * rentang, baris tanpa periode, periode yang barisnya tidak sejajar dengan tanggalnya). Proyeksi hanya dipakai bila
 * rekonsiliasi terakhir hijau.
 *
 * Saldo bertanda mentah (debit - kredit); tanda penyajian menurut `balance_type` urusan penyusun laporan. Pembatasan
 * cabang pengguna TIDAK diterapkan di sini: pemanggil memberi cabang efektif (lihat `FinanceBranchScope`).
 */
final class BalanceReader {
    public const JOURNAL_DISPOSAL    = 'disposal';
    public const JOURNAL_REVALUATION = 'revaluation';
    private const VIEW               = 'report_ledger_line_view';
    private const TABLE              = 'account_balances';

    public function __construct(
        private readonly BalanceProjectionStatus $status,
        private readonly FiscalPeriodService $periods,
    ) {}

    /** Salah satu `BalanceProjectionStatus::STATE_*`; selain `ok`, laporan menampilkan peringatan (Requirement 3.7). */
    public function projectionState(): string {
        return $this->status->state($this->periods->companyTimezone());
    }

    public function usesProjection(): bool {
        return $this->projectionState() === BalanceProjectionStatus::STATE_OK;
    }

    /**
     * Saldo awal (seluruh baris sebelum `from`, bukan hanya tahun fiskal berjalan), mutasi, dan saldo akhir per akun.
     * Hanya akun yang punya nilai; semua angka string 4 desimal.
     *
     * `$excludeClosing` (Finance Fase 6, Requirement 6.7 dan keputusan D-4, 7 Desember 2026): baris jurnal penutup tahun
     * buku tidak dihitung sebagai MUTASI pada rentang (Laba Rugi, mutasi Neraca Saldo, Arus Kas), tetapi dikembalikan
     * terpisah per akun sebagai `closing_entry_debit` dan `closing_entry_credit` (hanya ada pada keluaran bila
     * `$excludeClosing` true), dan `closing_balance` SELALU saldo buku besar yang sebenarnya: saldo awal + mutasi +
     * jurnal penutup. Baris penutup SEBELUM awal rentang tetap membentuk saldo awal, sehingga saldo awal tahun berikutnya
     * benar (akun laba rugi nol, laba ditahan terisi). Bawaan false (Neraca dan pembaca saldo lain menyertakan jurnal
     * penutup pada mutasi; kolom penutup tidak ada). Jalur proyeksi tidak memisahkan jurnal penutup, jadi baris penutup
     * (sedikit, satu jurnal per tahun) dibaca langsung dari `journals` lalu dikurangkan dari mutasi hasil proyeksi.
     *
     * @param  string|null  $branchId  null = semua cabang
     * @param  list<string>|null  $accountIds  null = semua akun
     * @return array<string, array{account_id: string, opening_debit: string, opening_credit: string, opening_balance: string, debit: string, credit: string, closing_balance: string, closing_entry_debit?: string, closing_entry_credit?: string}>
     */
    public function trialBalance(DateRange $range, ?string $branchId, bool $includeLegacyUnbalanced = true, ?array $accountIds = null, bool $excludeClosing = false): array {
        // Satu transaksi agar pembacaan proyeksi dan view berasal dari keadaan yang sama (MySQL REPEATABLE READ).
        return DB::transaction(function () use ($range, $branchId, $includeLegacyUnbalanced, $accountIds, $excludeClosing): array {
            $timezone = $this->periods->companyTimezone();
            $start    = $range->from === null ? null : $this->periods->storageDayStart($range->from, 0, $timezone);
            $end      = $range->to === null ? null : $this->periods->storageDayStart($range->to, 1, $timezone);
            $totals   = [];

            // Proyeksi tidak memisahkan jurnal legacy tak seimbang, jadi tanpa baris itu hanya view yang bisa menjawab.
            if ($includeLegacyUnbalanced && $this->status->state($timezone) === BalanceProjectionStatus::STATE_OK) {
                $this->fromProjection($totals, $range, $start, $end, $branchId, $accountIds);
                if ($excludeClosing) {
                    $this->separateClosingMovement($totals, $start, $end, $branchId, $accountIds);
                }
            } else {
                $this->fromView($totals, $this->viewQuery($end, $branchId, $accountIds, $includeLegacyUnbalanced), $start, $excludeClosing);
            }

            return $this->present($totals, $excludeClosing);
        });
    }

    /**
     * Mutasi (debit - kredit) per akun pada rentang, hanya dari baris jurnal jenis tertentu (Finance Fase 5, Task 6.4:
     * penyajian ulang Arus Kas). Batas tanggal, cabang, status jurnal, baris terhapus, dan jurnal legacy tak seimbang
     * sama persis dengan `trialBalance()`, sehingga hasilnya selalu bagian dari mutasi yang sama.
     *
     * - `JOURNAL_DISPOSAL`: jurnal pelepasan aset (kunci posting memuat `:disposal:`, termasuk pembaliknya).
     * - `JOURNAL_REVALUATION`: jurnal revaluasi unrealized FX dan pembaliknya (`journals.is_revaluation`).
     *
     * @param  self::JOURNAL_*  $kind
     * @param  list<string>|null  $accountIds  null = semua akun
     * @return array<string, BigDecimal> account_id => mutasi bertanda; akun bernilai nol tidak ikut
     */
    public function journalMovements(DateRange $range, ?string $branchId, bool $includeLegacyUnbalanced, string $kind, ?array $accountIds = null): array {
        if ($accountIds === []) {
            return [];
        }

        $timezone = $this->periods->companyTimezone();
        $start    = $range->from === null ? null : $this->periods->storageDayStart($range->from, 0, $timezone);
        $end      = $range->to === null ? null : $this->periods->storageDayStart($range->to, 1, $timezone);

        $rows = DB::table('journals as j')
            ->join('general_ledgers as gl', 'gl.journal_id', '=', 'j.id')
            ->join('accounts as a', 'a.id', '=', 'gl.account_id')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereNull('gl.deleted_at')
            ->when($kind === self::JOURNAL_DISPOSAL, fn (Builder $query) => $query->where('j.posting_key', 'like', '%:' . AssetDisposalRule::PURPOSE_PREFIX . ':%'))
            ->when($kind === self::JOURNAL_REVALUATION, fn (Builder $query) => $query->where('j.is_revaluation', 1))
            ->when($end !== null, fn (Builder $query) => $query->where('gl.transaction_date', '<', $end))
            ->when($start !== null, fn (Builder $query) => $query->where('gl.transaction_date', '>=', $start))
            ->when($branchId !== null, fn (Builder $query) => $query->where('gl.branch_id', $branchId))
            ->when($accountIds !== null, fn (Builder $query) => $query->whereIn('gl.account_id', $accountIds))
            ->when(! $includeLegacyUnbalanced, fn (Builder $query) => $query->where('j.legacy_unbalanced', 0))
            ->selectRaw('gl.account_id as account_id, SUM(gl.debit) as debit, SUM(gl.credit) as credit')
            ->groupBy('gl.account_id')
            ->get();

        $movements = [];
        foreach ($rows as $row) {
            $movement = AccountBalanceBucket::amount($row->debit)->minus(AccountBalanceBucket::amount($row->credit));
            if (! $movement->isZero()) {
                $movements[(string) $row->account_id] = $movement;
            }
        }

        return $movements;
    }

    /**
     * Saldo (debit - kredit) satu akun pada akhir hari `$asOf` dalam zona perusahaan.
     */
    public function closingBalance(string $accountId, CarbonInterface $asOf, ?string $branchId, bool $includeLegacyUnbalanced = true): string {
        $rows = $this->trialBalance(new DateRange(to: $this->periods->businessDay($asOf)), $branchId, $includeLegacyUnbalanced, [$accountId]);

        return $rows[$accountId]['closing_balance'] ?? (string) AccountBalanceBucket::amount(null);
    }

    /**
     * @param  array<string, array<string, BigDecimal>>  $totals
     * @param  list<string>|null  $accountIds
     */
    private function fromProjection(array &$totals, DateRange $range, ?string $start, ?string $end, ?string $branchId, ?array $accountIds): void {
        [$openingPeriods, $movementPeriods, $residualPeriods] = $this->splitPeriods($range);

        foreach (['opening' => $openingPeriods, 'movement' => $movementPeriods] as $side => $periodIds) {
            if ($periodIds === []) {
                continue;
            }
            $rows = $this->projectionQuery($branchId, $accountIds)
                ->whereIn('fiscal_period_id', $periodIds)
                ->selectRaw('account_id, SUM(debit_total) as debit, SUM(credit_total) as credit')
                ->groupBy('account_id')
                ->get();
            foreach ($rows as $row) {
                $this->add($totals, $row->account_id, $side, $row->debit, $row->credit);
            }
        }

        // Sisanya dibaca dari view, dibatasi ke akun yang menurut proyeksi punya nilai di sana.
        $parts = [fn (Builder $query) => $query->whereNull('fiscal_period_id')];
        if ($residualPeriods !== []) {
            $parts[] = fn (Builder $query) => $query->whereIn('fiscal_period_id', $residualPeriods);
        }
        foreach ($parts as $part) {
            $accounts = $part($this->projectionQuery($branchId, $accountIds))
                ->where(fn (Builder $nonZero) => $nonZero->where('debit_total', '<>', 0)->orWhere('credit_total', '<>', 0))
                ->distinct()
                ->pluck('account_id')
                ->all();
            if ($accounts !== []) {
                $this->fromView($totals, $part($this->viewQuery($end, $branchId, $accounts, true)), $start);
            }
        }
    }

    /**
     * Membagi periode fiskal menurut rentang: seluruhnya sebelum `from` (saldo awal), seluruhnya di dalam rentang
     * (mutasi), dan sisanya yang harus dibaca per tanggal. Periode yang seluruhnya sesudah `to` tidak dibaca.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function splitPeriods(DateRange $range): array {
        $misaligned = array_flip($this->status->current()['misaligned_periods'] ?? []);
        $opening    = $movement = $residual = [];

        foreach (DB::table('fiscal_periods')->get(['id', 'start_date', 'end_date']) as $period) {
            $start = substr((string) $period->start_date, 0, 10);
            $end   = substr((string) $period->end_date, 0, 10);

            if (isset($misaligned[$period->id])) {
                $residual[] = $period->id;
            } elseif ($range->from !== null && $end < $range->from) {
                $opening[] = $period->id;
            } elseif (($range->from === null || $start >= $range->from) && ($range->to === null || $end <= $range->to)) {
                $movement[] = $period->id;
            } elseif ($range->to === null || $start <= $range->to) {
                $residual[] = $period->id;
            }
        }

        return [$opening, $movement, $residual];
    }

    /**
     * @param  list<string>|null  $accountIds
     */
    private function projectionQuery(?string $branchId, ?array $accountIds): Builder {
        return DB::table(self::TABLE)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($accountIds !== null, fn (Builder $query) => $query->whereIn('account_id', $accountIds));
    }

    /**
     * @param  list<string>|null  $accountIds
     */
    private function viewQuery(?string $end, ?string $branchId, ?array $accountIds, bool $includeLegacyUnbalanced): Builder {
        return DB::table(self::VIEW)
            ->when($end !== null, fn (Builder $query) => $query->where('transaction_date', '<', $end))
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($accountIds !== null, fn (Builder $query) => $query->whereIn('account_id', $accountIds))
            ->when(! $includeLegacyUnbalanced, fn (Builder $query) => $query->where('legacy_unbalanced', 0));
    }

    /**
     * @param  array<string, array<string, BigDecimal>>  $totals
     * @param  Builder  $query  baris view yang sudah dibatasi sampai akhir rentang
     */
    private function fromView(array &$totals, Builder $query, ?string $start, bool $excludeClosing = false): void {
        // Mutasi: baris jurnal penutup dilewati bila dikecualikan dan dijumlahkan terpisah (`entry_*`); saldo awal selalu
        // memuatnya.
        $movement = $excludeClosing ? ' AND is_closing = 0' : '';
        $entry    = $excludeClosing ? ' AND is_closing = 1' : ' AND 1 = 0';
        if ($start === null) {
            $query->selectRaw(
                'account_id, 0 as opening_debit, 0 as opening_credit,'
                . " SUM(CASE WHEN 1 = 1{$movement} THEN debit ELSE 0 END) as debit,"
                . " SUM(CASE WHEN 1 = 1{$movement} THEN credit ELSE 0 END) as credit,"
                . " SUM(CASE WHEN 1 = 1{$entry} THEN debit ELSE 0 END) as entry_debit,"
                . " SUM(CASE WHEN 1 = 1{$entry} THEN credit ELSE 0 END) as entry_credit",
            );
        } else {
            $query->selectRaw(
                'account_id,'
                . ' SUM(CASE WHEN transaction_date < ? THEN debit ELSE 0 END) as opening_debit,'
                . ' SUM(CASE WHEN transaction_date < ? THEN credit ELSE 0 END) as opening_credit,'
                . " SUM(CASE WHEN transaction_date >= ?{$movement} THEN debit ELSE 0 END) as debit,"
                . " SUM(CASE WHEN transaction_date >= ?{$movement} THEN credit ELSE 0 END) as credit,"
                . " SUM(CASE WHEN transaction_date >= ?{$entry} THEN debit ELSE 0 END) as entry_debit,"
                . " SUM(CASE WHEN transaction_date >= ?{$entry} THEN credit ELSE 0 END) as entry_credit",
                [$start, $start, $start, $start, $start, $start],
            );
        }

        foreach ($query->groupBy('account_id')->get() as $row) {
            $this->add($totals, $row->account_id, 'opening', $row->opening_debit, $row->opening_credit);
            $this->add($totals, $row->account_id, 'movement', $row->debit, $row->credit);
            $this->add($totals, $row->account_id, 'entry', $row->entry_debit, $row->entry_credit);
        }
    }

    /**
     * Memindahkan baris jurnal penutup pada rentang mutasi dari mutasi hasil proyeksi (proyeksi menyimpan semua jurnal)
     * ke kolom `entry_*`: hanya baris penutup bertanggal dari awal rentang sampai akhir rentang, sama dengan jalur view.
     * Query dimulai dari `journals.is_closing = 1` (indeks; hanya beberapa jurnal per tahun) lalu menjoin barisnya, dengan
     * saringan yang sama dengan `report_ledger_line_view` (jurnal `posted`/`reversed`, baris tidak terhapus, akun ada).
     *
     * @param  array<string, array<string, BigDecimal>>  $totals
     * @param  list<string>|null  $accountIds
     */
    private function separateClosingMovement(array &$totals, ?string $start, ?string $end, ?string $branchId, ?array $accountIds): void {
        $rows = DB::table('journals as j')
            ->join('general_ledgers as gl', 'gl.journal_id', '=', 'j.id')
            ->join('accounts as a', 'a.id', '=', 'gl.account_id')
            ->where('j.is_closing', 1)
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereNull('gl.deleted_at')
            ->when($end !== null, fn (Builder $query) => $query->where('gl.transaction_date', '<', $end))
            ->when($start !== null, fn (Builder $query) => $query->where('gl.transaction_date', '>=', $start))
            ->when($branchId !== null, fn (Builder $query) => $query->where('gl.branch_id', $branchId))
            ->when($accountIds !== null, fn (Builder $query) => $query->whereIn('gl.account_id', $accountIds))
            ->selectRaw('gl.account_id as account_id, SUM(gl.debit) as debit, SUM(gl.credit) as credit')
            ->groupBy('gl.account_id')
            ->get();

        foreach ($rows as $row) {
            $this->add($totals, $row->account_id, 'movement', 0, 0);
            $totals[$row->account_id]['movement_debit']  = $totals[$row->account_id]['movement_debit']->minus(AccountBalanceBucket::amount($row->debit));
            $totals[$row->account_id]['movement_credit'] = $totals[$row->account_id]['movement_credit']->minus(AccountBalanceBucket::amount($row->credit));
            $this->add($totals, $row->account_id, 'entry', $row->debit, $row->credit);
        }
    }

    /**
     * @param  array<string, array<string, BigDecimal>>  $totals
     */
    private function add(array &$totals, string $accountId, string $side, float|int|string|null $debit, float|int|string|null $credit): void {
        $totals[$accountId] ??= [
            'opening_debit'   => AccountBalanceBucket::amount(null),
            'opening_credit'  => AccountBalanceBucket::amount(null),
            'movement_debit'  => AccountBalanceBucket::amount(null),
            'movement_credit' => AccountBalanceBucket::amount(null),
            'entry_debit'     => AccountBalanceBucket::amount(null),
            'entry_credit'    => AccountBalanceBucket::amount(null),
        ];
        $totals[$accountId]["{$side}_debit"]  = $totals[$accountId]["{$side}_debit"]->plus(AccountBalanceBucket::amount($debit));
        $totals[$accountId]["{$side}_credit"] = $totals[$accountId]["{$side}_credit"]->plus(AccountBalanceBucket::amount($credit));
    }

    /**
     * @param  array<string, array<string, BigDecimal>>  $totals
     * @param  bool  $withClosingEntries  sertakan `closing_entry_*` (jurnal penutup dipisah dari mutasi)
     * @return array<string, array<string, string>>
     */
    private function present(array $totals, bool $withClosingEntries): array {
        $rows = [];
        foreach ($totals as $accountId => $total) {
            if ($total['opening_debit']->isZero() && $total['opening_credit']->isZero() && $total['movement_debit']->isZero() && $total['movement_credit']->isZero() && $total['entry_debit']->isZero() && $total['entry_credit']->isZero()) {
                continue;
            }
            $opening = $total['opening_debit']->minus($total['opening_credit']);
            $row     = [
                'account_id'      => (string) $accountId,
                'opening_debit'   => (string) $total['opening_debit'],
                'opening_credit'  => (string) $total['opening_credit'],
                'opening_balance' => (string) $opening,
                'debit'           => (string) $total['movement_debit'],
                'credit'          => (string) $total['movement_credit'],
                'closing_balance' => (string) $opening->plus($total['movement_debit'])->minus($total['movement_credit'])->plus($total['entry_debit'])->minus($total['entry_credit']),
            ];
            if ($withClosingEntries) {
                $row['closing_entry_debit']  = (string) $total['entry_debit'];
                $row['closing_entry_credit'] = (string) $total['entry_credit'];
            }
            $rows[$accountId] = $row;
        }
        ksort($rows);

        return $rows;
    }
}
