<?php

namespace App\Services\Report\Finance;

use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Buku Besar (Finance Fase 5, Task 4.2-4.3, Requirement 2.4-2.6 dan 12.2): baris jurnal per akun dengan saldo berjalan.
 *
 * Urutan tetap: akun (nomor, lalu id), `transaction_date`, kode jurnal, `line_no`, id. Urutan tidak dapat diubah dari
 * request, karena saldo berjalan hanya bermakna pada urutan itu. Saldo berjalan lintas halaman = saldo awal akun +
 * jumlah baris akun itu sebelum baris pertama halaman. Tidak pernah memuat seluruh baris: halaman berukuran tetap dan
 * ekspor berjalan per potongan. Saldo awal dari `BalanceReader` (proyeksi bila konsisten); bila penyaring pihak atau
 * dokumen sumber aktif, saldo awal dan berjalan hanya mencakup baris yang cocok.
 */
final class GeneralLedgerReport {
    public const KEY      = 'general_ledger';
    public const PER_PAGE = 50;
    public const CHUNK    = 1000;
    private const VIEW    = 'report_ledger_line_view';

    /**
     * Rentang tanggal yang selisih hari kedua ujungnya sampai batas ini dihitung dari view, bukan dari tabel dasar. Tanpa indeks
     * yang berawal dari `transaction_date` (U-5-55), jalur tabel dasar memindai seluruh `general_ledgers` berapa pun rentangnya
     * (biaya mengikuti ukuran tabel), sedangkan view mengikuti ukuran rentang. Pada 1,25 juta baris: satu hari 0,63 detik
     * (tabel dasar) lawan 0,54 (view), satu minggu 0,64 lawan 0,54, satu bulan 0,69 lawan 0,71 (sama), satu kuartal 0,78 lawan
     * 1,03. Batasnya 30 hari selisih (31 hari kalender, kedua ujung inklusif) di titik impas itu; hasilnya sama di kedua jalur.
     */
    private const NARROW_RANGE_DAYS = 30;

    /** Kolom view yang dapat dipetakan ke kolom `general_ledgers` (alias `gl`) pada `baseMovements`. */
    private const BASE_COLUMNS = [
        'transaction_date' => 'gl.transaction_date',
        'account_id'       => 'gl.account_id',
        'branch_id'        => 'gl.branch_id',
        'partyable_type'   => 'gl.partyable_type',
        'partyable_id'     => 'gl.partyable_id',
    ];

    /** Kunci urutan baris di dalam satu akun; NULL (baris tanpa jurnal) diurutkan lebih dulu. */
    private const SORT_KEY = "(transaction_date, COALESCE(journal_code, ''), COALESCE(line_no, 0), id)";

