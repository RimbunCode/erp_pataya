<?php

namespace App\Services\Report\Finance;

use App\Enums\Permission;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\JournalVoucher;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\Branch\CrossBranchAllocations;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Banner laporan keuangan: cakupan laporan per cabang (Requirement 9.5; bersyarat sejak Finance G1b, 10 Desember 2026), posting lag (Requirement 9.1), proyeksi saldo yang tidak dipakai (Requirement 3.7), dan
 * catatan kualitas data dalam rentang dan cabang laporan (Requirement 1.3, 3.8, dan 9.3). Dipakai halaman dan PDF.
 */
final class FinanceReportNotices {
    /** Ada jurnal otomatis tanpa cabang pada rentang laporan (G1b: bersyarat, memuat jumlah jurnalnya), sehingga tidak masuk laporan per cabang. */
    public const BRANCH_INCOMPLETE = 'branch_incomplete';

    /** Keterangan tetap: baris kas/bank jurnal revaluasi memang tanpa cabang (U-G1b-8, U-G1b-13). */
    public const BRANCH_REVALUATION = 'branch_revaluation';

    /** Ada alokasi pembayaran lintas cabang pada rentang laporan (U-G1b-3). */
    public const BRANCH_CROSS_ALLOCATION = 'branch_cross_allocation';

    /**
     * Ada jurnal otomatis tanpa cabang SEBELUM tanggal mulai laporan, sehingga saldo awal per cabang kurang (review putaran 3,
     * I-3; keputusan pemilik produk 10 Desember 2026). Hanya laporan yang punya saldo awal: Neraca Saldo, Buku Besar, Arus Kas,
     * dan Buku Besar Pihak.
     */
    public const BRANCH_OPENING = 'branch_opening';

    /** Kunci peringatan cakupan cabang; CSV Arus Kas membawa semuanya (Requirement 7.7). */
    public const BRANCH_NOTICE_KEYS = [self::BRANCH_INCOMPLETE, self::BRANCH_OPENING, self::BRANCH_REVALUATION, self::BRANCH_CROSS_ALLOCATION];

    public function __construct(
        private readonly PostingLagIndicator $lag,
        private readonly BalanceReader $balances,
        private readonly FiscalPeriodService $periods,
        private readonly CrossBranchAllocations $allocations,
    ) {}

