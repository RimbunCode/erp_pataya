<?php

namespace App\Services\Report\Finance;

use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
        $movements = $this->movements($this->lines($filter));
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
        $notices = $this->notices->for($filter, $permissions);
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
     * dan posisinya di akun itu, dan hanya baris akun yang tersentuh halaman yang diurutkan. Mutasi sebelum halaman dihitung dari baris pertama halaman.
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
            $count = $summary['movements'][$accountId]['rows'] ?? 0;
            if ($skip >= $count) {
                $skip -= $count;

                continue;
            }

            $chunk = $this->accountRows($filter, (string) $accountId, $skip, $limit - $rows->count());
            if ($rows->isEmpty() && $skip > 0 && $chunk->isNotEmpty()) {
                $prior = $this->movementBefore($filter, $chunk->first());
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
     * `$take` baris satu akun mulai dari baris ke-`$skip` menurut urutan laporan. Dua langkah: urutan ditentukan atas id
     * saja (baris sempit), baru barisnya dibaca lengkap per id.
     *
     * @return Collection<int, stdClass>
     */
    private function accountRows(LedgerFilter $filter, string $accountId, int $skip, int $take): Collection {
        $ids = $this->withinAccount($this->lines($filter)->where('account_id', $accountId)->select('id'))
            ->offset($skip)
            ->limit($take)
            ->pluck('id')
            ->all();

        return $this->hydrate($filter, $ids);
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
     * Mutasi baris akun yang sama sebelum `$row` menurut urutan laporan. Perbandingan posisi (tuple) dipakai, bukan
     * pengurutan ulang: query ini hanya membaca rentang indeks `(account_id, transaction_date)` sampai tanggal `$row`.
     *
     * @return array{rows: int, debit: BigDecimal, credit: BigDecimal}
     */
    private function movementBefore(LedgerFilter $filter, stdClass $row): array {
        $query = $this->lines($filter)
            ->where('account_id', $row->account_id)
            ->where('transaction_date', '<=', $row->transaction_date)
            ->whereRaw(self::SORT_KEY . ' < (?, ?, ?, ?)', $this->position($row));

        return $this->movements($query)[$row->account_id] ?? $this->emptyMovement();
    }

    /**
     * @return list<int|string>
     */
    private function position(stdClass $row): array {
        return [(string) $row->transaction_date, (string) ($row->journal_code ?? ''), (int) ($row->line_no ?? 0), (string) $row->id];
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