    public function __construct(
        private readonly BalanceReader $balances,
        private readonly FinanceConsistencyChecker $checker,
        private readonly FinanceReportNotices $notices,
        private readonly LedgerReferenceResolver $references,
        private readonly FiscalPeriodService $periods,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, accounts: list<array<string, mixed>>, page: int, perPage: int, total: int, kpi: list<array<string, mixed>>, checks: list<array<string, mixed>>, notices: list<array<string, mixed>>}
     */
    public function page(LedgerFilter $filter, int $page, PermissionChecker $permissions): array {
        $page = max(1, $page);

        // Satu transaksi agar saldo awal, baris, dan pemeriksaan berasal dari keadaan yang sama.
        return DB::transaction(function () use ($filter, $page, $permissions): array {
            $summary = $this->summary($filter);
            $offset  = ($page - 1) * self::PER_PAGE;
            // Satu baris lebih untuk mengetahui apakah akun terakhir berlanjut ke halaman berikutnya.
            ['rows' => $fetched, 'prior' => $prior] = $offset >= $summary['total']
                ? ['rows' => collect(), 'prior' => $this->emptyMovement()]
                : $this->slice($filter, $summary, $offset, self::PER_PAGE + 1);
            $rows = $fetched->take(self::PER_PAGE)->values();
            $next = $fetched->get(self::PER_PAGE);

            $accountIds = $rows->pluck('account_id')->unique()->values()->all();
            if ($summary['total'] === 0 && $filter->accountId() !== null) {
                $accountIds = [$filter->accountId()];
            }
            $accounts = $this->accounts($accountIds);
            $first    = $rows->first();

            $running = [];
            foreach ($accountIds as $accountId) {
                $running[$accountId] = $summary['openings'][$accountId] ?? AccountBalanceBucket::amount(null);
            }
            if ($first !== null) {
                $running[$first->account_id] = $running[$first->account_id]->plus($prior['debit'])->minus($prior['credit']);
            }
            $carried = $running;

            $references = $this->references->resolve($rows, $permissions);
            $timezone   = $this->periods->companyTimezone();
            $lines      = [];
            foreach ($rows as $row) {
                $running[$row->account_id] = $running[$row->account_id]->plus(AccountBalanceBucket::amount($row->debit))->minus(AccountBalanceBucket::amount($row->credit));
                $lines[]                   = $this->line($row, $running[$row->account_id], $accounts[$row->account_id]->balance_type ?? null, $timezone) + $references[$row->id];
            }

            $blocks = [];
            foreach ($accountIds as $accountId) {
                if (! isset($accounts[$accountId])) {
                    continue;
                }
                $blocks[] = $this->accountBlock($accounts[$accountId], $summary) + [
                    'carried'         => (string) AccountBalanceSign::present($carried[$accountId], $accounts[$accountId]->balance_type),
                    'continuesBefore' => $first !== null && $first->account_id === $accountId && $prior['rows'] > 0,
                    'continuesAfter'  => $next !== null && $next->account_id === $accountId,
                ];
            }

            return [
                'rows'     => $lines,
                'accounts' => $blocks,
                'page'     => $page,
                'perPage'  => self::PER_PAGE,
                'total'    => $summary['total'],
                'kpi'      => $this->kpi($filter, $summary),
                'checks'   => $summary['checks'],
                'notices'  => $this->reportNotices($filter, $permissions),
            ];
        });
    }

    /**
     * Ringkasan seluruh populasi: jumlah baris, mutasi dan saldo awal per akun, dan pemeriksaan saldo akhir terhadap
     * Neraca Saldo.
     *
     * @return array{total: int, debit: string, credit: string, movements: array<string, array{rows: int, debit: BigDecimal, credit: BigDecimal}>, openings: array<string, BigDecimal>, checks: list<array<string, mixed>>}
     */
    public function summary(LedgerFilter $filter): array {
        $movements = $this->populationMovements($this->lines($filter), $filter->range());
        $accountId = $filter->accountId();
        $total     = 0;
        $debit     = AccountBalanceBucket::amount(null);
        $credit    = AccountBalanceBucket::amount(null);
        foreach ($movements as $movement) {
            $total += $movement['rows'];
            $debit  = $debit->plus($movement['debit']);
            $credit = $credit->plus($movement['credit']);
        }

        $accountIds = array_keys($movements);
        if ($accountId !== null && ! isset($movements[$accountId])) {
            $accountIds[] = $accountId;
        }

        $openings = [];
        if ($filter->narrowsLines()) {
            $query = LedgerLineRow::query();
            $filter->applyBeforeRange($query);
            foreach ($this->movements($query->toBase()->whereIn('account_id', $accountIds)) as $id => $before) {
                $openings[$id] = $before['debit']->minus($before['credit']);
            }
            $checks = $this->checker->ledger(null, [], []);
        } else {
            $trial = $this->balances->trialBalance($filter->range(), $filter->branchId(), $filter->includeLegacyUnbalanced(), $accountId === null ? null : [$accountId]);
            foreach ($trial as $id => $balance) {
                $openings[$id] = AccountBalanceBucket::amount($balance['opening_balance']);
            }
            $closing = [];
            foreach (array_unique([...array_keys($trial), ...array_keys($movements)]) as $id) {
                $closing[$id] = (string) $this->closing($openings[$id] ?? null, $movements[$id] ?? null);
            }
            $checks = $this->checker->ledger($closing, $trial, $this->accountCodes(array_keys($closing)));
        }

        return [
            'total'     => $total,
            'debit'     => (string) $debit,
            'credit'    => (string) $credit,
            'movements' => $movements,
            'openings'  => $openings,
            'checks'    => $checks,
        ];
    }

