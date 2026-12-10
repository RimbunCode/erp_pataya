<?php

namespace App\Services\Finances\Ledger;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\InListLimit;
use App\Services\Finances\Ledger\Branch\BranchResolution;
use App\Services\Finances\Ledger\Branch\BranchSubject;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill cabang (`branch_id`) pada jurnal dan baris Buku Besar lama yang masih kosong (Finance G1b, Requirement 5;
 * keputusan pemilik produk 10 Desember 2026, U-G1b-10 sampai U-G1b-12). SATU-SATUNYA jalur yang menulis `branch_id` pada
 * jurnal yang sudah ada.
 *
 * Jalur tulis (mengikuti K4, `PartyLineBackfillService`): guard `Journal::booted` dan `GeneralLedger::boot` menolak setiap
 * update lewat model, jadi UPDATE dilakukan lewat query builder dan guard TIDAK dilonggarkan. Syarat `whereNull('branch_id')`
 * berada di dalam UPDATE itu sendiri, sehingga jalan ulang dan balapan dengan posting baru tidak pernah menimpa cabang yang
 * sudah ada. Yang ditulis hanya `branch_id` dan `updated_at`; `debit`, `credit`, dan kolom lain TIDAK disentuh. Service ini
 * terdaftar di `ALLOWED_BULK_MUTATIONS` pada `LedgerWriteAllowlistTest`, yang juga menolak kolom lain pada UPDATE di berkas
 * ini. Catatan: `updated_at` jurnal ikut berubah (syarat spek), sehingga putaran pemeriksaan penutupan periode yang sedang
 * berjalan menjadi kedaluwarsa (`FiscalPeriodService::hasLedgerActivitySince`); jalankan backfill sebelum memulai putaran.
 *
 * Cabang ditentukan oleh `SourceBranchRegistry`, penentu yang SAMA dengan posting baru (Requirement 1.1), dalam mode
 * `historical` (lokasi aset direkonstruksi dari riwayat perpindahan). Tanggal jurnal (`transaction_date`, zona penyimpanan)
 * diubah dulu ke hari kalender perusahaan sebelum dibandingkan dengan `asset_movements.transaction_date` (tipe `date`, hari
 * kalender perusahaan); tanpa itu perpindahan pada hari yang sama atau dekat tengah malam terbaca sebelum/sesudah jurnal
 * secara keliru.
 *
 * Penggolongan per jurnal (tanpa saringan status: `posted`, `reversed`, `voided` ikut; baris soft-deleted ikut diisi):
 * - `is_closing` dan `is_revaluation` (termasuk pembaliknya) digolongkan lebih dulu menurut alasannya (`closing`,
 *   `revaluation`) tanpa pemeriksaan konsistensi: revaluasi sesudah deploy sah berheader kosong dengan baris bercabang;
 * - header terisi: `already_assigned`, tidak ditimpa; bila ada barisnya yang masih kosong ikut dihitung `inconsistent`
 *   dan tidak ditulis (kedua hitungan dapat tumpang tindih);
 * - header kosong tetapi sebagian barisnya bercabang: `inconsistent`, tidak ditulis;
 * - selain itu ditentukan lewat registry. Pembalik memakai subjek jurnal ASAL (sumber, kunci posting, dan tanggal asal),
 *   sehingga pembalik dan asalnya selalu bercabang sama. Cabang tak tentu dihitung menurut alasannya dan tidak ditulis.
 *
 * Dibaca per jendela primary key (`id > kursor ORDER BY id LIMIT chunk`, TANPA saringan lain, lalu disaring di PHP), tiap
 * jendela ditulis dalam satu transaksi, dan `SourceBranchRegistry::flush()` dipanggil sesudah tiap jendela supaya cache
 * dokumen tidak tumbuh tanpa batas (design, bagian `SourceBranchRegistry`). Setiap jurnal yang diubah dicatat ke
 * `JournalBranchBackfillLog` sebelum transaksi disimpan. Sebelum UPDATE pertama pada jalan sungguhan, status proyeksi saldo
 * dihapus (Requirement 6.1): laporan jatuh ke agregasi langsung sampai `finance:rebuild-balances` dan
 * `finance:reconcile-balances` dijalankan. Idempoten dan dapat dilanjutkan. `--dry-run` hanya membaca.
 */
