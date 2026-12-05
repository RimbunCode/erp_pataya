<?php

namespace App\Services\Finances\Ledger;

use App\Enums\JournalStatus;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Satu-satunya penulis `account_balances` (Finance Fase 5, Task 2.2-2.4, Requirement 3). Proyeksi selalu berubah dalam
 * transaksi yang sama dengan perubahan ledger: posting (`apply`), pembatalan legacy (`void`), atau dibangun ulang dari
 * `report_ledger_line_view` (`rebuild`). Kelas ini hanya MEMBACA `general_ledgers`.
 *
 * Aturan kunci (semua penulis proyeksi): baris akun yang bersangkutan dikunci `FOR UPDATE` dengan urutan `id` menaik
 * sebelum menyentuh proyeksinya. `JournalService::post()` sudah memegang kunci itu, sehingga tidak ada dua transaksi
 * yang menulis kelompok proyeksi yang sama secara bersamaan.
 */
final class AccountBalanceProjector {
    private const TABLE = 'account_balances';
    private const VIEW  = 'report_ledger_line_view';

    /** Batas pengulangan penguncian pembatalan bila himpunannya terus bertambah. */
    private const MAX_LOCK_PASSES = 5;

    /**
     * Menambahkan baris jurnal yang baru diposting. Dipanggil `JournalService::post()` di dalam transaksinya, sesudah
     * semua baris ditulis; akun jurnal sudah terkunci. Jurnal pembalik adalah jurnal biasa (Requirement 3.3).
     */
    public function apply(Journal $journal): void {
        $buckets = [];
        foreach ($journal->lines as $line) {
            $this->accumulate($buckets, $line->account_id, $journal->fiscal_period_id, $line->branch_id, $line->getAttributes()['debit'] ?? null, $line->getAttributes()['credit'] ?? null);
        }

        $this->increment($buckets, $journal->posted_at ?? now());
    }

    /**
     * Pembatalan legacy (soft delete baris GL lewat update massal dan penandaan jurnal `voided`, D-13/F-04): mengurangi
     * proyeksi dengan nilai baris yang akan keluar dari ledger, lalu menjalankan `$mutate`, semuanya dalam satu
     * transaksi (Requirement 3.5). Harus dipanggil SEBELUM baris diubah, karena nilainya dibaca di sini.
     *
     * Urutan kunci: jurnal yang akan di-void (per primary key, sama dengan reversal), lalu akun (sama dengan posting),
     * baru pembacaan terkunci atas himpunan yang diubah.
     *
     * @param  Closure(): Builder<Journal>  $journals  jurnal yang akan ditandai `voided`
     * @param  (Closure(): Builder<GeneralLedger>)|null  $lines  baris yang di-soft-delete
     *                                                           menurut kriteria selain jurnalnya
     * @param  Closure(): void  $mutate  soft delete baris GL dan penandaan `voided`
     */
    public function void(Closure $journals, ?Closure $lines, Closure $mutate): void {
        DB::transaction(function () use ($journals, $lines, $mutate): void {
            $withdrawn = $this->lockWithdrawnLines($journals, $lines);

            $mutate();

            $this->increment($withdrawn, null);
        });
    }

    /**
     * Membangun ulang proyeksi dari ledger, per potongan akun dalam transaksi sendiri (akun dikunci lebih dulu sehingga
     * posting bersamaan menunggu, bukan hilang). Hanya kelompok yang berbeda yang ditulis, sehingga idempoten.
     *
     * `$from`/`$to` membatasi ke periode fiskal yang bersinggungan dengan rentang itu (proyeksi disimpan per periode
     * penuh); kelompok tanpa periode selalu ikut karena tidak dapat dibagi per tanggal.
     */
    public function rebuild(?CarbonInterface $from = null, ?CarbonInterface $to = null, bool $dryRun = false, int $chunk = 50): RebuildReport {
        $periodIds = $this->periodScope($from, $to);
        $accounts  = $differences = $written = $removed = 0;

        $this->eachAccountChunk($chunk, function (array $accountIds) use ($periodIds, $dryRun, &$accounts, &$differences, &$written, &$removed): void {
            DB::transaction(function () use ($accountIds, $periodIds, $dryRun, &$accounts, &$differences, &$written, &$removed): void {
                if (! $dryRun) {
                    $this->lockAccounts($accountIds);
                }

                $accounts += \count($accountIds);
                $stale = [];
                $fresh = [];
                foreach ($this->compare($accountIds, $periodIds, lock: ! $dryRun) as $group) {
                    $differences += $group['differs'] ? 1 : 0;
                    if ($dryRun || ! $group['needs_rewrite']) {
                        continue;
                    }

                    array_push($stale, ...$group['row_ids']);
                    if ($group['expected'] === null) {
                        $removed++;
                    } else {
                        $fresh[] = $this->row($group['expected'], $group['last_journal_at']);
                        $written++;
                    }
                }

                if ($stale !== []) {
                    DB::table(self::TABLE)->whereIn('id', $stale)->delete();
                }
                foreach (array_chunk($fresh, 200) as $rows) {
                    DB::table(self::TABLE)->insert($rows);
                }
            });
        });

        return new RebuildReport($dryRun, $accounts, $differences, $written, $removed, DB::table(self::VIEW)->whereNull('fiscal_period_id')->count());
    }