    /**
     * Seluruh isi Buku Besar untuk ekspor, per akun: satu entri `opening`, baris-barisnya, lalu satu entri `total`.
     * Dibaca per potongan `CHUNK` baris dengan penanda posisi (bukan offset), tanpa menahan hasil sebelumnya.
     *
     * @param  array<string, mixed>  $summary  keluaran `summary()` dengan filter yang sama
     * @return Generator<int, array<string, mixed>>
     */
    public function export(LedgerFilter $filter, array $summary, PermissionChecker $permissions): Generator {
        $accountIds = array_keys($summary['movements']);
        if ($filter->accountId() !== null && ! isset($summary['movements'][$filter->accountId()])) {
            $accountIds[] = $filter->accountId();
        }
        $timezone = $this->periods->companyTimezone();

        foreach ($this->accounts($accountIds) as $accountId => $account) {
            $block   = $this->accountBlock($account, $summary);
            $running = $summary['openings'][$accountId] ?? AccountBalanceBucket::amount(null);
            yield ['kind' => 'opening', 'account' => $block];

            $last = null;
            do {
                ['rows' => $rows, 'more' => $more] = $this->exportChunk($filter, $accountId, $last, $summary['movements'][$accountId]['rows'] ?? self::CHUNK + 1);
                $references                        = $this->references->resolve($rows, $permissions);
                foreach ($rows as $row) {
                    $running = $running->plus(AccountBalanceBucket::amount($row->debit))->minus(AccountBalanceBucket::amount($row->credit));
                    $last    = $row;
                    yield ['kind' => 'line', 'account' => $block, 'line' => $this->line($row, $running, $account->balance_type, $timezone) + $references[$row->id]];
                }
            } while ($more && $rows->isNotEmpty());

            yield ['kind' => 'total', 'account' => $block];
        }
    }