final class JournalBranchBackfillService {
    /** Alasan cabang tak tentu yang dilaporkan (Requirement 5.10), ditambah `inconsistent` yang dihitung terpisah. */
    private const UNRESOLVED_REASONS = [
        BranchResolution::DOCUMENT_MISSING,
        BranchResolution::DOCUMENT_WITHOUT_BRANCH,
        BranchResolution::NOT_COMPANY_BRANCH,
        BranchResolution::ASSET_WITHOUT_LOCATION,
        BranchResolution::ASSET_HISTORY_UNCLEAR,
        BranchResolution::MIXED_WAREHOUSES,
        BranchResolution::MANUAL_WITHOUT_SOURCE,
        BranchResolution::CLOSING,
        BranchResolution::REVALUATION,
        BranchResolution::UNKNOWN_SOURCE,
    ];

    public function __construct(
        private readonly SourceBranchRegistry $branches,
        private readonly FiscalPeriodService $periods,
        private readonly BalanceProjectionStatus $projectionStatus,
    ) {}

    /**
     * @param  int  $chunk  jumlah jurnal yang dibaca per jendela
     * @param  int|null  $limit  batas jumlah jurnal yang diisi (atau yang akan diisi pada dry-run); null = tanpa batas
     * @param  JournalBranchBackfillLog|null  $log  catatan jurnal yang diubah; null = berkas baru. Tidak dipakai pada dry-run
     * @return array{
     *     dry_run: bool,
     *     examined: int,
     *     filled_journals: int,
     *     filled_lines: int,
     *     filled_by_source: array<string, int>,
     *     filled_lines_by_source: array<string, int>,
     *     already_assigned: int,
     *     concurrent: int,
     *     inconsistent: int,
     *     lines_without_journal: int,
     *     unresolved: array<string, int>,
     *     unresolved_total: int,
     *     notes: array{disposal_branch_differs: int, warehouse_fallback: int, cross_branch_allocations: int},
     *     log_path: string|null,
     *     limit_reached: bool
     * }
     */
    public function run(bool $dryRun = false, int $chunk = 500, ?int $limit = null, ?JournalBranchBackfillLog $log = null): array {
        $log = $dryRun ? null : ($log ?? app(JournalBranchBackfillLog::class));

        $report = [
            'dry_run'                => $dryRun,
            'examined'               => 0,
            'filled_journals'        => 0,
            'filled_lines'           => 0,
            'filled_by_source'       => [],
            'filled_lines_by_source' => [],
            'already_assigned'       => 0,
            'concurrent'             => 0,
            'inconsistent'           => 0,
            'lines_without_journal'  => DB::table('general_ledgers')->whereNull('journal_id')->count(),
            'unresolved'             => array_fill_keys(self::UNRESOLVED_REASONS, 0),
            'unresolved_total'       => 0,
            'notes'                  => [
                BranchResolution::NOTE_DISPOSAL_BRANCH_DIFFERS => 0,
                BranchResolution::NOTE_WAREHOUSE_FALLBACK      => 0,
                'cross_branch_allocations'                     => 0,
            ],
            'log_path'      => null,
            'limit_reached' => false,
        ];

        $timezone        = $this->periods->companyTimezone();
        $projectionReset = false;
        $after           = null;
        $window          = 0;

        while (true) {
            // Hanya primary key yang disaring: rencana query tidak bisa jatuh ke indeks lain lalu menyortir ulang tiap putaran.
            $journals = DB::table('journals')
                ->when($after !== null, fn (Builder $query) => $query->where('id', '>', $after))
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', 'source_type', 'source_id', 'posting_key', 'transaction_date', 'branch_id', 'is_closing', 'is_revaluation', 'reverses_journal_id']);

            if ($journals->isEmpty()) {
                break;
            }

            $after = (string) $journals->last()->id;
            $report['examined'] += $journals->count();

            $this->processWindow(++$window, $journals, $timezone, $limit, $log, $projectionReset, $report);

            // Cache dokumen penentu cabang dibuang per jendela (bukan hanya di akhir): proses konsol panjang tidak boleh tumbuh tanpa batas.
            $this->branches->flush();

            if ($report['limit_reached']) {
                break;
            }
        }

        // Ekor jalan tanpa tulis tidak memanggil `forget()` per jendela: rekonsiliasi yang selesai di sela tidak boleh meninggalkan status hijau basi.
        if ($projectionReset) {
            $this->projectionStatus->forget();
        }

        $report['unresolved_total']                  = array_sum($report['unresolved']);
        $report['notes']['cross_branch_allocations'] = $this->crossBranchAllocations();
        $report['log_path']                          = $log?->hasEntries() ? $log->path() : null;
        ksort($report['filled_by_source']);
        ksort($report['filled_lines_by_source']);

        return $report;
    }

