<?php

namespace App\Services\Finances\Settlement;

use App\Enums\JournalStatus;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\InListLimit;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\Rules\PaymentSettlementRule;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sub-ledger piutang/utang per pihak yang bersumber dari baris jurnal akun kontrol (Finance Fase 4, Requirement 4.3-4.5;
 * keputusan pemilik produk 2 Desember 2026, K5-K7). Read-only: hanya `SELECT`. `openItems` (Requirement 5.9, Task 6.5)
 * memakai himpunan baris yang sama, digabung dengan `payment_allocations`.
 *
 * Definisi saldo (K7, sama dengan yang dipakai Task 9 dan tes P-5): `DB::table('general_ledgers')` TANPA scope
 * `exclude_example_data`, hanya baris aktif (`deleted_at IS NULL`), digabung ke `journals` berstatus `posted`/`reversed`
 * (jurnal `reversed` dan pembaliknya saling meniadakan; `voided` tidak ikut; `legacy_origin` dan `legacy_unbalanced`
 * ikut), pada akun yang termasuk `ControlAccountSet`, saldo = Σ`debit` - Σ`kredit` dengan tanda mentah (saldo pemasok
 * negatif; tampilan positif adalah urusan presentasi). Seluruh himpunan akun kontrol dipakai untuk semua jenis pihak
 * (tidak dipisah piutang untuk Customer dan utang untuk Supplier), supaya setiap baris akun kontrol jatuh tepat ke satu
 * wadah: salah satu pihak atau "tanpa pihak" (Σ saldo pihak + tanpa pihak = saldo GL akun kontrol, P-5).
 *
 * Semua nilai dalam mata uang dasar (kolom `debit`/`credit`); tidak ada tampilan jumlah valas pada saldo maupun
 * statement. Jumlah dihitung dengan `BigDecimal` (4 desimal, skala kolom) dan dikembalikan sebagai string, bukan float.
 *
 * Batas `asOf`/`from`/`to` adalah hari kalender dalam zona waktu perusahaan (sama dengan `FiscalPeriodService`): seluruh
 * baris hari itu ikut, sampai awal hari berikutnya (eksklusif) dikonversi ke zona penyimpanan.
 *
 * Instance memo himpunan akun kontrol (lewat `ControlAccountSet`); ambil instance baru per operasi/job.
 */
final class PartyLedgerService {
    private const SCALE = 4;

    /** Jumlah baris statement yang isinya dimuat per query. */
    private const STATEMENT_BATCH = 500;

    /** Indeks alokasi menurut dokumen sumber (nota kredit); lihat `allocationsAt()`. */
    private const ALLOCATION_SOURCE_INDEX = 'payment_allocations_source_status_index';

    public function __construct(
        private readonly ControlAccountSet $controlAccounts,
        private readonly FiscalPeriodService $periods,
        private readonly FxEngine $fx,
    ) {}

    /**
     * Saldo satu pihak pada akhir hari `$asOf`.
     *
     * @param  Model|array{type: string, id: string}  $party  Customer/Supplier, atau pasangan `partyable_type`/`partyable_id`
     * @param  list<string>|null  $accountIds  batasi ke akun kontrol tertentu (irisan dengan himpunan akun kontrol); null = semuanya
     * @return string saldo debit - kredit, 4 desimal
     */
    public function balance(Model|array $party, CarbonInterface|string $asOf, ?array $accountIds = null): string {
        [$type, $id] = $this->partyKey($party);

        $query = $this->base($accountIds)
            ->where('gl.partyable_type', $type)
            ->where('gl.partyable_id', $id)
            ->where('gl.transaction_date', '<', $this->endExclusive($asOf));

        return $this->net($query);
    }

    /**
     * Saldo baris akun kontrol yang TIDAK membawa pihak (Journal Voucher manual, dokumen tanpa customer/supplier, data
     * legacy yang belum di-backfill) pada akhir hari `$asOf` (K6). Baris dengan salah satu kolom pihak kosong dihitung di
     * sini, sehingga tidak ada baris yang hilang dari kedua wadah.
     *
     * @param  list<string>|null  $accountIds  batasi ke akun kontrol tertentu; null = semuanya
     * @return string saldo debit - kredit, 4 desimal
     */
    public function balanceUnassigned(CarbonInterface|string $asOf, ?array $accountIds = null): string {
        $query = $this->base($accountIds)
            ->where(fn (Builder $unassigned) => $unassigned->whereNull('gl.partyable_type')->orWhereNull('gl.partyable_id'))
            ->where('gl.transaction_date', '<', $this->endExclusive($asOf));

        return $this->net($query);
    }

    /**
     * Saldo sub-ledger tiap akun kontrol pada akhir hari `$asOf` (definisi K7): jumlah seluruh pihak dan baris "tanpa
     * pihak". Dipakai rekonsiliasi (Requirement 9.1a).
     *
     * @return array<string, string> id akun => saldo debit - kredit, 4 desimal
     */
    public function subledgerTotalsByAccount(CarbonInterface|string $asOf): array {
        return $this->totalsByAccount($this->base(null)->where('gl.transaction_date', '<', $this->endExclusive($asOf)));
    }

    /**
     * Saldo buku besar tiap akun kontrol pada akhir hari `$asOf`: seluruh baris aktif, TANPA syarat jurnal. Selisihnya
     * dengan `subledgerTotalsByAccount()` adalah baris yang tidak terlihat sub-ledger (mis. milik jurnal `voided` yang
     * barisnya masih aktif).
     *
     * @return array<string, string> id akun => saldo debit - kredit, 4 desimal
     */
    public function ledgerTotalsByAccount(CarbonInterface|string $asOf): array {
        return $this->totalsByAccount(
            DB::table('general_ledgers as gl')
                ->whereNull('gl.deleted_at')
                ->whereIn('gl.account_id', $this->controlAccounts->ids())
                ->where('gl.transaction_date', '<', $this->endExclusive($asOf)),
        );
    }