    /**
     * KPI halaman dan ekspor. Saldo awal dan akhir hanya bila satu akun dipilih.
     *
     * @param  array<string, mixed>  $summary
     * @return list<array{key: string, label: string, value: int|string, type: string}>
     */
    public function kpi(LedgerFilter $filter, array $summary): array {
        $kpi = [
            ['key' => 'total_line', 'label' => __('report.finance.general_ledger.kpi.total_line'), 'value' => $summary['total'], 'type' => 'number'],
            ['key' => 'debit', 'label' => __('report.finance.general_ledger.kpi.debit'), 'value' => $summary['debit'], 'type' => 'amount'],
            ['key' => 'credit', 'label' => __('report.finance.general_ledger.kpi.credit'), 'value' => $summary['credit'], 'type' => 'amount'],
        ];

        $accountId = $filter->accountId();
        $account   = $accountId === null ? null : ($this->accounts([$accountId])[$accountId] ?? null);
        if ($account !== null) {
            $block = $this->accountBlock($account, $summary);
            $kpi[] = ['key' => 'opening', 'label' => __('report.finance.general_ledger.kpi.opening'), 'value' => $block['opening'], 'type' => 'amount'];
            $kpi[] = ['key' => 'closing', 'label' => __('report.finance.general_ledger.kpi.closing'), 'value' => $block['closing'], 'type' => 'amount'];
        }

        return $kpi;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function reportNotices(LedgerFilter $filter, PermissionChecker $permissions): array {
        $notices = $this->notices->for($filter, $permissions, openingBalance: true);
        if ($filter->narrowsLines()) {
            $notices[] = $this->notices->notice('narrowed', __('report.finance.notice.narrowed'));
        }

        return $notices;
    }

    /** Baris populasi filter sebagai query dasar (global scope cabang ikut diterapkan). */
    private function lines(LedgerFilter $filter): Builder {
        $query = LedgerLineRow::query();
        $filter->applyTo($query);

        return $query->toBase();
    }

    /**
     * Urutan baris di dalam satu akun (`SORT_KEY` + `id`). Dipakai hanya pada query yang sudah dibatasi ke satu akun:
     * mengurutkan seluruh populasi sekaligus (akun, lalu kunci ini) memaksa filesort atas semua baris setiap halaman.
     */
    private function withinAccount(Builder $query): Builder {
        return $query->orderBy('transaction_date')
            ->orderByRaw("COALESCE(journal_code, '')")
            ->orderByRaw('COALESCE(line_no, 0)')
            ->orderBy('id');
    }

    /**
     * Baris halaman (`$limit` baris mulai dari `$offset`) menurut urutan laporan: nomor akun, id akun, lalu urutan di
     * dalam akun. Jumlah baris per akun diambil dari ringkasan populasi yang sama, sehingga offset dipetakan ke akun
     * dan posisinya di akun itu, dan hanya baris akun yang tersentuh halaman yang dibaca (`accountRows`).
     *
     * @param  array{movements: array<string, array{rows: int, debit: BigDecimal, credit: BigDecimal}>}  $summary
     * @return array{rows: Collection<int, stdClass>, prior: array{rows: int, debit: BigDecimal, credit: BigDecimal}} `prior`: mutasi baris akun pertama halaman yang berada sebelum halaman
     */
    private function slice(LedgerFilter $filter, array $summary, int $offset, int $limit): array {
        $order = DB::table('accounts')
            ->whereIn('id', array_keys($summary['movements']))
            ->orderBy('account_number')
            ->orderBy('id')
            ->pluck('id');

        $rows  = collect();
        $prior = $this->emptyMovement();
        $skip  = $offset;
        foreach ($order as $accountId) {
            $movement = $summary['movements'][$accountId] ?? $this->emptyMovement();
            if ($skip >= $movement['rows']) {
                $skip -= $movement['rows'];

                continue;
            }

            ['rows' => $chunk, 'prior' => $before] = $this->accountRows($filter, (string) $accountId, $movement, $skip, $limit - $rows->count());
            if ($rows->isEmpty() && $skip > 0 && $chunk->isNotEmpty()) {
                $prior = $before;
            }
            $rows = $rows->concat($chunk);
            $skip = 0;
            if ($rows->count() >= $limit) {
                break;
            }
        }

        return ['rows' => $rows->values(), 'prior' => $prior];
    }

    /**
     * Sampai `$take` baris satu akun mulai dari baris ke-`$skip` menurut urutan laporan, beserta mutasi baris akun itu
     * yang berada sebelum baris pertama (`prior`, kosong bila `$skip` nol).
     *
     * Urutan laporan berawal dari `transaction_date`, jadi baris-baris halaman pasti berada di antara tanggal baris ke-
     * `$skip` dan tanggal baris terakhir halaman menurut urutan tanggal saja (dua tanggal itu dibaca lewat indeks
     * `(account_id, transaction_date)`, tanpa mengurutkan). Hanya baris pada rentang tanggal itu yang diurutkan penuh
     * (kunci `withinAccount`), dan baris dengan tanggal yang sama dengan salah satu batas ikut seluruhnya, jadi urutan di
     * antara baris bertanggal sama tetap menurut kunci penuh. Halaman diiris di SQL (`offset`/`limit` pada urutan penuh
     * rentang itu), dan mutasi sebelum halaman dijumlahkan di SQL: tidak ada baris rentang yang dimuat ke PHP selain
     * baris halaman, berapa pun banyaknya baris yang bertanggal sama (akun hasil impor atau backfill bisa memuat ratusan
     * ribu baris bertanggal sama; seluruh akun menjadi rentangnya). Baris sebelum rentang tidak perlu diurutkan: hanya
     * jumlahnya yang dibutuhkan (satu agregasi, atau selisih terhadap total akun bila halaman berada di paruh kedua akun,
     * supaya pembacaan paling banyak setengah akun). Biaya terburuknya (satu tanggal untuk seluruh akun) sama dengan
     * mengurutkan seluruh akun satu kali per halaman, tetapi memorinya tetap sebesar satu halaman.
     *
     * Hitungan baris akun berasal dari ringkasan (`$account`) yang dibaca dalam transaksi yang sama. Bila pembacaan baris
     * tidak sesuai dengan hitungan itu (mis. view berubah tanpa `baseMovements` ikut berubah), halaman tidak dikosongkan
     * diam-diam: dicatat lewat `Log::warning` dan dibaca dari depan menurut urutan penuh akun (`accountRowsInFullOrder`).
     *
     * @param  array{rows: int, debit: BigDecimal, credit: BigDecimal}  $account  ringkasan akun pada populasi filter
     * @return array{rows: Collection<int, stdClass>, prior: array{rows: int, debit: BigDecimal, credit: BigDecimal}}
     */
    private function accountRows(LedgerFilter $filter, string $accountId, array $account, int $skip, int $take): array {
        $population = fn (): Builder => $this->lines($filter)->where('account_id', $accountId);
        $count      = min($take, $account['rows'] - $skip);
        if ($count < 1) {
            return ['rows' => collect(), 'prior' => $this->emptyMovement()];
        }
        $fromEnd = $skip > intdiv($account['rows'], 2);

        $dates = $fromEnd
            ? $population()->orderByDesc('transaction_date')->offset($account['rows'] - $skip - $count)->limit($count)->pluck('transaction_date')
            : $population()->orderBy('transaction_date')->offset($skip)->limit($count)->pluck('transaction_date');
        if ($dates->count() < $count) {
            return $this->accountRowsInFullOrder($filter, $accountId, $skip, $count, 'tanggal halaman kurang dari hitungan ringkasan');
        }
        $first  = (string) ($fromEnd ? $dates->last() : $dates->first());
        $last   = (string) ($fromEnd ? $dates->first() : $dates->last());
        $window = fn (): Builder => $population()->where('transaction_date', '>=', $first)->where('transaction_date', '<=', $last);

        // Mutasi baris akun yang bertanggal lebih awal dari rentang (semuanya mendahului baris rentang menurut urutan penuh).
        if ($skip === 0) {
            $before = $this->emptyMovement();
        } elseif (! $fromEnd) {
            $before = $this->movements($population()->where('transaction_date', '<', $first))[$accountId] ?? $this->emptyMovement();
        } else {
            $from   = $this->movements($population()->where('transaction_date', '>=', $first))[$accountId] ?? $this->emptyMovement();
            $before = [
                'rows'   => $account['rows'] - $from['rows'],
                'debit'  => $account['debit']->minus($from['debit']),
                'credit' => $account['credit']->minus($from['credit']),
            ];
        }

        // `$start < 0` tidak terjangkau selama tanggal halaman cukup (baris dari tanggal pertama halaman sampai akhir akun paling sedikit
        // sebanyak baris sesudah posisi halaman); penjaga ini hanya pengaman.
        $start = $skip - $before['rows'];
        if ($start < 0) {
            return $this->accountRowsInFullOrder($filter, $accountId, $skip, $count, 'posisi halaman sebelum rentang tanggalnya');
        }
        $ids  = $this->withinAccount($window()->select('id'))->offset($start)->limit($count)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $rows = $this->hydrate($filter, $ids);
        if ($rows->count() < $count) {
            return $this->accountRowsInFullOrder($filter, $accountId, $skip, $count, 'baris rentang kurang dari hitungan ringkasan');
        }
        if ($skip === 0) {
            return ['rows' => $rows, 'prior' => $this->emptyMovement()];
        }

        // Baris rentang yang mendahului baris pertama halaman: tanggalnya paling lambat tanggal baris itu. Pemeriksaan sesudahnya
        // (`$skip` = sebelum rentang + head) secara aritmetika selalu benar selama `ORDER BY` dan perbandingan tuple sepakat, jadi
        // ia hanya menjaga kesepakatan urutan itu (collation, NULL); ia tidak mendeteksi hitungan ringkasan yang basi pada
        // halaman paruh akhir (diakui di design).
        $head = $start === 0 ? $this->emptyMovement() : $this->movementsBefore($window(), $rows->first());
        if ($skip !== $before['rows'] + $head['rows']) {
            return $this->accountRowsInFullOrder($filter, $accountId, $skip, $count, 'jumlah baris sebelum halaman tidak sama dengan posisinya');
        }

        return [
            'rows'  => $rows,
            'prior' => [
                'rows'   => $skip,
                'debit'  => $before['debit']->plus($head['debit']),
                'credit' => $before['credit']->plus($head['credit']),
            ],
        ];
    }

    /**
     * Cadangan `accountRows` bila pembacaan lewat rentang tanggal tidak sesuai dengan ringkasan: halaman dibaca dari depan
     * menurut urutan penuh akun (diurutkan seluruhnya, jadi lebih lambat), tanpa bergantung pada hitungan ringkasan.
     *
     * @return array{rows: Collection<int, stdClass>, prior: array{rows: int, debit: BigDecimal, credit: BigDecimal}}
     */
    private function accountRowsInFullOrder(LedgerFilter $filter, string $accountId, int $skip, int $count, string $reason): array {
        Log::warning('Buku Besar: pembacaan halaman lewat rentang tanggal tidak sesuai dengan ringkasan, dibaca ulang menurut urutan penuh akun.', [
            'account_id' => $accountId, 'skip' => $skip, 'count' => $count, 'reason' => $reason,
        ]);

        $population = fn (): Builder => $this->lines($filter)->where('account_id', $accountId);
        $ids        = $this->withinAccount($population()->select('id'))->offset($skip)->limit($count)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $rows       = $this->hydrate($filter, $ids);
        if ($rows->isEmpty()) {
            return ['rows' => $rows, 'prior' => $this->emptyMovement()];
        }

        return ['rows' => $rows, 'prior' => $skip === 0 ? $this->emptyMovement() : $this->movementsBefore($population(), $rows->first())];
    }

    /**
     * Mutasi baris `$population` (satu akun) yang mendahului `$row` menurut urutan penuh. Syarat tanggal terpisah dari
     * perbandingan kunci supaya indeks `(account_id, transaction_date)` terpakai dan hanya baris sampai tanggal `$row` yang
     * dibaca; perbandingannya dihitung di SQL tanpa memuat barisnya.
     *
     * @return array{rows: int, debit: BigDecimal, credit: BigDecimal}
     */
    private function movementsBefore(Builder $population, stdClass $row): array {
        $query = $population->where('transaction_date', '<=', $row->transaction_date)
            ->whereRaw(self::SORT_KEY . ' < (?, ?, ?, ?)', $this->position($row));

        return $this->movements($query)[(string) $row->account_id] ?? $this->emptyMovement();
    }

    /**
     * Baris lengkap menurut `$ids`, dalam urutan `$ids`.
     *
     * @param  list<string>  $ids
     * @return Collection<int, stdClass>
     */
    private function hydrate(LedgerFilter $filter, array $ids): Collection {
        if ($ids === []) {
            return collect();
        }

        $rows = $this->lines($filter)->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn (string $id) => $rows->get($id))->filter()->values();
    }

