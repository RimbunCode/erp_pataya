<?php

namespace App\Services\Finances\Settlement;

use App\Enums\JournalStatus;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sub-ledger piutang/utang per pihak yang bersumber dari baris jurnal akun kontrol (Finance Fase 4, Requirement 4.3-4.5;
 * keputusan pemilik produk 2 Desember 2026, K5-K7). Read-only: hanya `SELECT`. `openItems` BUKAN bagian kelas ini sampai
 * Task 6.5 (K2).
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

    public function __construct(
        private readonly ControlAccountSet $controlAccounts,
        private readonly FiscalPeriodService $periods,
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

            $rows[] = [
                'id'                 => (string) $line->id,
                'transaction_date'   => (string) $line->transaction_date,
                'journal_id'         => (string) $line->journal_id,
                'journal_code'       => (string) $line->journal_code,
                'line_no'            => $line->line_no === null ? null : (int) $line->line_no,
                'account_id'         => (string) $line->account_id,
                'referenceable_type' => $line->referenceable_type,
                'referenceable_id'   => $line->referenceable_id,
                'description'        => $line->description,
                'debit'              => (string) $debit->toScale(self::SCALE),
                'credit'             => (string) $credit->toScale(self::SCALE),
                'running_balance'    => (string) $running->toScale(self::SCALE),
            ];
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
                ->get([
                    'gl.id', 'gl.transaction_date', 'gl.journal_id', 'j.code as journal_code', 'gl.line_no', 'gl.account_id',
                    'gl.referenceable_type', 'gl.referenceable_id', 'gl.description', 'gl.debit', 'gl.credit',
                ])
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