    /**
     * @param  DateRange|null  $comparison  rentang pembanding laporan; posting lag dihitung sampai akhir yang paling jauh,
     *                                      dan catatan kualitas datanya ditambahkan bila tidak tercakup rentang laporan
     * @param  bool  $openingBalance  laporan punya saldo awal (Neraca Saldo, Buku Besar, Arus Kas): jurnal tanpa cabang sebelum
     *                                tanggal mulai ikut diperingatkan
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function for(FinanceReportFilter $filter, PermissionChecker $permissions, ?DateRange $comparison = null, bool $openingBalance = false): array {
        $keys    = $openingBalance ? self::BRANCH_NOTICE_KEYS : array_values(array_diff(self::BRANCH_NOTICE_KEYS, [self::BRANCH_OPENING]));
        $notices = [];
        array_push($notices, ...$this->branchNotices($filter, $filter->range(), '', $keys));
        if ($comparison !== null && ! $this->covers($filter->range(), $comparison)) {
            array_push($notices, ...$this->branchNotices($filter, $comparison, 'compare_', $keys));
        }
        $end = $filter->range()->to;
        if ($comparison !== null && $end !== null && ($comparison->to === null || $comparison->to > $end)) {
            $end = $comparison->to;
        }
        array_push($notices, ...$this->postingLag($end, $filter->branchId(), $permissions));

        $state = $this->balances->projectionState();
        if ($state !== BalanceProjectionStatus::STATE_OK) {
            $notices[] = $this->notice('projection', __("report.finance.notice.projection.{$state}"));
        }

        array_push($notices, ...$this->dataQualityNotices($filter, $filter->range(), ''));
        if ($comparison !== null && ! $this->covers($filter->range(), $comparison)) {
            array_push($notices, ...$this->dataQualityNotices($filter, $comparison, 'compare_'));
        }

        return $notices;
    }

    /**
     * Peringatan cakupan laporan per cabang (Finance G1b, Requirement 7.1 dan 7.2): jurnal otomatis tanpa cabang pada
     * rentang (dengan jumlahnya) dan sebelum tanggal mulai (saldo awal), keterangan tetap baris kas/bank revaluasi, dan
     * alokasi pembayaran lintas cabang. Kosong pada laporan semua cabang dan bila tidak ada yang perlu dikatakan.
     *
     * @param  string  $prefix  kosong untuk rentang laporan, `compare_` untuk rentang pembanding
     * @param  list<string>  $keys  peringatan yang relevan bagi laporannya (buku besar pihak tidak memuat jurnal revaluasi)
     * @param  PartySide|null  $side  buku besar pihak: alokasi hanya atas faktur sisi itu
     * @param  string|null  $partyId  buku besar pihak: alokasi hanya atas faktur pihak yang dipilih
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function branchNotices(FinanceReportFilter $filter, DateRange $range, string $prefix = '', array $keys = self::BRANCH_NOTICE_KEYS, ?PartySide $side = null, ?string $partyId = null): array {
        if ($filter->branchId() === null) {
            return [];
        }

        $scope   = $this->branchScope($filter->branchId(), $range, \in_array(self::BRANCH_OPENING, $keys, true), $side, $partyId);
        $notices = [];
        foreach ([
            self::BRANCH_INCOMPLETE       => $scope['incomplete'],
            self::BRANCH_OPENING          => $scope['opening'],
            self::BRANCH_REVALUATION      => $scope['revaluation'] ? 1 : 0,
            self::BRANCH_CROSS_ALLOCATION => $scope['cross_allocations'],
        ] as $key => $count) {
            if ($count === 0 || ! \in_array($key, $keys, true)) {
                continue;
            }
            $message = __("report.finance.notice.{$key}", ['count' => $count]);
            if ($prefix !== '') {
                $message = __('report.finance.notice.comparison', ['message' => $message]);
            }
            $notices[] = $this->notice($prefix . $key, $message);
        }

        return $notices;
    }

    /**
     * Bahan peringatan cakupan cabang pada rentang laporan.
     *
     * - `incomplete`: jumlah jurnal `posted`/`reversed` yang punya sedikitnya satu baris aktif tanpa cabang. Dibaca dari
     *   cabang BARIS (header revaluasi multi-cabang sah kosong). Tidak dihitung: jurnal manual (Journal Voucher dan jurnal
     *   tanpa sumber), jurnal penutup, dan jurnal revaluasi (barisnya hanya kas/bank yang sah tanpa cabang).
     * - `opening`: jumlah jurnal dengan kriteria yang sama SEBELUM tanggal mulai rentang (0 bila `$opening` false atau rentang
     *   tanpa tanggal mulai); jurnal itu membentuk saldo awal per cabang.
     * - `revaluation`: ada baris jurnal revaluasi tanpa cabang pada rentang (keterangan tetap).
     * - `cross_allocations`: alokasi pembayaran aktif bertanggal pada rentang yang salah satu sisinya (Payment Entry, atau
     *   faktur retur pada nota kredit, dan faktur yang dilunasi) bercabang `$branchId` dan sisi lainnya bercabang berbeda.
     *
     * Batas rentang memakai `storageDayStart` yang sama dengan `BalanceReader`.
     *
     * @return array{incomplete: int, opening: int, revaluation: bool, cross_allocations: int}
     */
    public function branchScope(string $branchId, DateRange $range, bool $opening = false, ?PartySide $side = null, ?string $partyId = null): array {
        $start = $range->from === null ? null : $this->periods->storageDayStart($range->from);
        $end   = $range->to === null ? null : $this->periods->storageDayStart($range->to, 1);

        // Jurnal dibaca lebih dulu menurut `transaction_date` (berindeks), lalu baris tanpa cabang dicari lewat indeks
        // `(journal_id, line_no)`. Bentuk sebaliknya (baris tanpa cabang lebih dulu) memindai seluruh jurnal di SQLite
        // (lihat catatan ukur Task 7.4). Tanggal baris sama dengan tanggal jurnalnya. `$from` inklusif, `$until` eksklusif.
        $journals = fn (?string $from, ?string $until): Builder => DB::table('journals as j')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->where('j.is_closing', false)
            ->when($from !== null, fn (Builder $q) => $q->where('j.transaction_date', '>=', $from))
            ->when($until !== null, fn (Builder $q) => $q->where('j.transaction_date', '<', $until))
            ->whereExists(fn (Builder $e) => $e->selectRaw('1')->from('general_ledgers as gl')
                ->whereColumn('gl.journal_id', 'j.id')->whereNull('gl.branch_id')->whereNull('gl.deleted_at'));
        $automatic = fn (Builder $q): int => $q
            ->where('j.is_revaluation', false)
            ->whereNotNull('j.source_type')
            ->where('j.source_type', '<>', (new JournalVoucher)->getMorphClass())
            ->count();

        return [
            'incomplete'        => $automatic($journals($start, $end)),
            'opening'           => $opening && $start !== null ? $automatic($journals(null, $start)) : 0,
            'revaluation'       => $journals($start, $end)->where('j.is_revaluation', true)->exists(),
            'cross_allocations' => $this->crossBranchAllocations($branchId, $range, $side, $partyId),
        ];
    }