    /**
     * Potongan ekspor berikutnya (paling banyak `CHUNK` baris) satu akun, sesudah baris `$last` menurut urutan laporan.
     *
     * Urutan laporan berawal dari `transaction_date`, jadi tanggal baris ke-(`CHUNK` + 1) (dibaca lewat indeks, tanpa
     * mengurutkan) membatasi potongan: baris yang bertanggal lebih awal pasti paling banyak `CHUNK` dan pasti
     * mendahului sisanya. Dengan begitu pengurutan hanya mengerjakan satu potongan, bukan seluruh sisa akun pada setiap
     * potongan (waktu ekspor tumbuh linear, bukan kuadratik). Bila lebih dari `CHUNK` baris memiliki tanggal yang sama
     * dengan baris pertama sisa, potongannya diambil dari kelompok tanggal itu saja. `$accountRows`: jumlah baris akun
     * pada populasi filter (dari ringkasan); akun yang muat dalam satu potongan dibaca dengan satu query.
     *
     * @return array{rows: Collection<int, stdClass>, more: bool} `more`: masih ada baris sesudah potongan ini
     */
    private function exportChunk(LedgerFilter $filter, string $accountId, ?stdClass $last, int $accountRows): array {
        $remaining = function () use ($filter, $accountId, $last): Builder {
            $query = $this->lines($filter)->where('account_id', $accountId);
            if ($last !== null) {
                // Syarat tanggal terpisah supaya indeks (account_id, transaction_date) terpakai.
                $query->where('transaction_date', '>=', $last->transaction_date)
                    ->whereRaw(self::SORT_KEY . ' > (?, ?, ?, ?)', $this->position($last));
            }

            return $query;
        };

        // Akun kecil (jumlah barisnya sudah diketahui dari ringkasan) dibaca sekaligus: tanpa query batas.
        $bound = $last === null && $accountRows <= self::CHUNK ? null : $remaining()->orderBy('transaction_date')->offset(self::CHUNK)->limit(1)->value('transaction_date');
        if ($bound === null) {
            return ['rows' => $this->withinAccount($remaining())->get(), 'more' => false];
        }

        $before = $this->withinAccount($remaining()->where('transaction_date', '<', $bound)->select('id'))->limit(self::CHUNK)->pluck('id')->all();
        if ($before === []) {
            $before = $this->withinAccount($remaining()->where('transaction_date', '=', $bound)->select('id'))->limit(self::CHUNK)->pluck('id')->all();
        }

        return ['rows' => $this->hydrate($filter, $before), 'more' => true];
    }