    /**
     * @param  Collection<int, object>  $journals
     * @param  array<string, mixed>  $report
     */
    private function processWindow(int $window, Collection $journals, string $timezone, ?int $limit, ?JournalBranchBackfillLog $log, bool &$projectionReset, array &$report): void {
        $lineStats = $this->lineStats($journals->pluck('id')->map(fn ($id): string => (string) $id)->all());

        /** @var list<object> $candidates */
        $candidates = [];
        foreach ($journals as $journal) {
            if ($journal->is_closing) {
                $report['unresolved'][BranchResolution::CLOSING]++;

                continue;
            }
            if ($journal->is_revaluation) {
                $report['unresolved'][BranchResolution::REVALUATION]++;

                continue;
            }

            $stat = $lineStats[(string) $journal->id] ?? ['with_branch' => 0, 'without_branch' => 0];
            if ($journal->branch_id !== null) {
                $report['already_assigned']++;
                $report['inconsistent'] += $stat['without_branch'] > 0 ? 1 : 0;

                continue;
            }
            if ($stat['with_branch'] > 0) {
                $report['inconsistent']++;

                continue;
            }

            $candidates[] = $journal;
        }

        if ($candidates === []) {
            return;
        }

        $originals     = $this->originals($candidates);
        $originalStats = $this->lineStats(array_map(fn (object $original): string => (string) $original->id, array_values($originals)));
        $subjects      = [];
        foreach ($candidates as $journal) {
            $base                            = $originals[(string) $journal->reverses_journal_id] ?? $journal;
            $subjects[(string) $journal->id] = new BranchSubject($base->source_type, $base->source_id, $base->posting_key, $this->companyDay((string) $base->transaction_date, $timezone), true);
        }
        $this->branches->preload(array_values($subjects));

        /** @var array<string, list<array{id: string, source_type: string|null, branch_id: string, lines: int}>> $plan */
        $plan    = [];
        $planned = 0;
        foreach ($candidates as $journal) {
            $resolution = $this->branches->resolve($subjects[(string) $journal->id]);
            if (! $resolution->isResolved()) {
                $reason                        = (string) $resolution->reason;
                $report['unresolved'][$reason] = ($report['unresolved'][$reason] ?? 0) + 1;

                continue;
            }

            // Pembalik hanya diisi bila jurnal asalnya ikut berpasangan (Requirement 5.5): asal yang tidak konsisten (dilewati) atau yang
            // sudah bercabang lain dari hasil penentu membuat pembaliknya dilewati juga, supaya keduanya tidak berbeda cabang.
            $original = $originals[(string) $journal->reverses_journal_id] ?? null;
            if ($original !== null && ! $this->pairsWithOriginal($original, $originalStats[(string) $original->id] ?? ['with_branch' => 0, 'without_branch' => 0], (string) $resolution->branchId)) {
                $report['inconsistent']++;

                continue;
            }

            if ($limit !== null && $limit <= $report['filled_journals'] + $planned) {
                $report['limit_reached'] = true;

                break;
            }

            $plan[(string) $resolution->branchId][] = [
                'id'          => (string) $journal->id,
                'source_type' => $journal->source_type === null ? null : (string) $journal->source_type,
                'branch_id'   => (string) $resolution->branchId,
                'lines'       => $lineStats[(string) $journal->id]['without_branch'] ?? 0,
            ];
            $planned++;
            foreach ($resolution->notes as $note) {
                $report['notes'][$note] = ($report['notes'][$note] ?? 0) + 1;
            }
        }

        if ($plan === []) {
            return;
        }

        if ($log === null) {
            foreach ($plan as $entries) {
                foreach ($entries as $entry) {
                    $report['filled_journals']++;
                    $report['filled_lines'] += $entry['lines'];
                    $this->countBySource($report, $entry);
                }
            }

            return;
        }

        // Bukan arrow function: `$report` dan `$projectionReset` harus ditangkap by reference agar hitungan tidak hilang.
        $written = DB::transaction(function () use ($window, $plan, $log, &$projectionReset, &$report): bool {
            return $this->write($window, $plan, $log, $projectionReset, $report);
        });

        if ($written) {
            $log->markCommitted($window);
            // Rekonsiliasi terjadwal yang membaca sebelum commit ini dapat mencatat status hijau yang basi: hapus lagi sesudah setiap
            // jendela yang di-commit (preseden `JournalBackfillService`), bukan hanya sebelum UPDATE pertama.
            $this->projectionStatus->forget();
        }
    }