    /**
     * Membandingkan proyeksi dengan agregasi langsung ledger untuk sekumpulan akun, per (akun, periode, cabang). Dipakai
     * `rebuild()` dan rekonsiliasi. Kelompok yang tidak ada di salah satu sisi bernilai nol di sisi itu.
     *
     * @param  list<string>  $accountIds
     * @param  list<string>|null  $periodIds  null = semua periode; selain itu periode tersebut ditambah kelompok tanpa periode
     * @return array<string, array{expected: AccountBalanceBucket|null, actual: AccountBalanceBucket, row_ids: list<string>, last_journal_at: string|null, differs: bool, needs_rewrite: bool}>
     */
    public function compare(array $accountIds, ?array $periodIds = null, bool $lock = false): array {
        $scope = function ($query) use ($accountIds, $periodIds) {
            $query->whereIn('account_id', $accountIds);
            if ($periodIds !== null) {
                $query->where(fn ($where) => $where->whereNull('fiscal_period_id')->orWhereIn('fiscal_period_id', $periodIds));
            }

            return $query;
        };

        $expected = [];
        $lastAt   = [];
        $ledger   = $scope(DB::table(self::VIEW))
            ->selectRaw('account_id, fiscal_period_id, branch_id, SUM(debit) as debit, SUM(credit) as credit, MAX(journal_posted_at) as last_journal_at')
            ->groupBy('account_id', 'fiscal_period_id', 'branch_id')
            ->get();
        foreach ($ledger as $total) {
            $key = AccountBalanceBucket::keyFor($total->account_id, $total->fiscal_period_id, $total->branch_id);
            $this->accumulate($expected, $total->account_id, $total->fiscal_period_id, $total->branch_id, $total->debit, $total->credit);
            $lastAt[$key] = $total->last_journal_at;
        }

        $actual = [];
        $rows   = [];
        $stored = $scope(DB::table(self::TABLE))->orderBy('balance_key')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        foreach ($stored as $row) {
            $key = AccountBalanceBucket::keyFor($row->account_id, $row->fiscal_period_id, $row->branch_id);
            $this->accumulate($actual, $row->account_id, $row->fiscal_period_id, $row->branch_id, $row->debit_total, $row->credit_total);
            $rows[$key][] = $row;
        }

        $groups = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $key) {
            $want     = $expected[$key] ?? null;
            $have     = $actual[$key] ?? new AccountBalanceBucket($want->accountId, $want->fiscalPeriodId, $want->branchId);
            $zero     = BigDecimal::zero();
            $differs  = ! $have->debit->isEqualTo($want?->debit ?? $zero) || ! $have->credit->isEqualTo($want?->credit ?? $zero);
            $existing = $rows[$key] ?? [];

            $groups[$key] = [
                'expected'        => $want,
                'actual'          => $have,
                'row_ids'         => array_map(fn (object $row) => $row->id, $existing),
                'last_journal_at' => $lastAt[$key] ?? null,
                'differs'         => $differs,
                // Ditulis ulang juga bila bentuk barisnya tidak wajar: kelompok kosong, ganda, atau kuncinya basi.
                'needs_rewrite' => $differs || $want === null || \count($existing) !== 1 || $existing[0]->balance_key !== $key,
            ];
        }
        ksort($groups);