    /**
     * @return list<int|string>
     */
    private function position(stdClass $row): array {
        return [(string) $row->transaction_date, (string) ($row->journal_code ?? ''), (int) ($row->line_no ?? 0), (string) $row->id];
    }

    /**
     * Jumlah baris, debit, dan kredit per akun untuk seluruh populasi filter. Dibaca dari tabel dasar bila syarat
     * query-nya seluruhnya dapat dipetakan (`baseMovements`) dan rentangnya bukan rentang sempit (`NARROW_RANGE_DAYS`),
     * selain itu dari view; hasilnya sama.
     *
     * @param  Builder  $lines  keluaran `lines()`
     * @return array<string, array{rows: int, debit: BigDecimal, credit: BigDecimal}>
     */
    private function populationMovements(Builder $lines, DateRange $range): array {
        $narrow = $range->from !== null && $range->to !== null
            && (new DateTimeImmutable($range->from))->diff(new DateTimeImmutable($range->to))->days <= self::NARROW_RANGE_DAYS;
        $movements = ($narrow ? null : $this->baseMovements($lines)) ?? $this->movements($lines);
        ksort($movements);

        return $movements;
    }

    /**
     * Agregasi populasi langsung dari `general_ledgers`, tanpa melewati `report_ledger_line_view`. Isinya sama dengan
     * view: baris yang belum dihapus (`deleted_at`) dan tidak milik jurnal yang bukan `posted`/`reversed` (baris tanpa
     * jurnal tetap masuk), dengan syarat yang sama persis dengan `$lines`. Alasan kinerja: view memakai `INNER JOIN
     * accounts` yang membuat MySQL membaca baris lewat indeks `(account_id, transaction_date)` per akun dan mencari jurnal
     * secara acak; tanpa join itu MySQL memindai tabel menurut kunci utama (ULID berurutan waktu, jadi jurnal terbaca
     * hampir berurutan) dan hasilnya 2 sampai 3 kali lebih cepat pada 1 juta baris. Join `accounts` tidak diperlukan:
     * `general_ledgers.account_id` adalah kunci asing `RESTRICT` (akun yang dihapus lunak tetap ada barisnya), jadi setiap
     * baris buku besar pasti punya akun.
     *
     * Syarat `$lines` (termasuk batas cabang pengguna dari global scope `HasBranch`) diambil apa adanya dari query-nya dan
     * dipetakan kolom demi kolom (`BASE_COLUMNS`). Bentuk syarat atau kolom yang tidak dikenal (mis. `legacy_unbalanced`,
     * `source_type`, kolom milik jurnal, atau nama kolom yang bukan string) membuat hasilnya null dan pemanggil memakai
     * view: syarat tidak pernah dibuang.
     *
     * Syarat `deleted_at` dan `NOT EXISTS` jurnal di bawah adalah salinan klausa WHERE `report_ledger_line_view` (migration
     * `2026_12_04_100011` dan pembuatan ulangnya `2026_12_08_100001`). Bila klausa view berubah, ubah juga di sini;
     * `GeneralLedgerPagingEquivalenceTest::test_the_base_table_conditions_still_mirror_the_view_definition` gagal bila
     * keduanya tidak lagi sama. Akun tidak digabungkan (lihat di atas), jadi baris yang `account_id`-nya tidak ada di
     * `accounts` (tidak mungkin selama kunci asing berlaku) dihitung di sini tetapi tidak muncul di view.
     *
     * @return array<string, array{rows: int, debit: BigDecimal, credit: BigDecimal}>|null
     */
    private function baseMovements(Builder $lines): ?array {
        if ($lines->from !== self::VIEW || $lines->joins !== null || $lines->groups !== null || $lines->havings !== null
            || $lines->orders !== null || $lines->unions !== null || $lines->limit !== null || $lines->offset !== null) {
            return null;
        }

        $query = DB::table('general_ledgers as gl')->whereNull('gl.deleted_at');
        foreach ($lines->wheres as $where) {
            if (($where['boolean'] ?? null) !== 'and' || $where['type'] !== 'Basic') {
                return null;
            }
            if (! \is_string($where['column'])) {
                return null;
            }
            $column = self::BASE_COLUMNS[str_replace(self::VIEW . '.', '', $where['column'])] ?? null;
            if ($column === null) {
                return null;
            }
            $query->where($column, $where['operator'], $where['value']);
        }

        $movements = [];
        $rows      = $query
            ->whereNotExists(fn (Builder $journal) => $journal->selectRaw('1')->from('journals as j')
                ->whereColumn('j.id', 'gl.journal_id')
                ->where(fn (Builder $inactive) => $inactive->whereNull('j.status')->orWhereNotIn('j.status', ['posted', 'reversed'])))
            ->selectRaw('gl.account_id as account_id, COUNT(*) as line_count, SUM(gl.debit) as debit, SUM(gl.credit) as credit')
            ->groupBy('gl.account_id')
            ->get();
        foreach ($rows as $row) {
            $movements[$row->account_id] = [
                'rows'   => (int) $row->line_count,
                'debit'  => AccountBalanceBucket::amount($row->debit),
                'credit' => AccountBalanceBucket::amount($row->credit),
            ];
        }

        return $movements;
    }