    /**
     * Alokasi pembayaran aktif sekarang pada rentang (`allocated_at`, hari kalender perusahaan) yang melibatkan `$branchId`
     * dan cabang lain. Definisi cabangnya `CrossBranchAllocations`, sama dengan hitungan backfill. Buku besar pihak
     * mempersempitnya ke faktur sisi laporan dan pihak yang dipilih (review putaran 3, M-4).
     */
    private function crossBranchAllocations(string $branchId, DateRange $range, ?PartySide $side, ?string $partyId): int {
        $sideMorph = $side === null ? null : (new ($side->permissionModel()))->getMorphClass();
        $total     = 0;
        foreach ($this->allocations->documentTables() as $morph => $table) {
            if ($sideMorph !== null && $morph !== $sideMorph) {
                continue;
            }
            $total += $this->allocations->query($morph, $table, $branchId)
                ->when($side !== null && $partyId !== null, fn (Builder $q) => $q->where('d.' . ($side === PartySide::Receivable ? 'customer_id' : 'supplier_id'), $partyId))
                ->when($range->from !== null, fn (Builder $q) => $q->where('pa.allocated_at', '>=', $range->from))
                ->when($range->to !== null, fn (Builder $q) => $q->where('pa.allocated_at', '<=', $range->to))
                ->count();
        }

        return $total;
    }

    /**
     * Posting yang belum masuk buku besar sampai akhir hari `$end` (Requirement 9.1).
     *
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}> kosong bila tidak ada
     */
    public function postingLag(?string $end, ?string $branchId, PermissionChecker $permissions): array {
        $lag   = $this->lag->forRange($end, $branchId);
        $total = $lag['pending'] + $lag['failed'];
        if ($total === 0 && ! $lag['undetermined']) {
            return [];
        }

        $messages = [];
        if ($total > 0) {
            $messages[] = __('report.finance.notice.posting_lag', ['total' => $total, 'pending' => $lag['pending'], 'failed' => $lag['failed']]);
        }
        if ($lag['undetermined']) {
            $messages[] = __('report.finance.notice.posting_lag_undetermined');
        }
        $canMonitor = $permissions->can(GlPostingStatus::class, Permission::Select);

        return [$this->notice(
            'posting_lag',
            implode(' ', $messages),
            $canMonitor ? route('gl-posting-statuses.index') : null,
            $canMonitor ? __('report.finance.notice.posting_lag_link') : null,
        )];
    }