    /**
     * Pihak yang punya baris akun kontrol sampai akhir hari `$asOf`, urut jenis lalu id, dibaca per kelompok.
     *
     * @param  string|null  $type  batasi ke satu jenis pihak (morph class); null = semua
     * @return iterable<array{type: string, id: string}>
     */
    public function partiesWithEntries(CarbonInterface|string $asOf, int $chunk = 500, ?string $type = null): iterable {
        $end    = $this->endExclusive($asOf);
        $cursor = null;
        do {
            $parties = $this->base(null)
                ->whereNotNull('gl.partyable_type')
                ->whereNotNull('gl.partyable_id')
                ->when($type !== null, fn (Builder $query) => $query->where('gl.partyable_type', $type))
                ->where('gl.transaction_date', '<', $end)
                ->when($cursor !== null, fn (Builder $query) => $query->where(fn (Builder $after) => $after
                    ->where('gl.partyable_type', '>', $cursor['type'])
                    ->orWhere(fn (Builder $same) => $same->where('gl.partyable_type', $cursor['type'])->where('gl.partyable_id', '>', $cursor['id']))))
                ->select(['gl.partyable_type', 'gl.partyable_id'])
                ->distinct()
                ->orderBy('gl.partyable_type')
                ->orderBy('gl.partyable_id')
                ->limit($chunk)
                ->get();

            foreach ($parties as $row) {
                $cursor = ['type' => (string) $row->partyable_type, 'id' => (string) $row->partyable_id];
                yield $cursor;
            }
        } while ($parties->count() === $chunk);
    }

    /**
     * Bagian saldo tiap pihak yang berasal dari jurnal di luar sub-ledger (mis. Journal Voucher berpihak), yang tidak
     * pernah menjadi open item (keputusan pemilik produk 4 Desember 2026, U-9-2). Sengaja ketat agar selisih sungguhan
     * tidak ikut dikecualikan: sumber jurnalnya bukan Sales Invoice, Purchase Invoice, atau Payment Entry (retur
     * termasuk jenis invoice) DAN barisnya merujuk sumber jurnal itu sendiri; jurnal tanpa sumber: merujuk jurnalnya.
     *
     * @param  list<string>|null  $accountIds  batasi ke akun kontrol tertentu; null = semuanya
     * @return array<string, array<string, string>> jenis pihak => id pihak => saldo debit - kredit, 4 desimal
     */
    public function balancesOutsideSubledger(CarbonInterface|string $asOf, ?array $accountIds = null): array {
        $journal = (new Journal)->getMorphClass();

        $rows = $this->base($accountIds)
            ->whereNotNull('gl.partyable_type')
            ->whereNotNull('gl.partyable_id')
            ->where('gl.transaction_date', '<', $this->endExclusive($asOf))
            // Jurnal revaluasi unrealized FX (dan pembaliknya) dilaporkan terpisah lewat `revaluationAdjustments()`.
            ->where('j.is_revaluation', false)
            ->where(fn (Builder $outside) => $outside
                ->where(fn (Builder $manual) => $manual
                    ->whereNull('j.source_type')
                    ->where('gl.referenceable_type', $journal)
                    ->whereColumn('gl.referenceable_id', 'j.id'))
                ->orWhere(fn (Builder $other) => $other
                    ->whereNotIn('j.source_type', $this->documentTypes())
                    ->whereColumn('gl.referenceable_type', 'j.source_type')
                    ->whereColumn('gl.referenceable_id', 'j.source_id')))
            ->groupBy('gl.partyable_type', 'gl.partyable_id')
            ->selectRaw('gl.partyable_type, gl.partyable_id, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $balances[$row->partyable_type][$row->partyable_id] = (string) $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit))->toScale(self::SCALE);
        }

        return $balances;
    }