    /**
     * @return array<string, array{rows: int, debit: BigDecimal, credit: BigDecimal}>
     */
    private function movements(Builder $query): array {
        $movements = [];
        foreach ($query->selectRaw('account_id, COUNT(*) as line_count, SUM(debit) as debit, SUM(credit) as credit')->groupBy('account_id')->get() as $row) {
            $movements[$row->account_id] = [
                'rows'   => (int) $row->line_count,
                'debit'  => AccountBalanceBucket::amount($row->debit),
                'credit' => AccountBalanceBucket::amount($row->credit),
            ];
        }

        return $movements;
    }

    /**
     * @return array{rows: int, debit: BigDecimal, credit: BigDecimal}
     */
    private function emptyMovement(): array {
        return ['rows' => 0, 'debit' => AccountBalanceBucket::amount(null), 'credit' => AccountBalanceBucket::amount(null)];
    }

    /**
     * @param  array{rows: int, debit: BigDecimal, credit: BigDecimal}|null  $movement
     */
    private function closing(?BigDecimal $opening, ?array $movement): BigDecimal {
        $movement ??= $this->emptyMovement();

        return ($opening ?? AccountBalanceBucket::amount(null))->plus($movement['debit'])->minus($movement['credit']);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, stdClass> urut nomor akun
     */
    private function accounts(array $ids): array {
        return DB::table('accounts')
            ->whereIn('id', $ids)
            ->orderBy('account_number')
            ->orderBy('id')
            ->get(['id', 'account_number', 'account_name', 'balance_type'])
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function accountCodes(array $ids): array {
        return array_map(fn (stdClass $account) => (string) $account->account_number, $this->accounts($ids));
    }

    /**
     * Total satu akun untuk seluruh rentang, disajikan menurut saldo normalnya.
     *
     * @param  array<string, mixed>  $summary
     * @return array{id: string, number: string, name: string, balanceType: string, opening: string, debit: string, credit: string, closing: string}
     */
    private function accountBlock(stdClass $account, array $summary): array {
        $movement = $summary['movements'][$account->id] ?? $this->emptyMovement();
        $opening  = $summary['openings'][$account->id] ?? AccountBalanceBucket::amount(null);

        return [
            'id'          => (string) $account->id,
            'number'      => (string) $account->account_number,
            'name'        => (string) $account->account_name,
            'balanceType' => AccountBalanceBucket::isCreditNormal($account->balance_type) ? AccountBalanceSign::CREDIT : AccountBalanceSign::DEBIT,
            'opening'     => (string) AccountBalanceSign::present($opening, $account->balance_type),
            'debit'       => (string) $movement['debit'],
            'credit'      => (string) $movement['credit'],
            'closing'     => (string) AccountBalanceSign::present($this->closing($opening, $movement), $account->balance_type),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(stdClass $row, BigDecimal $running, ?string $balanceType, string $timezone): array {
        return [
            'id'          => (string) $row->id,
            'accountId'   => (string) $row->account_id,
            'date'        => CarbonImmutable::parse((string) $row->transaction_date, (string) config('app.timezone'))->setTimezone($timezone)->format('Y-m-d H:i'),
            'journalCode' => $row->journal_code,
            'description' => $row->description,
            'debit'       => (string) AccountBalanceBucket::amount($row->debit),
            'credit'      => (string) AccountBalanceBucket::amount($row->credit),
            'balance'     => (string) AccountBalanceSign::present($running, $balanceType),
            'legacy'      => (bool) $row->legacy_unbalanced,
        ];
    }
}