    /**
     * Masalah klasifikasi akun pada Laba Rugi, Neraca, dan Arus Kas.
     *
     * @param  string  $report  kunci laporan; akun tanpa jenis laporan diperlakukan berbeda oleh tiap laporan
     * @param  int|null  $uncategorizedLimit  Arus Kas: batas nomor akun belum berkategori yang ditulis, sisanya disebut
     *                                        jumlahnya; null = semua
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    public function statement(FinancialStatement $statement, string $report, ?int $uncategorizedLimit = null): array {
        $notices = [];
        foreach ($statement->warnings as $key => $accounts) {
            $message   = $key === 'unknown_report_type' ? "{$key}.{$report}" : $key;
            $limit     = $key === 'cash_flow_uncategorized' ? $uncategorizedLimit : null;
            $notices[] = $this->notice($key, __("report.finance.notice.statement.{$message}", ['accounts' => self::accountList($accounts, $limit)]));
        }
        if ($statement->treeInconsistent) {
            $notices[] = $this->notice('tree', __('report.finance.notice.tree'));
        }

        return $notices;
    }

    /**
     * Daftar nomor akun; di atas batas, sisanya disebut jumlahnya.
     *
     * @param  list<string>  $accounts
     * @param  int|null  $limit  null = semua
     */
    public static function accountList(array $accounts, ?int $limit): string {
        if ($limit === null || \count($accounts) <= $limit) {
            return implode(', ', $accounts);
        }

        return __('report.finance.notice.more_accounts', ['accounts' => implode(', ', \array_slice($accounts, 0, $limit)), 'count' => \count($accounts) - $limit]);
    }

    /**
     * Dihitung dari tabel dasar (bukan view) agar pencarian baris bermasalah memakai indeks.
     *
     * @return array{missing_journal: int, legacy_unbalanced: int, no_period: int}
     */
    public function dataQuality(FinanceReportFilter $filter, ?DateRange $range = null): array {
        $range ??= $filter->range();
        $start = $range->from === null ? null : $this->periods->storageDayStart($range->from);
        $end   = $range->to === null ? null : $this->periods->storageDayStart($range->to, 1);

        $lines = fn (): Builder => DB::table('general_ledgers as gl')
            ->whereNull('gl.deleted_at')
            ->when($start !== null, fn (Builder $q) => $q->where('gl.transaction_date', '>=', $start))
            ->when($end !== null, fn (Builder $q) => $q->where('gl.transaction_date', '<', $end))
            ->when($filter->branchId() !== null, fn (Builder $q) => $q->where('gl.branch_id', $filter->branchId()));

        $journalLines = fn (): Builder => $lines()
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereIn('j.status', ['posted', 'reversed']);

        return [
            'missing_journal'   => $lines()->whereNull('gl.journal_id')->count(),
            'legacy_unbalanced' => $journalLines()->where('j.legacy_unbalanced', true)->distinct()->count('j.id'),
            'no_period'         => $journalLines()->whereNull('j.fiscal_period_id')->count(),
        ];
    }

    /**
     * @param  string  $prefix  kosong untuk rentang laporan, `compare_` untuk rentang pembanding
     * @return list<array{key: string, message: string, url: ?string, linkLabel: ?string}>
     */
    private function dataQualityNotices(FinanceReportFilter $filter, DateRange $range, string $prefix): array {
        $notices = [];
        foreach ($this->dataQuality($filter, $range) as $key => $count) {
            if ($count === 0) {
                continue;
            }
            $message = __("report.finance.notice.{$key}", ['count' => $count]);
            if ($key === 'legacy_unbalanced' && ! $filter->includeLegacyUnbalanced()) {
                $message .= ' ' . __('report.finance.notice.legacy_excluded');
            }
            if ($prefix !== '') {
                $message = __('report.finance.notice.comparison', ['message' => $message]);
            }
            $notices[] = $this->notice($prefix . $key, $message);
        }

        return $notices;
    }

    private function covers(DateRange $outer, DateRange $inner): bool {
        return ($outer->from === null || ($inner->from !== null && $inner->from >= $outer->from))
            && ($outer->to === null || ($inner->to !== null && $inner->to <= $outer->to));
    }

    /**
     * @return array{key: string, message: string, url: ?string, linkLabel: ?string}
     */
    public function notice(string $key, string $message, ?string $url = null, ?string $linkLabel = null): array {
        return ['key' => $key, 'message' => $message, 'url' => $url, 'linkLabel' => $linkLabel];
    }
}