    /**
     * Mengunci jurnal yang masih tanpa cabang, mencatatnya ke berkas log, lalu mengisinya (header dan barisnya). Dipanggil di
     * dalam transaksi: bila catatan gagal ditulis, tidak ada jurnal yang berubah.
     *
     * @param  array<string, list<array{id: string, source_type: string|null, branch_id: string, lines: int}>>  $plan  menurut cabang
     * @param  array<string, mixed>  $report
     * @return bool true bila ada jurnal yang dicatat
     */
    private function write(int $window, array $plan, JournalBranchBackfillLog $log, bool &$projectionReset, array &$report): bool {
        /** @var array<string, list<string>> $targets cabang => id jurnal yang masih kosong */
        $targets = [];
        $entries = [];
        $byIdAll = [];
        foreach ($plan as $branchId => $planned) {
            $byId = array_column($planned, null, 'id');
            foreach (array_chunk(array_keys($byId), InListLimit::PRIMARY_KEY) as $ids) {
                $locked = DB::table('journals')->whereIn('id', $ids)->whereNull('branch_id')->lockForUpdate()->pluck('id')->map(fn ($id): string => (string) $id)->all();

                $report['concurrent'] += \count($ids) - \count($locked);
                foreach ($locked as $id) {
                    $targets[$branchId][] = $id;
                    $entries[]            = $byId[$id];
                    $byIdAll[$id]         = $byId[$id];
                }
            }
        }

        if ($entries === []) {
            return false;
        }

        // Sebelum UPDATE pertama: proyeksi saldo dikunci per cabang, jadi angkanya basi begitu baris berpindah kelompok (Requirement 6.1).
        if (! $projectionReset) {
            $this->projectionStatus->forget();
            $projectionReset = true;
        }

        $log->recordJournals($window, $entries);

        // Penanda waktu diambil sesudah kunci dan catatan log (fsync): putaran cek tutup periode yang mulai sebelum commit tetapi sesudah
        // penanda ini tetap ditandai kedaluwarsa (`hasLedgerActivitySince`).
        $now = now();

        foreach ($targets as $branchId => $ids) {
            foreach (array_chunk($ids, InListLimit::PRIMARY_KEY) as $batch) {
                // Syarat `whereNull` di dalam UPDATE: jurnal/baris yang keburu diberi cabang (balapan/jalan paralel) tidak ditimpa.
                $journals = DB::table('journals')->whereIn('id', $batch)->whereNull('branch_id')->update(['branch_id' => $branchId, 'updated_at' => $now]);
                // Jurnal di `$batch` sudah dikunci transaksi ini, jadi biasanya semuanya berubah. Bila ada yang luput (basis data tanpa kunci
                // baris), hanya jurnal yang benar-benar kini membawa cabang ini yang dihitung dan yang barisnya diisi.
                $changed = $journals === \count($batch)
                    ? $batch
                    : DB::table('journals')->whereIn('id', $batch)->where('branch_id', $branchId)->where('updated_at', $now)->pluck('id')->map(fn ($id): string => (string) $id)->all();
                $lines = DB::table('general_ledgers')->whereIn('journal_id', $changed)->whereNull('branch_id')->update(['branch_id' => $branchId, 'updated_at' => $now]);

                $report['filled_journals'] += $journals;
                $report['filled_lines'] += $lines;
                $report['concurrent'] += \count($batch) - $journals;
                foreach ($changed as $id) {
                    $this->countBySource($report, $byIdAll[$id]);
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array{id: string, source_type: string|null, branch_id: string, lines: int}  $entry
     */
    private function countBySource(array &$report, array $entry): void {
        $type = (string) $entry['source_type'];

        $report['filled_by_source'][$type]       = ($report['filled_by_source'][$type] ?? 0) + 1;
        $report['filled_lines_by_source'][$type] = ($report['filled_lines_by_source'][$type] ?? 0) + $entry['lines'];
    }

    /**
     * Jumlah baris Buku Besar (termasuk soft-deleted) per jurnal yang sudah dan belum bercabang, satu query per kelompok id.
     *
     * @param  list<string>  $journalIds
     * @return array<string, array{with_branch: int, without_branch: int}>
     */
    private function lineStats(array $journalIds): array {
        $stats = [];
        foreach (array_chunk($journalIds, InListLimit::PRIMARY_KEY) as $batch) {
            $rows = DB::table('general_ledgers')
                ->whereIn('journal_id', $batch)
                ->groupBy('journal_id')
                ->selectRaw('journal_id, SUM(CASE WHEN branch_id IS NULL THEN 0 ELSE 1 END) AS with_branch, SUM(CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END) AS without_branch')
                ->get();

            foreach ($rows as $row) {
                $stats[(string) $row->journal_id] = ['with_branch' => (int) $row->with_branch, 'without_branch' => (int) $row->without_branch];
            }
        }

        return $stats;
    }

    /**
     * @param  array{with_branch: int, without_branch: int}  $stat
     */
    private function pairsWithOriginal(object $original, array $stat, string $resolvedBranch): bool {
        if ($original->branch_id === null) {
            return $stat['with_branch'] === 0;
        }

        return $stat['without_branch'] === 0 && (string) $original->branch_id === $resolvedBranch;
    }

    /**
     * Jurnal asal dari pembalik pada jendela ini (kunci id jurnal asal).
     *
     * @param  list<object>  $candidates
     * @return array<string, object>
     */
    private function originals(array $candidates): array {
        $ids = [];
        foreach ($candidates as $journal) {
            if ($journal->reverses_journal_id !== null) {
                $ids[(string) $journal->reverses_journal_id] = true;
            }
        }

        $originals = [];
        foreach (array_chunk(array_keys($ids), InListLimit::PRIMARY_KEY) as $batch) {
            foreach (DB::table('journals')->whereIn('id', $batch)->get(['id', 'source_type', 'source_id', 'posting_key', 'transaction_date', 'branch_id']) as $row) {
                $originals[(string) $row->id] = $row;
            }
        }

        return $originals;
    }

    /**
     * Tanggal jurnal sebagai instan dalam zona waktu perusahaan, sehingga `toDateString()` menghasilkan hari kalender
     * perusahaan (bukan hari zona penyimpanan).
     */
    private function companyDay(string $storedDate, string $timezone): CarbonImmutable {
        return CarbonImmutable::parse($storedDate, (string) config('app.timezone'))->setTimezone($timezone);
    }

    /**
     * Alokasi pembayaran aktif yang Payment Entry-nya bercabang berbeda dari dokumen yang dilunasi (U-G1b-3): gambaran besarnya
     * alokasi lintas cabang. Dibaca dari cabang dokumen (bukan cabang jurnal), sehingga hasilnya sama pada dry-run dan jalan
     * sungguhan.
     */
    private function crossBranchAllocations(): int {
        if (! Schema::hasTable('payment_allocations') || ! Schema::hasColumn('payment_entries', 'branch_id')) {
            return 0;
        }

        $total = 0;
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $class) {
            $model = new $class;
            $table = $model->getTable();
            if (! Schema::hasColumn($table, 'branch_id')) {
                continue;
            }

            $total += DB::table('payment_allocations as pa')
                ->join('payment_entries as pe', 'pe.id', '=', 'pa.payment_entry_id')
                ->join("{$table} as d", 'd.id', '=', 'pa.allocatable_id')
                ->where('pa.allocatable_type', $model->getMorphClass())
                ->where('pa.status', 'active')
                ->whereNotNull('pe.branch_id')
                ->whereNotNull('d.branch_id')
                ->whereColumn('pe.branch_id', '!=', 'd.branch_id')
                ->count();
        }

        return $total;
    }
}