        return $groups;
    }

    /**
     * Menjalankan `$callback` per potongan id akun (urut `id`, termasuk akun terhapus), dengan kursor keyset.
     *
     * @param  Closure(list<string>): void  $callback
     */
    public function eachAccountChunk(int $chunk, Closure $callback): void {
        $last = null;
        while (true) {
            $ids = DB::table('accounts')
                ->when($last !== null, fn ($query) => $query->where('id', '>', $last))
                ->orderBy('id')
                ->limit(max(1, $chunk))
                ->pluck('id')
                ->all();
            if ($ids === []) {
                return;
            }

            $callback($ids);
            $last = $ids[\count($ids) - 1];
        }
    }

    /**
     * Baris yang akan keluar dari ledger akibat pembatalan legacy, sebagai nilai pengurang (negatif) per kelompok.
     *
     * @return array<string, AccountBalanceBucket>
     */
    private function lockWithdrawnLines(Closure $journals, ?Closure $lines): array {
        $rows = $this->lockInvolved($journals, $lines);
        if ($rows->isEmpty()) {
            return [];
        }

        // Sudah terkunci; dibaca terkunci lagi agar statusnya adalah yang terbaru (current read).
        $owners = Journal::query()->withoutGlobalScopes()
            ->whereIn('id', $rows->pluck('journal_id')->filter()->unique()->values()->all())
            ->lockForUpdate()
            ->toBase()
            ->get(['id', 'status', 'fiscal_period_id'])
            ->keyBy('id');

        $buckets = [];
        foreach ($rows as $row) {
            $owner = $row->journal_id === null ? null : $owners->get($row->journal_id);
            // Baris yang sudah di luar ledger (jurnalnya `voided`) tidak pernah dihitung, jadi tidak dikurangkan lagi.
            if ($owner !== null && ! \in_array($owner->status, [JournalStatus::Posted->value, JournalStatus::Reversed->value], true)) {
                continue;
            }
            $this->accumulate($buckets, $row->account_id, $owner?->fiscal_period_id, $row->branch_id, $row->debit, $row->credit);
        }

        foreach ($buckets as $bucket) {
            $bucket->debit  = $bucket->debit->negated();
            $bucket->credit = $bucket->credit->negated();
        }

        return $buckets;
    }

    /**
     * Mengunci semua yang terlibat dalam pembatalan lalu mengembalikan barisnya dari pembacaan terkunci (current read),
     * yaitu himpunan yang sama dengan yang diubah update massal sesudahnya.
     *
     * Urutan kunci sama dengan reversal lalu posting: SEMUA jurnal (yang di-void dan pemilik baris yang ikut keluar)
     * urut `id`, baru SEMUA akun urut `id`. Pembacaan awal tanpa kunci hanya untuk mengetahui himpunannya. Bila current
     * read menemukan jurnal atau akun baru (posting bersamaan), yang baru dikunci lalu dibaca ulang sampai tetap;
     * kunci susulan itu tidak dapat mengikuti urutan global (kunci yang sudah dipegang tidak bisa dilepas), sehingga
     * sisa risikonya deadlock yang dideteksi database dan menggulung pembatalan. Himpunan yang tidak kunjung tetap
     * menggagalkan pembatalan.
     *
     * @return Collection<int, object>
     */
    private function lockInvolved(Closure $journals, ?Closure $lines): Collection {
        $journalIds = $journals()->pluck('id')->all();
        $rows       = $this->activeLines($journalIds, $lines, lock: false);
        if ($journalIds === [] && $rows->isEmpty()) {
            return $rows;
        }

        $lockedJournals = $lockedAccounts = [];
        $newJournals    = array_values(array_unique([...$journalIds, ...$rows->pluck('journal_id')->filter()->all()]));
        $newAccounts    = $rows->pluck('account_id')->unique()->values()->all();
        for ($pass = 0; $pass <= self::MAX_LOCK_PASSES; $pass++) {
            $this->lockJournals($newJournals);
            $this->lockAccounts($newAccounts);
            $lockedJournals = [...$lockedJournals, ...$newJournals];
            $lockedAccounts = [...$lockedAccounts, ...$newAccounts];

            $journalIds = $journals()->lockForUpdate()->pluck('id')->all();
            $rows       = $this->activeLines($journalIds, $lines, lock: true);

            // Diperiksa sesudah tiap pembacaan terkunci, termasuk yang terakhir diizinkan.
            $newJournals = array_values(array_diff(array_unique([...$journalIds, ...$rows->pluck('journal_id')->filter()->all()]), $lockedJournals));
            $newAccounts = array_values(array_diff($rows->pluck('account_id')->unique()->all(), $lockedAccounts));
            if ($newJournals === [] && $newAccounts === []) {
                return $rows;
            }
        }

        throw new RuntimeException('Pembatalan tidak dapat mengunci buku besar karena terus berubah; ulangi pembatalan.');
    }

    /**
     * Baris GL aktif milik jurnal yang di-void, digabung dengan baris menurut kriteria pemanggil.
     *
     * @param  list<string>  $journalIds
     * @return Collection<int, object>
     */
    private function activeLines(array $journalIds, ?Closure $lines, bool $lock): Collection {
        $columns = ['id', 'journal_id', 'account_id', 'branch_id', 'debit', 'credit'];
        $rows    = collect();

        if ($journalIds !== []) {
            // Semua baris jurnal (termasuk data contoh) ikut keluar karena status jurnalnya berubah.
            $query = GeneralLedger::query()->withoutGlobalScope('exclude_example_data')->whereIn('journal_id', $journalIds);
            $rows  = $rows->concat($query->when($lock, fn ($q) => $q->lockForUpdate())->toBase()->get($columns));
        }
        if ($lines !== null) {
            $rows = $rows->concat($lines()->when($lock, fn ($q) => $q->lockForUpdate())->toBase()->get($columns));
        }

        return $rows->unique('id')->values();
    }

    /**
     * @param  list<string>  $journalIds
     */
    private function lockJournals(array $journalIds): void {
        if ($journalIds === []) {
            return;
        }

        sort($journalIds);
        DB::table('journals')->whereIn('id', $journalIds)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * @param  list<string>  $accountIds
     */
    private function lockAccounts(array $accountIds): void {
        if ($accountIds === []) {
            return;
        }

        DB::table('accounts')->whereIn('id', $accountIds)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * @return list<string>|null
     */
    private function periodScope(?CarbonInterface $from, ?CarbonInterface $to): ?array {
        if ($from === null && $to === null) {
            return null;
        }

        return DB::table('fiscal_periods')
            ->when($from !== null, fn ($query) => $query->whereDate('end_date', '>=', $from->toDateString()))
            ->when($to !== null, fn ($query) => $query->whereDate('start_date', '<=', $to->toDateString()))
            ->pluck('id')
            ->all();
    }

    /**
     * @param  array<string, AccountBalanceBucket>  $buckets
     */
    private function accumulate(array &$buckets, string $accountId, ?string $periodId, ?string $branchId, float|int|string|null $debit, float|int|string|null $credit): void {
        $key = AccountBalanceBucket::keyFor($accountId, $periodId, $branchId);
        $buckets[$key] ??= new AccountBalanceBucket($accountId, $periodId, $branchId);
        $buckets[$key]->add($debit, $credit);
    }

    /**
     * Upsert yang menambah (atau mengurangi) total tiap kelompok dalam satu pernyataan, urut kunci.
     *
     * @param  array<string, AccountBalanceBucket>  $buckets
     */
    private function increment(array $buckets, ?CarbonInterface $postedAt): void {
        if ($buckets === []) {
            return;
        }
        ksort($buckets);

        $update   = $this->incrementExpressions(DB::connection());
        $update[] = 'updated_at';
        if ($postedAt !== null) {
            $update[] = 'last_journal_at';
        }

        DB::table(self::TABLE)->upsert(
            array_values(array_map(fn (AccountBalanceBucket $bucket) => $this->row($bucket, $postedAt), $buckets)),
            ['balance_key'],
            $update,
        );
    }

    /**
     * Ekspresi penambahan per driver: MySQL/MariaDB (`ON DUPLICATE KEY UPDATE`) merujuk baris baru dengan `values()`,
     * SQLite/PostgreSQL (`ON CONFLICT`) dengan `excluded`. `ROUND(..., 4)` menjaga SQLite (tanpa tipe desimal) tidak
     * menumpuk galat biner; di MySQL kolomnya memang `decimal(20,4)`.
     *
     * @return array<string, Expression>
     */
    private function incrementExpressions(Connection $connection): array {
        $grammar     = $connection->getQueryGrammar();
        $mysql       = \in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $expressions = [];
        foreach (['debit_total', 'credit_total'] as $column) {
            $current              = $grammar->wrap(self::TABLE . '.' . $column);
            $incoming             = $mysql ? 'values(' . $grammar->wrap($column) . ')' : $grammar->wrap('excluded.' . $column);
            $expressions[$column] = DB::raw('ROUND(' . $current . ' + ' . $incoming . ', ' . AccountBalanceBucket::SCALE . ')');
        }

        return $expressions;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AccountBalanceBucket $bucket, CarbonInterface|string|null $lastJournalAt): array {
        $now = now();

        return [
            'id'               => strtolower((string) Str::ulid()),
            'account_id'       => $bucket->accountId,
            'fiscal_period_id' => $bucket->fiscalPeriodId,
            'branch_id'        => $bucket->branchId,
            'balance_key'      => $bucket->key(),
            'debit_total'      => (string) $bucket->debit,
            'credit_total'     => (string) $bucket->credit,
            'last_journal_at'  => $lastJournalAt,
            'created_at'       => $now,
            'updated_at'       => $now,
        ];
    }
}