    /**
     * Penyesuaian revaluasi unrealized FX (Finance Fase 6, Requirement 4.9) per pihak pada akhir hari `$asOf`: Σ(debit -
     * kredit) baris akun kontrol berpihak milik jurnal revaluasi dan pembaliknya (`journals.is_revaluation`), jadi hanya
     * revaluasi yang belum dibalik pada `$asOf` yang tersisa. Baris ini bagian dari saldo pihak (`balance()`) tetapi
     * bukan open item dan bukan bagian "di luar sub-ledger": rekonsiliasi sub-ledger dan umur memakainya sebagai
     * penyesuaian nilai dasar tersendiri (jumlah asing tidak berubah). Pihak tanpa penyesuaian tidak dikembalikan.
     *
     * @param  list<string>|null  $accountIds  batasi ke akun kontrol tertentu; null = semuanya
     * @param  string|null  $partyType  batasi ke satu jenis pihak (morph class); null = semua
     * @param  list<string>|null  $partyIds  batasi ke pihak tertentu (dengan `$partyType`); null = semua
     * @return array<string, array<string, string>> jenis pihak => id pihak => penyesuaian debit - kredit, 4 desimal
     */
    public function revaluationAdjustments(CarbonInterface|string $asOf, ?array $accountIds = null, ?string $partyType = null, ?array $partyIds = null): array {
        $end      = $this->endExclusive($asOf);
        $balances = [];

        foreach (($partyIds === null ? [null] : array_chunk($partyIds, InListLimit::OTHER)) as $batch) {
            $rows = $this->base($accountIds)
                ->where('j.is_revaluation', true)
                ->whereNotNull('gl.partyable_type')
                ->whereNotNull('gl.partyable_id')
                ->where('gl.transaction_date', '<', $end)
                ->when($partyType !== null, fn (Builder $query) => $query->where('gl.partyable_type', $partyType))
                ->when($batch !== null, fn (Builder $query) => $query->whereIn('gl.partyable_id', $batch))
                ->groupBy('gl.partyable_type', 'gl.partyable_id')
                ->selectRaw('gl.partyable_type, gl.partyable_id, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')
                ->get();

            foreach ($rows as $row) {
                $net = $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit));
                if (! $net->isZero()) {
                    $balances[$row->partyable_type][$row->partyable_id] = (string) $net->toScale(self::SCALE);
                }
            }
        }

        return $balances;
    }

    /**
     * Saldo seluruh pihak satu jenis (baris berpihak lengkap) pada akhir hari `$asOf`.
     *
     * @param  list<string>|null  $accountIds  batasi ke akun kontrol tertentu; null = semuanya
     * @return string saldo debit - kredit, 4 desimal
     */
    public function balanceOfPartyType(string $type, CarbonInterface|string $asOf, ?array $accountIds = null): string {
        return $this->net(
            $this->base($accountIds)
                ->where('gl.partyable_type', $type)
                ->whereNotNull('gl.partyable_id')
                ->where('gl.transaction_date', '<', $this->endExclusive($asOf)),
        );
    }

    /**
     * Ringkasan mutasi satu pihak untuk statement yang dibaca per halaman atau per potongan (Finance Fase 5,
     * Requirement 7.5 dan 12.2): sama dengan `statement()`, tanpa memuat barisnya. `$from`/`$to` boleh kosong.
     *
     * `$branchId` menyaring cabang BARIS jurnal (bukan cabang dokumen), seperti laporan buku besar lain.
     *
     * @param  Model|array{type: string, id: string}  $party
     * @return array{opening: string, closing: string, total_debit: string, total_credit: string, count: int}
     */
    public function statementTotals(Model|array $party, CarbonInterface|string|null $from, CarbonInterface|string|null $to, ?string $branchId = null): array {
        [$type, $id]   = $this->partyKey($party);
        [$start, $end] = $this->statementBounds($from, $to);

        $opening = $start === null
            ? (string) BigDecimal::zero()->toScale(self::SCALE)
            : $this->net($this->partyLines($type, $id, $branchId)->where('gl.transaction_date', '<', $start));
        $movement = $this->partyLines($type, $id, $branchId, $start, $end)
            ->selectRaw('COUNT(*) as line_count, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')
            ->first();
        $debit  = $this->amount($movement->sum_debit);
        $credit = $this->amount($movement->sum_credit);

        return [
            'opening'      => $opening,
            'closing'      => (string) BigDecimal::of($opening)->plus($debit)->minus($credit)->toScale(self::SCALE),
            'total_debit'  => (string) $debit->toScale(self::SCALE),
            'total_credit' => (string) $credit->toScale(self::SCALE),
            'count'        => (int) $movement->line_count,
        ];
    }

    /**
     * Satu halaman statement, urut tanggal transaksi, jurnal, nomor baris, id. `carried` adalah saldo sebelum baris
     * pertama halaman: saldo awal ditambah mutasi baris-baris sebelumnya.
     *
     * @param  Model|array{type: string, id: string}  $party
     * @return array{carried: string, rows: list<array{id: string, transaction_date: string, journal_id: string, journal_code: string, line_no: int|null, account_id: string, referenceable_type: string|null, referenceable_id: string|null, description: string|null, debit: string, credit: string, running_balance: string}>}
     */
    public function statementPage(Model|array $party, CarbonInterface|string|null $from, CarbonInterface|string|null $to, ?string $branchId, int $offset, int $limit): array {
        [$type, $id]   = $this->partyKey($party);
        [$start, $end] = $this->statementBounds($from, $to);

        $carried = BigDecimal::of($this->statementTotals($party, $from, $to, $branchId)['opening']);
        if ($offset > 0) {
            $before = DB::query()
                ->fromSub($this->orderedPartyLines($this->partyLines($type, $id, $branchId, $start, $end))->select(['gl.debit', 'gl.credit'])->limit($offset), 'prior')
                ->selectRaw('COALESCE(SUM(debit), 0) as sum_debit, COALESCE(SUM(credit), 0) as sum_credit')
                ->first();
            $carried = $carried->plus($this->amount($before->sum_debit))->minus($this->amount($before->sum_credit));
        }

        $lines = $this->orderedPartyLines($this->partyLines($type, $id, $branchId, $start, $end))
            ->offset($offset)
            ->limit($limit)
            ->get($this->statementColumns());

        $running = $carried;
        $rows    = [];
        foreach ($lines as $line) {
            $running = $running->plus($this->amount($line->debit))->minus($this->amount($line->credit));
            $rows[]  = $this->statementRow($line, $running);
        }

        return ['carried' => (string) $carried->toScale(self::SCALE), 'rows' => $rows];
    }

    /**
     * Seluruh baris statement untuk ekspor, dibaca per potongan dengan penanda posisi (bukan offset). Pemanggil
     * membungkusnya dalam satu transaksi bila ringkasan dan baris harus berasal dari keadaan yang sama.
     *
     * @param  Model|array{type: string, id: string}  $party
     * @return Generator<int, array{id: string, transaction_date: string, journal_id: string, journal_code: string, line_no: int|null, account_id: string, referenceable_type: string|null, referenceable_id: string|null, description: string|null, debit: string, credit: string, running_balance: string}>
     */
    public function statementCursor(Model|array $party, CarbonInterface|string|null $from, CarbonInterface|string|null $to, ?string $branchId = null, int $chunk = 1000): Generator {
        [$type, $id]   = $this->partyKey($party);
        [$start, $end] = $this->statementBounds($from, $to);

        $running = BigDecimal::of($this->statementTotals($party, $from, $to, $branchId)['opening']);
        $last    = null;
        do {
            $query = $this->partyLines($type, $id, $branchId, $start, $end);
            if ($last !== null) {
                // Syarat tanggal terpisah supaya indeks pihak dan tanggal terpakai.
                $query->where('gl.transaction_date', '>=', $last->transaction_date)
                    ->whereRaw('(gl.transaction_date, gl.journal_id, COALESCE(gl.line_no, 0), gl.id) > (?, ?, ?, ?)', [
                        (string) $last->transaction_date, (string) $last->journal_id, (int) ($last->line_no ?? 0), (string) $last->id,
                    ]);
            }
            $lines = $this->orderedPartyLines($query)->limit($chunk)->get($this->statementColumns());
            foreach ($lines as $line) {
                $running = $running->plus($this->amount($line->debit))->minus($this->amount($line->credit));
                $last    = $line;
                yield $this->statementRow($line, $running);
            }
        } while ($lines->count() === $chunk);
    }

    /**
     * @return array{0: string|null, 1: string|null} awal (inklusif) dan akhir (eksklusif) dalam zona penyimpanan
     *
     * @throws InvalidArgumentException bila `$from` jatuh sesudah `$to`
     */
    private function statementBounds(CarbonInterface|string|null $from, CarbonInterface|string|null $to): array {
        $fromDay = $from === null ? null : $this->businessDay($from);
        $toDay   = $to === null ? null : $this->businessDay($to);
        if ($fromDay !== null && $toDay !== null && $fromDay > $toDay) {
            throw new InvalidArgumentException("Statement start date {$fromDay} is after end date {$toDay}.");
        }

        return [$fromDay === null ? null : $this->startOf($fromDay), $toDay === null ? null : $this->endOf($toDay)];
    }

    private function partyLines(string $type, string $id, ?string $branchId, ?string $start = null, ?string $end = null): Builder {
        return $this->base(null)
            ->where('gl.partyable_type', $type)
            ->where('gl.partyable_id', $id)
            ->when($branchId !== null, fn (Builder $query) => $query->where('gl.branch_id', $branchId))
            ->when($start !== null, fn (Builder $query) => $query->where('gl.transaction_date', '>=', $start))
            ->when($end !== null, fn (Builder $query) => $query->where('gl.transaction_date', '<', $end));
    }

    private function orderedPartyLines(Builder $query): Builder {
        return $query->orderBy('gl.transaction_date')
            ->orderBy('gl.journal_id')
            ->orderByRaw('COALESCE(gl.line_no, 0)')
            ->orderBy('gl.id');
    }

    /**
     * @return list<string>
     */
    private function statementColumns(): array {
        return [
            'gl.id', 'gl.transaction_date', 'gl.journal_id', 'j.code as journal_code', 'gl.line_no', 'gl.account_id',
            'gl.referenceable_type', 'gl.referenceable_id', 'gl.description', 'gl.debit', 'gl.credit',
        ];
    }

    /**
     * @return array{id: string, transaction_date: string, journal_id: string, journal_code: string, line_no: int|null, account_id: string, referenceable_type: string|null, referenceable_id: string|null, description: string|null, debit: string, credit: string, running_balance: string}
     */
    private function statementRow(object $line, BigDecimal $running): array {
        return [
            'id'                 => (string) $line->id,
            'transaction_date'   => (string) $line->transaction_date,
            'journal_id'         => (string) $line->journal_id,
            'journal_code'       => (string) $line->journal_code,
            'line_no'            => $line->line_no === null ? null : (int) $line->line_no,
            'account_id'         => (string) $line->account_id,
            'referenceable_type' => $line->referenceable_type,
            'referenceable_id'   => $line->referenceable_id,
            'description'        => $line->description,
            'debit'              => (string) $this->amount($line->debit)->toScale(self::SCALE),
            'credit'             => (string) $this->amount($line->credit)->toScale(self::SCALE),
            'running_balance'    => (string) $running->toScale(self::SCALE),
        ];
    }

    /**
     * @return list<string> jenis dokumen yang dapat menjadi open item
     */
    private function documentTypes(): array {
        return [(new SalesInvoice)->getMorphClass(), (new PurchaseInvoice)->getMorphClass(), (new PaymentEntry)->getMorphClass()];
    }

    /**
     * @return array<string, string>
     */
    private function totalsByAccount(Builder $query): array {
        $totals = [];
        foreach ($query->groupBy('gl.account_id')->selectRaw('gl.account_id, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')->get() as $row) {
            $totals[(string) $row->account_id] = (string) $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit))->toScale(self::SCALE);
        }

        return $totals;
    }

    /**
     * Saldo baris akun kontrol (definisi K7) milik satu dokumen sumber, sepanjang waktu dan tanpa saringan pihak. Untuk
     * invoice ini nilai dasar yang dibukukan, karena baris pelunasannya merujuk Payment Entry; dipakai penyerapan
     * pembulatan pelunasan terakhir (Requirement 7.9).
     *
     * @return string saldo debit - kredit, 4 desimal
     */
    public function documentBalance(Model $document): string {
        return $this->net(
            $this->base(null)
                ->where('gl.referenceable_type', $document->getMorphClass())
                ->where('gl.referenceable_id', $document->getKey()),
        );
    }

    /**
     * Saldo (debit - kredit) baris aktif satu dokumen sumber pada akun-akun tertentu; akun bersaldo nol tidak
     * dikembalikan. Dipakai membaca uang muka sebuah Payment Entry yang masih tertinggal di buku besar (Finance Fase 4,
     * Requirement 5.8).
     *
     * @param  list<string>  $accountIds
     * @return array<string, string> id akun => saldo, 4 desimal
     */
    public function documentBalancesByAccount(Model $document, array $accountIds): array {
        if ($accountIds === []) {
            return [];
        }

        $rows = $this->base($accountIds)
            ->where('gl.referenceable_type', $document->getMorphClass())
            ->where('gl.referenceable_id', $document->getKey())
            ->groupBy('gl.account_id')
            ->selectRaw('gl.account_id, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $net = $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit));
            if (! $net->isZero()) {
                $balances[(string) $row->account_id] = (string) $net;
            }
        }

        return $balances;
    }

    /**
     * Mutasi satu pihak dari awal hari `$from` sampai akhir hari `$to`, berurutan menurut tanggal transaksi lalu jurnal,
     * nomor baris, dan id baris (urutan stabil), dengan saldo awal (semua baris sebelum `$from`) dan saldo berjalan.
     * `closing` selalu `opening` ditambah mutasi baris yang dikembalikan.
     *
     * Saldo awal, daftar id, dan isi baris dibaca dalam satu transaksi: pada MySQL dengan isolasi bawaan (REPEATABLE
     * READ) ketiganya melihat snapshot yang sama, sehingga `closing` sama dengan `balance($party, $to)` pada snapshot itu
     * walau ada pembatalan yang berjalan bersamaan. Pada isolasi yang lebih longgar jaminannya lebih lemah: baris yang
     * berhenti aktif (soft delete, jurnal `voided`) sebelum isinya dibaca tidak ikut tampil.
     *
     * @param  Model|array{type: string, id: string}  $party
     * @param  list<string>|null  $accountIds  batasi ke akun kontrol tertentu; null = semuanya
     * @return array{
     *     opening: string,
     *     closing: string,
     *     total_debit: string,
     *     total_credit: string,
     *     rows: list<array{id: string, transaction_date: string, journal_id: string, journal_code: string, line_no: int|null, account_id: string, referenceable_type: string|null, referenceable_id: string|null, description: string|null, debit: string, credit: string, running_balance: string}>
     * }
     *
     * @throws InvalidArgumentException bila `$from` jatuh sesudah `$to`
     */
    public function statement(Model|array $party, CarbonInterface|string $from, CarbonInterface|string $to, ?array $accountIds = null): array {
        [$type, $id] = $this->partyKey($party);

        $fromDay = $this->businessDay($from);
        $toDay   = $this->businessDay($to);
        if ($fromDay > $toDay) {
            throw new InvalidArgumentException("Statement start date {$fromDay} is after end date {$toDay}.");
        }

        $start = $this->startOf($fromDay);
        $end   = $this->endOf($toDay);

        return DB::transaction(fn (): array => $this->readStatement($type, $id, $start, $end, $accountIds));
    }

    /**
     * Open item satu pihak pada akhir hari `$asOf` (Requirement 5.9; K2). Dokumen yang ditinjau adalah Sales Invoice,
     * Purchase Invoice, dan Payment Entry yang pada `$asOf` punya saldo tidak nol pada baris akun kontrol pihak itu
     * (definisi saldo K7), sehingga draft, dokumen batal, dan dokumen yang belum diposting tidak muncul. Alokasi aktif
     * pada `$asOf`: `allocated_at <= asOf` dan (`reversed_at` null atau `reversed_at > asOf`), dan hanya dihitung bila
     * dokumen di kedua ujungnya (invoice dan Payment Entry) ada di sub-ledger pihak itu pada `$asOf` (keputusan pemilik
     * produk 4 Desember 2026, K-3).
     *
     * - `invoice`: Sales/Purchase Invoice dengan `amount - alokasi aktif > 0`; nota kredit yang diterima ikut
     *   mengurangi.
     * - `credit`: dokumen retur dengan `amount - alokasi aktif > 0` (kredit terbuka): dikurangi pengembalian dananya
     *   dan nota kredit yang bersumber darinya.
     * - `advance`: Payment Entry dengan `paid_amount - Σ payment_amount` alokasi aktif > 0 (uang muka). Pembayaran
     *   bertanggal mundur tetap uang muka sampai jurnal invoicenya berlaku. Sisa yang tidak tertinggal di akun kontrol
     *   (selisih kecil `payment_difference`, D-17) tidak ditampilkan.
     *
     * `amount`, `allocated`, dan `outstanding` dalam mata uang dokumen (tidak bertanda). `outstanding_base` bertanda
     * seperti saldo (debit - kredit) dalam mata uang dasar. Untuk invoice/retur: saldo jurnalnya dikurangi bagian yang
     * sudah dialokasikan pada kurs invoice. Untuk uang muka (keputusan pemilik produk 4 Desember 2026, Requirement 5.9):
     * - pembayaran berjurnal pelunasan: diturunkan dari buku besar, yaitu saldo baris akun kontrolnya (termasuk akun
     *   uang muka) tanpa bagian yang dipakai melunasi dokumen;
     * - selain itu (jurnal Fase 2 atau data lama): sisa pembayaran dikali kurs pembayaran.
     * Selama seluruhnya mata uang dasar, tiap alokasi sudah di-backfill, dan jurnal belum dihapus, Σ `outstanding_base` =
     * `balance()` atas baris dari ketiga jenis dokumen itu. Sebelum backfill alokasi (Task 9), invoice yang dibayar lewat
     * alur lama tampil terbuka penuh berdampingan dengan pembayarannya sebagai uang muka.
     *
     * Pembatalan lama men-soft-delete baris GL (D-13), jadi untuk `$asOf` sebelum pembatalan, dokumen yang dibatalkan
     * sudah tidak ada di sub-ledger; alokasinya (`reversed_at` tetap hari pembatalan) ikut tidak dihitung.
     *
     * Batasan K-3: alokasi pembayaran yang tidak punya baris akun kontrol aktif berpihak ini tidak mengurangi invoice,
     * sama seperti `balance()`. Contohnya pembayaran yang diterapkan tanpa jurnal dan pembayaran lama tanpa pihak
     * sebelum baris pihak di-backfill. Nota kredit tidak punya Payment Entry; ia dihitung bila dokumen di ujung satunya
     * (retur sumbernya, atau faktur yang menerima) ada di sub-ledger pihak itu. Invoice tanpa pemilik dapat dibayar
     * tanpa pihak: pada pengembalian dana seperti itu kredit retur tampil terbuka penuh walau uangnya sudah
     * dikembalikan, cocok dengan `balance()` karena baris pembayarannya masuk saldo "tanpa pihak".
     *
     * Seperti `balance()`, melewati scope cabang dan izin model: pemanggil HTTP/laporan wajib memeriksanya sendiri.
     *
     * @param  Model|array{type: string, id: string}  $party
     * @return list<array{kind: string, document_type: string, document_id: string, code: string|null, date: string, currency_code: string|null, amount: string, allocated: string, outstanding: string, outstanding_base: string}> urut tanggal, kode, id
     */
    public function openItems(Model|array $party, CarbonInterface|string $asOf): array {
        [$type, $id] = $this->partyKey($party);
        $day         = $this->businessDay($asOf);

        // Satu transaksi: pada REPEATABLE READ jurnal, dokumen, dan alokasi dibaca dari snapshot yang sama.
        return DB::transaction(fn (): array => $this->readOpenItems($type, [$id], $day)[$id] ?? []);
    }

    /**
     * `openItems()` untuk banyak pihak sejenis sekaligus (Finance Fase 5, umur piutang/utang): isi tiap pihak sama
     * dengan `openItems()` pihak itu, tetapi jumlah query tidak sebanding dengan jumlah pihak. Dokumen seluruh pihak yang
     * diminta ditahan di memori, jadi pemanggil membatasi jumlah pihak per panggilan.
     *
     * @param  list<string>  $partyIds
     * @return array<string, list<array{kind: string, document_type: string, document_id: string, code: string|null, date: string, currency_code: string|null, amount: string, allocated: string, outstanding: string, outstanding_base: string}>> id pihak => open item; pihak tanpa open item tidak ada
     */
    public function openItemsByParty(string $partyType, array $partyIds, CarbonInterface|string $asOf): array {
        $day = $this->businessDay($asOf);
        if ($partyIds === []) {
            return [];
        }

        return DB::transaction(fn (): array => $this->readOpenItems($partyType, array_values($partyIds), $day));
    }

    /**
     * Query dijalankan sekali untuk gabungan dokumen seluruh pihak; perhitungannya per pihak, dengan saringan alokasi
     * (K-3) atas saldo dokumen milik pihak itu sendiri. Sebuah dokumen dapat tampil pada lebih dari satu pihak.
     *
     * @param  list<string>  $partyIds
     * @return array<string, list<array{kind: string, document_type: string, document_id: string, code: string|null, date: string, currency_code: string|null, amount: string, allocated: string, outstanding: string, outstanding_base: string}>> id pihak => open item urut tanggal, kode, id
     */
    private function readOpenItems(string $partyType, array $partyIds, string $day): array {
        $nets = $this->documentNets($partyType, $partyIds, $this->endOf($day));
        if ($nets === []) {
            return [];
        }

        $paymentType = (new PaymentEntry)->getMorphClass();
        $items       = [];
        // Sekali per pembacaan: setiap panggilan membaca setting, jadi tidak boleh diulang per open item.
        $timezone = $this->periods->companyTimezone();

        foreach ([new SalesInvoice, new PurchaseInvoice] as $invoice) {
            $type = $invoice->getMorphClass();
            $ids  = $this->documentIds($nets, $type);
            if ($ids === []) {
                continue;
            }

            $allocations = $this->allocationsAt($day, fn (Builder $query) => $query->where('allocatable_type', $type), 'allocatable_id', $ids);
            // Nota kredit yang bersumber dari retur di daftar ini mengurangi kredit terbukanya.
            $credits   = $this->allocationsAt($day, fn (Builder $query) => $query->where('source_type', $type), 'source_id', $ids, self::ALLOCATION_SOURCE_INDEX);
            $documents = $this->documentRows($invoice->getTable(), $ids, ['id', 'code', 'date', 'currency_code', 'amount', 'return_against_id']);

            foreach ($nets as $partyId => $own) {
                foreach (array_keys($own[$type] ?? []) as $id) {
                    $document = $documents[$id] ?? null;
                    if ($document === null) {
                        continue;
                    }
                    // Hanya alokasi yang ujung satunya tercatat di sub-ledger pihak ini (K-3): pembayarannya, simetris
                    // dengan uang muka, atau retur sumber nota kreditnya.
                    $rows = [
                        ...array_filter($allocations[$document->id] ?? [], fn (object $row): bool => $row->payment_entry_id !== null
                            ? isset($own[$paymentType][$row->payment_entry_id])
                            : isset($own[$row->source_type][$row->source_id])),
                        ...array_filter($credits[$document->id] ?? [], fn (object $row): bool => isset($own[$row->allocatable_type][$row->allocatable_id])),
                    ];
                    $amount      = $this->amount($document->amount);
                    $allocated   = $this->total($rows, 'allocated_amount');
                    $outstanding = $amount->minus($allocated);
                    if (! $outstanding->isPositive()) {
                        continue;
                    }

                    $isReturn = $document->return_against_id !== null;
                    // Arah pelunasan: alokasi mengurangi piutang (debit) pada Sales Invoice dan utang (kredit) pada
                    // Purchase Invoice; pada retur arahnya terbalik.
                    $sign = ($invoice instanceof SalesInvoice) === $isReturn ? -1 : 1;
                    $base = $own[$type][$document->id]->minus($this->total($rows, 'base_at_invoice_rate')->multipliedBy($sign));

                    $items[$partyId][] = $this->openItem($isReturn ? 'credit' : 'invoice', $type, $document, $amount, $allocated, $outstanding, $base, $timezone);
                }
            }
        }

        $paymentIds = $this->documentIds($nets, $paymentType);
        if ($paymentIds !== []) {
            $allocations  = $this->allocationsAt($day, fn (Builder $query) => $query->where('kind', '!=', PaymentAllocation::KIND_CREDIT_NOTE), 'payment_entry_id', $paymentIds);
            $journaled    = $this->settlementJournaled($paymentIds);
            $baseCurrency = $this->fx->baseCurrency();
            $payments     = $this->documentRows((new PaymentEntry)->getTable(), $paymentIds, ['id', 'code', 'date', 'currency_code', 'paid_amount', 'payment_type', 'exchange_rate']);

            foreach ($nets as $partyId => $own) {
                foreach (array_keys($own[$paymentType] ?? []) as $id) {
                    $payment = $payments[$id] ?? null;
                    if ($payment === null) {
                        continue;
                    }
                    $rows        = array_filter($allocations[$payment->id] ?? [], fn (object $row): bool => isset($own[$row->allocatable_type][$row->allocatable_id]));
                    $amount      = $this->amount($payment->paid_amount);
                    $allocated   = $this->total($rows, 'payment_amount');
                    $outstanding = $amount->minus($allocated);
                    if (! $outstanding->isPositive()) {
                        continue;
                    }

                    if (isset($journaled[$payment->id])) {
                        // Penerimaan mengkredit akun kontrol dan pengeluaran mendebitnya; bagian yang melunasi dokumen
                        // (pada kurs invoice) dikeluarkan, sisanya uang muka menurut buku besar. Nol = sisanya tidak
                        // tertinggal di akun kontrol (selisih kecil `payment_difference`).
                        $settled = $this->total($rows, 'base_at_invoice_rate');
                        $net     = $own[$paymentType][$payment->id];
                        $base    = $payment->payment_type === 'receive' ? $net->plus($settled) : $net->minus($settled);
                        if ($base->isZero()) {
                            continue;
                        }
                    } else {
                        $isBase = \in_array($payment->currency_code, [null, '', $baseCurrency], true);
                        $rate   = $isBase ? BigDecimal::one() : BigDecimal::of(Decimal::normalize($payment->exchange_rate ?? 0));
                        $base   = $outstanding->multipliedBy($rate)->toScale(self::SCALE, RoundingMode::HalfUp);
                        // Penerimaan adalah kredit pada akun piutang; pengeluaran adalah debit pada akun utang.
                        $base = $payment->payment_type === 'receive' ? $base->negated() : $base;
                    }

                    $items[$partyId][] = $this->openItem('advance', $paymentType, $payment, $amount, $allocated, $outstanding, $base, $timezone);
                }
            }
        }

        foreach ($items as &$list) {
            usort($list, fn (array $a, array $b): int => [$a['date'], (string) $a['code'], $a['document_id']] <=> [$b['date'], (string) $b['code'], $b['document_id']]);
        }
        unset($list);

        return $items;
    }

    /**
     * Gabungan id dokumen satu jenis dari seluruh pihak, tanpa ulangan.
     *
     * @param  array<string, array<string, array<string, BigDecimal>>>  $nets
     * @return list<int|string>
     */
    private function documentIds(array $nets, string $documentType): array {
        $ids = [];
        foreach ($nets as $own) {
            $ids += $own[$documentType] ?? [];
        }

        return array_keys($ids);
    }

    /**
     * Payment Entry yang berjurnal pelunasan (`purpose` `settlement`).
     *
     * @param  list<int|string>  $paymentIds
     * @return array<string, true> id Payment Entry => true
     */
    private function settlementJournaled(array $paymentIds): array {
        $morph = (new PaymentEntry)->getMorphClass();
        $found = [];
        foreach (array_chunk($paymentIds, InListLimit::OTHER) as $batch) {
            $keys = array_map(fn (int|string $id): string => "{$morph}:{$id}:" . PaymentSettlementRule::PURPOSE, $batch);
            foreach (DB::table('journals')->whereIn('posting_key', $keys)->pluck('source_id') as $id) {
                $found[(string) $id] = true;
            }
        }

        return $found;
    }

    /**
     * Saldo akun kontrol per dokumen sumber milik tiap pihak sampai `$end` (eksklusif); saldo nol tidak dikembalikan.
     *
     * @param  list<string>  $partyIds
     * @return array<string, array<string, array<string, BigDecimal>>> id pihak => jenis dokumen => id dokumen => saldo
     */
    private function documentNets(string $partyType, array $partyIds, string $end): array {
        $nets = [];
        foreach (array_chunk($partyIds, InListLimit::OTHER) as $batch) {
            $totals = $this->base(null)
                ->where('gl.partyable_type', $partyType)
                ->whereIn('gl.partyable_id', $batch)
                ->where('gl.transaction_date', '<', $end)
                ->whereIn('gl.referenceable_type', $this->documentTypes())
                ->groupBy('gl.partyable_id', 'gl.referenceable_type', 'gl.referenceable_id')
                ->selectRaw('gl.partyable_id, gl.referenceable_type, gl.referenceable_id, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')
                ->get();

            foreach ($totals as $row) {
                $net = $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit));
                if (! $net->isZero()) {
                    $nets[$row->partyable_id][$row->referenceable_type][$row->referenceable_id] = $net;
                }
            }
        }

        return $nets;
    }

    /**
     * Baris dokumen apa adanya (`DB::table`, termasuk contoh dan soft-deleted: keaktifan ditentukan baris jurnalnya).
     *
     * @param  list<int|string>  $ids
     * @param  list<string>  $columns
     * @return array<string, object> id => baris
     */
    private function documentRows(string $table, array $ids, array $columns): array {
        $rows = [];
        foreach (array_chunk($ids, InListLimit::PRIMARY_KEY) as $batch) {
            foreach (DB::table($table)->whereIn('id', $batch)->get($columns) as $row) {
                $rows[$row->id] = $row;
            }
        }

        return $rows;
    }

    /**
     * Alokasi yang aktif pada hari `$day`, dikelompokkan menurut kolom `$key`.
     *
     * `$index`: indeks yang dipaksakan. Kolom `source_type`/`source_id` kosong pada hampir semua alokasi, sehingga statistik
     * indeksnya menyesatkan dan MySQL memilih membaca seluruh tabel untuk daftar id yang panjang (Task 9.1).
     *
     * @param  Closure(Builder): mixed  $filter
     * @param  list<int|string>  $ids
     * @return array<string, list<object>>
     */
    private function allocationsAt(string $day, Closure $filter, string $key, array $ids, ?string $index = null): array {
        $grouped = [];
        foreach (array_chunk($ids, InListLimit::OTHER) as $batch) {
            $query = DB::table('payment_allocations')
                ->when($index !== null, fn (Builder $forced) => $forced->forceIndex((string) $index))
                ->whereIn($key, $batch)
                ->where('allocated_at', '<=', $day)
                ->where(fn (Builder $active) => $active->whereNull('reversed_at')->orWhere('reversed_at', '>', $day));
            $filter($query);

            foreach ($query->get(['payment_entry_id', 'allocatable_type', 'allocatable_id', 'source_type', 'source_id', 'allocated_amount', 'payment_amount', 'base_at_invoice_rate']) as $row) {
                $grouped[$row->{$key}][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * @param  array<int, object>  $rows
     */
    private function total(array $rows, string $column): BigDecimal {
        return array_reduce($rows, fn (BigDecimal $total, object $row): BigDecimal => $total->plus($this->amount($row->{$column})), BigDecimal::zero());
    }

    /**
     * @return array{kind: string, document_type: string, document_id: string, code: string|null, date: string, currency_code: string|null, amount: string, allocated: string, outstanding: string, outstanding_base: string}
     */
    private function openItem(string $kind, string $type, object $document, BigDecimal $amount, BigDecimal $allocated, BigDecimal $outstanding, BigDecimal $base, string $timezone): array {
        return [
            'kind'             => $kind,
            'document_type'    => $type,
            'document_id'      => (string) $document->id,
            'code'             => $document->code ?? null,
            'date'             => CarbonImmutable::parse($document->date, (string) config('app.timezone'))->setTimezone($timezone)->toDateString(),
            'currency_code'    => $document->currency_code,
            'amount'           => (string) $amount->toScale(self::SCALE),
            'allocated'        => (string) $allocated->toScale(self::SCALE),
            'outstanding'      => (string) $outstanding->toScale(self::SCALE),
            'outstanding_base' => (string) $base->toScale(self::SCALE),
        ];
    }

    /**
     * Isi `statement()`; wajib dipanggil di dalam transaksi. `$start` inklusif dan `$end` eksklusif, dalam zona
     * penyimpanan.
     *
     * @param  list<string>|null  $accountIds
     * @return array{opening: string, closing: string, total_debit: string, total_credit: string, rows: list<array{id: string, transaction_date: string, journal_id: string, journal_code: string, line_no: int|null, account_id: string, referenceable_type: string|null, referenceable_id: string|null, description: string|null, debit: string, credit: string, running_balance: string}>}
     */
    private function readStatement(string $type, string $id, string $start, string $end, ?array $accountIds): array {
        $opening = $this->net(
            $this->base($accountIds)
                ->where('gl.partyable_type', $type)
                ->where('gl.partyable_id', $id)
                ->where('gl.transaction_date', '<', $start),
        );

        $ids = $this->base($accountIds)
            ->where('gl.partyable_type', $type)
            ->where('gl.partyable_id', $id)
            ->where('gl.transaction_date', '>=', $start)
            ->where('gl.transaction_date', '<', $end)
            ->orderBy('gl.transaction_date')
            ->orderBy('gl.journal_id')
            ->orderBy('gl.line_no')
            ->orderBy('gl.id')
            ->pluck('gl.id')
            ->all();

        $running     = BigDecimal::of($opening);
        $totalDebit  = BigDecimal::zero();
        $totalCredit = BigDecimal::zero();
        $rows        = [];

        foreach ($this->statementLines($ids) as $line) {
            $debit  = $this->amount($line->debit);
            $credit = $this->amount($line->credit);

            $running     = $running->plus($debit)->minus($credit);
            $totalDebit  = $totalDebit->plus($debit);
            $totalCredit = $totalCredit->plus($credit);

            $rows[] = $this->statementRow($line, $running);
        }

        return [
            'opening'      => $opening,
            'closing'      => (string) $running->toScale(self::SCALE),
            'total_debit'  => (string) $totalDebit->toScale(self::SCALE),
            'total_credit' => (string) $totalCredit->toScale(self::SCALE),
            'rows'         => $rows,
        ];
    }

    /**
     * Isi baris statement menurut urutan `$ids`, dimuat per kelompok: hasil mentah query tidak ditahan di memori bersama
     * hasil akhirnya (hanya satu kelompok pada satu waktu). Saringan keaktifan diulang di sini: id yang barisnya sudah
     * tidak aktif dilewati. Saringan pihak, akun, dan tanggal tidak diulang (tidak berubah pada baris yang sudah dipilih,
     * dan tanpa saringan itu database membaca lewat primary key, bukan memindai ulang seluruh baris pihak tiap kelompok).
     *
     * @param  list<string>  $ids
     * @return Generator<int, object>
     */
    private function statementLines(array $ids): Generator {
        foreach (array_chunk($ids, self::STATEMENT_BATCH) as $batch) {
            $lines = $this->activeLines()
                ->whereIn('gl.id', $batch)
                ->get($this->statementColumns())
                ->keyBy('id');

            foreach ($batch as $id) {
                if (isset($lines[$id])) {
                    yield $lines[$id];
                }
            }
        }
    }

    /**
     * Baris GL aktif pada akun kontrol, dari jurnal `posted`/`reversed` (definisi saldo K7). Kolom penyaring mengikuti
     * indeks `gl_party_account_date_index`: pihak, akun, lalu tanggal transaksi.
     *
     * @param  list<string>|null  $accountIds
     */
    private function base(?array $accountIds): Builder {
        $controlIds = $this->controlAccounts->ids();
        if ($accountIds !== null) {
            $controlIds = array_values(array_intersect($controlIds, $accountIds));
        }

        return $this->activeLines()->whereIn('gl.account_id', $controlIds);
    }

    /** Baris GL aktif dari jurnal `posted`/`reversed`: bagian "keaktifan" definisi saldo K7. */
    private function activeLines(): Builder {
        return DB::table('general_ledgers as gl')
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->whereIn('j.status', [JournalStatus::Posted->value, JournalStatus::Reversed->value]);
    }

    private function net(Builder $query): string {
        $totals = $query
            ->selectRaw('COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit')
            ->first();

        return (string) $this->amount($totals->sum_debit)->minus($this->amount($totals->sum_credit))->toScale(self::SCALE);
    }

    /**
     * SUM decimal bertipe float pada SQLite dan string pada MySQL; keduanya dinormalkan lewat `Decimal` dan dibulatkan ke
     * skala kolom sebelum dijumlahkan.
     */
    private function amount(float|int|string|null $value): BigDecimal {
        return BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($value ?? 0), self::SCALE));
    }

    /**
     * @param  Model|array{type: string, id: string}  $party
     * @return array{0: string, 1: string}
     */
    private function partyKey(Model|array $party): array {
        if ($party instanceof Model) {
            return [$party->getMorphClass(), (string) $party->getKey()];
        }

        $type = $party['type'] ?? null;
        $id   = $party['id'] ?? null;
        if (! \is_string($type) || $type === '' || ! \is_string($id) || $id === '') {
            throw new InvalidArgumentException('Party must be a model or an array with non-empty "type" and "id".');
        }

        return [$type, $id];
    }

    /**
     * Hari kalender (`Y-m-d`) dalam zona waktu perusahaan: string `Y-m-d` dipakai apa adanya, instan dikonversi.
     */
    private function businessDay(CarbonInterface|string $date): string {
        if ($date instanceof CarbonInterface) {
            return $this->periods->businessDay($date);
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Date must be Y-m-d: {$date}");
        }

        return $date;
    }

    /** Awal hari (inklusif) dalam zona penyimpanan, `Y-m-d H:i:s`. */
    private function startOf(string $day): string {
        return CarbonImmutable::parse($day, $this->periods->companyTimezone())
            ->startOfDay()
            ->setTimezone((string) config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }

    /** Awal hari berikutnya (eksklusif) dalam zona penyimpanan, `Y-m-d H:i:s`. */
    private function endOf(string $day): string {
        return CarbonImmutable::parse($day, $this->periods->companyTimezone())
            ->addDay()
            ->startOfDay()
            ->setTimezone((string) config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }

    private function endExclusive(CarbonInterface|string $asOf): string {
        return $this->endOf($this->businessDay($asOf));
    }
}
