<?php

namespace App\Services\Finances\Closing;

use App\Enums\AccountRole;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\JournalAlreadyReversedException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\YearEndClosing;
use App\Models\User\User;
use App\Services\Finances\Closing\Exceptions\YearClosingException;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\InListLimit;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Report\Finance\StatementSection;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Penutupan tahun buku (Finance Fase 6, Requirement 6 dan 7.2-7.3): saldo akun laba rugi tahun fiskal itu dinolkan oleh
 * satu jurnal penutup (`is_closing`) dan selisih bersihnya dipindahkan ke akun peran `retained_earnings`; periode tahun
 * itu menjadi `hard_closed` dan tahun menjadi `closed` dalam satu transaksi.
 *
 * Saldo dibaca dari `report_ledger_line_view` (sumber baris yang sama dengan laporan) untuk baris bertanggal dalam tahun
 * fiskal itu SAJA dan tanpa jurnal `is_closing` (Requirement 6.4); baris jurnal `legacy_unbalanced` ikut (itu saldo
 * buku besar yang sebenarnya). Jurnal penutup bertanggal hari terakhir tahun fiskal (pukul 12.00 zona perusahaan,
 * `FiscalPeriodService::bookingDate()`), tanpa cabang (lintas cabang), dan diposting dengan `allowSoftClosed`.
 *
 * Prasyarat (gagal tertutup; semuanya dikembalikan `preview()` sebagai penghalang dan diperiksa ulang `close()` di bawah
 * kunci dari baris yang terkunci): penegakan periode aktif (U-6-38); seluruh periode minimal `soft_closed` dan periode
 * terakhir tepat `soft_closed` (jurnal penutup diposting di sana; `hard_closed` menolak posting apa pun, jadi periode
 * terakhir yang sudah hard close dibuka kembali lebih dulu), dengan putaran pemeriksaan segar yang lulus pada gerbang
 * hard close periode terakhir (Requirement 6.2: pemeriksaan pra-penutupan dan revaluasi periode terakhir); tahun fiskal
 * sebelumnya sudah `closed` selama `finance_close_sequential` aktif (D-23); peran `retained_earnings` dipetakan ke akun
 * ekuitas neraca yang dapat diposting (D-24); semua akun laba rugi bersaldo masih dapat diposting. Tahun tanpa saldo laba
 * rugi ditutup tanpa jurnal (U-6-40).
 *
 * Konkurensi (MySQL REPEATABLE READ): pembacaan biasa pertama dalam transaksi menetapkan snapshot, jadi pernyataan pertama
 * transaksi selalu pembacaan terkunci. Akun yang akan dipakai (akun laba rugi bersaldo dan akun laba ditahan) ditentukan
 * SEBELUM transaksi dari pratinjau tanpa kunci, lalu di dalam transaksi dikunci menurut id menaik, disusul seluruh
 * baris `fiscal_years` menurut tanggal mulai dan periode tahun itu menurut tanggal (urutan yang sama dengan posting
 * biasa: akun, lalu periode). Sesudah semua kunci dipegang, status, urutan antartahun, gerbang, dan saldo dibaca ulang
 * (snapshot baru, sesudah kunci), dicocokkan dengan sidik jari yang dilihat operator, dan akun yang dipakai tidak boleh
 * keluar dari himpunan yang dikunci (bila bertambah: `preview_changed`). Periode tahun itu dikunci selama agregasi,
 * sehingga posting ke tahun itu menunggu sampai penutupan selesai lalu ditolak karena periodenya `hard_closed`; akun laba
 * rugi yang tidak punya saldo tidak dikunci. Kegagalan di tengah membatalkan semuanya.
 *
 * Batas: `close()` dan `reopen()` tidak boleh dipanggil di dalam transaksi luar bila hasilnya harus pasti tanpa data
 * setengah tertulis (pemetaan `lock_conflict` hanya berlaku bila layanan ini memiliki transaksinya sendiri; di dalam
 * transaksi luar galat konkurensi aslinya dilempar ulang), dan snapshot sebelum kunci hanya terhindar bila transaksi
 * luar belum membaca apa pun. Tes konkurensi MySQL tidak ada di suite (SQLite tidak punya snapshot seperti itu): urutan
 * kunci dan pembacaan sesudah kunci dijaga oleh bentuk kode dan tes perilaku. Residu pembulatan: saldo per akun
 * dibulatkan ke minor unit mata uang dasar, sedangkan baris jurnal yang diposting layanan sudah pada minor unit; hanya
 * baris lama (legacy) yang dapat bernilai di bawah minor unit, dan residu itu (kurang dari setengah minor unit per akun)
 * tersisa pada akunnya sesudah penutupan.
 */
final class YearEndClosingService {
    public const ACTION_CLOSED   = 'year_end_closed';
    public const ACTION_REOPENED = 'year_end_reopened';
    private const MAX_REASON     = 1000;

    public function __construct(
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
        private readonly JournalReversalService $reversals,
    ) {}

    /**
     * Rincian penutupan tanpa menulis apa pun. Tidak melempar karena prasyarat: kekurangannya dikembalikan pada hasil
     * (`blockers`). Tahun yang sudah `closed` dikembalikan tanpa penghalang dan bertanda `alreadyClosed`.
     */
    public function preview(FiscalYear $year): ClosingPreview {
        return $this->build($year);
    }

    /**
     * Isi pratinjau. `$lockedYears` dan `$lockedPeriods` (hasil pembacaan terkunci milik `close()`) bila diberikan menjadi
     * sumber status periode dan urutan antartahun, bukan query ulang: yang menentukan penghalang adalah baris yang
     * terkunci. Saldo, gerbang putaran, dan peran dibaca dari database pada saat ini.
     *
     * @param  Collection<int, FiscalYear>|null  $lockedYears
     * @param  Collection<int, FiscalPeriod>|null  $lockedPeriods
     */
    private function build(FiscalYear $year, ?Collection $lockedYears = null, ?Collection $lockedPeriods = null): ClosingPreview {
        $current     = $lockedYears === null ? (FiscalYear::query()->whereKey($year->getKey())->first() ?? $year) : $year;
        $minor       = $this->journals->baseCurrency()[1];
        $closingDay  = $current->end_date->toDateString();
        $closingDate = $this->periods->bookingDate($closingDay);
        $closed      = $current->status === FiscalYear::STATUS_CLOSED;
        $blockers    = [];

        /** @var Collection<int, FiscalPeriod> $periods */
        $periods = $lockedPeriods ?? FiscalPeriod::query()->where('fiscal_year_id', $current->getKey())->orderBy('start_date')->orderBy('id')->get();
        $last    = $periods->last();
        $gateRun = null;

        [$rows, $net, $unavailable] = $this->closingRows($current, $minor);

        $retained = null;
        if (! $closed) {
            if (! $this->periods->enforcesPeriods()) {
                $blockers[] = $this->blocker('enforcement_off');
            }

            if ($periods->isEmpty()) {
                $blockers[] = $this->blocker('no_periods');
            } else {
                $open = $periods->filter(fn (FiscalPeriod $period): bool => $period->isOpen());
                if ($open->isNotEmpty()) {
                    $names = $open->pluck('name')->take(5)->implode(', ');
                    if ($open->count() > 5) {
                        $names .= ' ' . __('finances/yearEndClosing.and_more', ['count' => $open->count() - 5]);
                    }
                    $blockers[] = $this->blocker('period_open', ['periods' => $names]);
                }
                if ($last->isHardClosed()) {
                    $blockers[] = $this->blocker('last_period_hard_closed', ['period' => $last->name]);
                } elseif ($last->isSoftClosed()) {
                    $gate = $this->periods->closeGate($last, forSoftClose: false);
                    if ($gate['problem'] !== null) {
                        $blockers[] = $this->blocker('last_period_gate', ['period' => $last->name, 'reason' => __("finances/yearEndClosing.gate.{$gate['problem']}")]);
                    }
                    $gateRun = $gate['run_id'];
                }
                if ($last->end_date->toDateString() < $closingDay || $this->periods->resolve($closingDate)?->getKey() !== $last->getKey()) {
                    $blockers[] = $this->blocker('closing_date_uncovered', ['date' => $closingDay]);
                }
            }

            if ($this->periods->closeSequential()) {
                $previous = $this->previousYear($current, $lockedYears);
                if ($previous !== null && $previous->status !== FiscalYear::STATUS_CLOSED) {
                    $blockers[] = $this->blocker('previous_year_open', ['year' => $previous->name]);
                }
            }

            [$retained, $roleBlocker] = $this->retainedAccount($closingDate);
            if ($roleBlocker !== null) {
                $blockers[] = $this->blocker($roleBlocker);
            }
            if ($unavailable !== []) {
                $blockers[] = $this->blocker('accounts_unavailable', ['accounts' => implode(', ', \array_slice($unavailable, 0, 10))]);
            }
        } else {
            [$retained] = $this->retainedAccountById($current);
        }

        return new ClosingPreview(
            year: $current,
            closingDate: $closingDay,
            minorUnit: $minor,
            rows: $rows,
            netProfit: $net,
            retainedAccountId: $retained === null ? null : (string) $retained->getKey(),
            retainedAccountLabel: $retained === null ? null : "{$retained->account_number} - {$retained->account_name}",
            blockers: $blockers,
            periods: $periods->map(fn (FiscalPeriod $period): array => ['id' => (string) $period->getKey(), 'name' => (string) $period->name, 'status' => (string) $period->status])->all(),
            gateRunId: $gateRun,
            alreadyClosed: $closed,
        );
    }

    /**
     * Tahun fiskal tepat sebelum `$current` (menurut tanggal mulai), dari baris terkunci bila ada, atau dari database.
     *
     * @param  Collection<int, FiscalYear>|null  $lockedYears
     */
    private function previousYear(FiscalYear $current, ?Collection $lockedYears): ?FiscalYear {
        $startDay = $current->start_date->toDateString();

        if ($lockedYears !== null) {
            return $lockedYears->filter(fn (FiscalYear $other): bool => $other->start_date->toDateString() < $startDay)->last();
        }

        return FiscalYear::query()->whereDate('start_date', '<', $startDay)->orderByDesc('start_date')->orderByDesc('id')->first();
    }

    /**
     * Menutup tahun buku. Hanya pelaku dengan izin `close` pada `YearEndClosing` (dibaca dari peran di database); id tahun
     * berasal dari rute dan isi jurnal dihitung di server dari buku besar, bukan dari input. Izin itu SAJA yang
     * dibutuhkan: penutupan sudah mensyaratkan seluruh periode lolos pemeriksaan dan sekaligus meng-hard-close periode
     * lain tanpa izin `hard_close_period` (keputusan pemilik produk 7 Desember 2026). `$fingerprint` (dari `preview()`)
     * bila diberikan harus masih sama: yang ditutup adalah yang dilihat operator. Idempoten: tahun yang sudah `closed`
     * mengembalikan jurnal penutup yang ada tanpa menulis apa pun.
     *
     * Prasyarat: jangan dipanggil di dalam transaksi luar bila penolakan `lock_conflict` (deadlock atau lock wait timeout,
     * dicoba ulang satu kali) harus menjamin tidak ada yang tersimpan; di dalam transaksi luar galat konkurensi aslinya
     * dilempar ulang dan pemanggil bertanggung jawab membatalkan transaksinya.
     *
     * @return Journal|null jurnal penutup; null bila tahun itu tidak punya saldo laba rugi untuk dinolkan
     *
     * @throws AuthorizationException bila pelaku tidak berhak
     * @throws YearClosingException bila ada penghalang, pratinjau berubah, atau terjadi konflik kunci
     */
    public function close(FiscalYear $year, ?User $actor, ?string $fingerprint = null): ?Journal {
        $this->assertActorHolds($actor, 'close');

        // Pemetaan `lock_conflict` hanya benar bila layanan ini memiliki transaksinya sendiri: di dalam transaksi luar Laravel
        // tidak me-rollback savepoint saat deadlock, jadi data setengah tertulis bisa ikut tersimpan bila pemanggil menangkap
        // penolakan lalu commit. Karena itu di dalam transaksi luar galat aslinya dilempar ulang.
        $ownsTransaction = DB::transactionLevel() === 0;

        try {
            return $this->closeUnderLock($year, $actor, $fingerprint);
        } catch (DeadlockException|QueryException $e) {
            if ($ownsTransaction && $this->isConcurrencyError($e)) {
                throw YearClosingException::because('lock_conflict');
            }

            throw $e;
        }
    }

    private function closeUnderLock(FiscalYear $year, ?User $actor, ?string $fingerprint): ?Journal {
        // Di luar transaksi dan tanpa kunci: akun yang akan dipakai. Isinya dihitung ulang di bawah kunci dan tidak boleh
        // keluar dari himpunan ini.
        $outside = $this->build($year);
        $lockIds = $outside->alreadyClosed ? [] : $this->accountIdsToLock($outside);

        return DB::transaction(function () use ($year, $actor, $fingerprint, $lockIds): ?Journal {
            // Pernyataan pertama transaksi adalah kunci (akun, lalu tahun, lalu periode), jadi pembacaan sesudahnya melihat
            // data terbaru, bukan snapshot sebelum kunci didapat.
            $this->lockAccounts($lockIds);
            $years  = FiscalYear::query()->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();
            $locked = $years->firstWhere('id', $year->getKey()) ?? throw (new ModelNotFoundException)->setModel(FiscalYear::class, [$year->getKey()]);
            /** @var Collection<int, FiscalPeriod> $periods */
            $periods = FiscalPeriod::query()->where('fiscal_year_id', $locked->getKey())->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();

            if ($locked->status === FiscalYear::STATUS_CLOSED) {
                return $locked->closing_journal_id === null ? null : Journal::query()->withoutGlobalScopes()->whereKey($locked->closing_journal_id)->first();
            }

            $preview = $this->build($locked, $years, $periods);
            foreach ($preview->blockers as $blocker) {
                throw YearClosingException::because($blocker['code'], $blocker['replace']);
            }
            if ($fingerprint !== null && ! hash_equals($preview->fingerprint(), $fingerprint)) {
                throw YearClosingException::because('preview_changed');
            }
            if (array_diff($this->accountIdsToLock($preview), $lockIds) !== []) {
                // Akun yang dipakai bertambah sejak akun dikunci (posting baru atau pemetaan berubah): muat ulang pratinjau.
                throw YearClosingException::because('preview_changed');
            }

            $retained = $preview->retainedAccountId === null ? null : Account::query()->withoutGlobalScopes()->find($preview->retainedAccountId);
            $journal  = $preview->needsJournal() ? $this->postClosingJournal($locked, $preview, $retained) : null;

            // Periode `hard_closed` menolak posting apa pun, jadi jurnal diposting lebih dulu, baru periode dikunci mati.
            $reason = __('finances/yearEndClosing.transition_reason', ['year' => $locked->name]);
            foreach ($periods as $period) {
                if ($period->isSoftClosed()) {
                    $this->periods->transitionForYearEnd($period, FiscalPeriod::STATUS_HARD_CLOSED, $actor, $reason, $period->is($periods->last()) ? $preview->gateRunId : null);
                }
            }

            $locked->forceFill([
                'status'             => FiscalYear::STATUS_CLOSED,
                'closing_journal_id' => $journal?->getKey(),
                'closed_at'          => now(),
                'closed_by_id'       => $actor?->getKey(),
            ])->save();

            // Angka dan jumlah akun laba rugi seluruh perusahaan sengaja tidak masuk log: riwayat aktivitas tahun fiskal
            // dapat terbaca pengguna yang dibatasi cabang; semuanya dapat dibaca dari jurnal penutup (id tersimpan di sini).
            event(new AuditableModelSaved($locked, self::ACTION_CLOSED, ['status' => FiscalYear::STATUS_OPEN], [
                'status'             => FiscalYear::STATUS_CLOSED,
                'fiscal_year_id'     => $locked->getKey(),
                'closing_journal_id' => $journal?->getKey(),
                'actor_id'           => $actor?->getKey(),
            ]));

            return $journal;
        }, 2);
    }

    /**
     * Membuka kembali tahun buku yang sudah ditutup (izin `reopen`, alasan WAJIB, Requirement 7.2-7.3): periode terakhir
     * `hard_closed` menjadi `soft_closed` (supaya jurnal pembalik dapat diposting), jurnal penutup dibalik pada tanggal
     * yang sama lewat `JournalReversalService`, dan tahun menjadi `open`. Periode lain tetap `hard_closed`; operator
     * membukanya satu per satu dari yang terakhir lewat halaman Tutup Periode (D-23). Izin `reopen` pada `YearEndClosing`
     * SAJA yang dibutuhkan, tanpa `reopen_period` (keputusan pemilik produk 7 Desember 2026). Ditolak bila ada tahun
     * SESUDAHNYA yang sudah ditutup, apa pun setting urutan, dan bila tahun itu tertutup tanpa jurnal penutup padahal akun
     * laba rugi tahun itu masih bersaldo (data lama; periksa dengan akuntan). Idempoten: tahun yang tidak `closed` tidak
     * diubah. Pemegang izin `close_period` diberi tahu (Requirement 7.6). Prasyarat transaksi luar: sama dengan `close()`.
     *
     * @throws AuthorizationException
     * @throws YearClosingException
     */
    public function reopen(FiscalYear $year, ?User $actor, ?string $reason): void {
        $this->assertActorHolds($actor, 'reopen');
        $note = $reason === null ? '' : trim($reason);
        if ($note === '' || mb_strlen($note) > self::MAX_REASON) {
            throw YearClosingException::because('reason_invalid', ['max' => self::MAX_REASON]);
        }

        $ownsTransaction = DB::transactionLevel() === 0;

        try {
            $notify = $this->reopenUnderLock($year, $actor, $note);
        } catch (DeadlockException|QueryException $e) {
            if ($ownsTransaction && $this->isConcurrencyError($e)) {
                throw YearClosingException::because('lock_conflict');
            }

            throw $e;
        }

        if ($notify instanceof FiscalPeriod) {
            $this->periods->notifyReopened($notify->refresh(), $actor, $note, FiscalPeriod::STATUS_HARD_CLOSED, FiscalPeriod::STATUS_SOFT_CLOSED);
        }
    }

    private function reopenUnderLock(FiscalYear $year, ?User $actor, string $note): ?FiscalPeriod {
        // Di luar transaksi dan tanpa kunci: id jurnal penutup yang dilihat sekarang dan akun-akunnya. Di bawah kunci, id
        // itu harus masih sama (bila berubah: pengulangan oleh operator), dan jurnalnya wajib ditemukan.
        $seenJournalId = FiscalYear::query()->whereKey($year->getKey())->value('closing_journal_id');
        $accountIds    = $seenJournalId === null ? [] : DB::table('general_ledgers')->where('journal_id', $seenJournalId)->pluck('account_id')->map(fn ($id): string => (string) $id)->all();
        $notify        = null;

        DB::transaction(function () use ($year, $actor, $note, $seenJournalId, $accountIds, &$notify): void {
            $notify = null;
            $this->lockAccounts($accountIds);
            $years  = FiscalYear::query()->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();
            $locked = $years->firstWhere('id', $year->getKey()) ?? throw (new ModelNotFoundException)->setModel(FiscalYear::class, [$year->getKey()]);
            /** @var Collection<int, FiscalPeriod> $periods */
            $periods = FiscalPeriod::query()->where('fiscal_year_id', $locked->getKey())->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();

            if ($locked->status !== FiscalYear::STATUS_CLOSED) {
                return;
            }

            if ((string) $locked->closing_journal_id !== (string) $seenJournalId) {
                throw YearClosingException::because('year_changed');
            }

            $startDay = $locked->start_date->toDateString();
            $later    = $years->first(fn (FiscalYear $other): bool => $other->start_date->toDateString() > $startDay && $other->status === FiscalYear::STATUS_CLOSED);
            if ($later !== null) {
                throw YearClosingException::because('next_year_closed', ['year' => $later->name]);
            }

            $journal = null;
            if ($locked->closing_journal_id !== null) {
                $journal = Journal::query()->withoutGlobalScopes()->whereKey($locked->closing_journal_id)->lockForUpdate()->first()
                    ?? throw YearClosingException::because('closing_journal_missing');
            } elseif ($this->closingRows($locked, $this->journals->baseCurrency()[1])[0] !== []) {
                throw YearClosingException::because('closed_without_journal');
            }

            $last = $periods->last();
            if ($last !== null && $last->isHardClosed()) {
                $this->periods->transitionForYearEnd($last, FiscalPeriod::STATUS_SOFT_CLOSED, $actor, $note);
                $notify = $last;
            }

            if ($journal !== null) {
                try {
                    $this->reversals->reverse($journal, CarbonImmutable::instance($journal->transaction_date), $note, allowSoftClosed: true, allowClosingJournal: true);
                } catch (JournalAlreadyReversedException) {
                    throw YearClosingException::because('closing_journal_not_reversible');
                }
            }

            $locked->forceFill([
                'status'             => FiscalYear::STATUS_OPEN,
                'closing_journal_id' => null,
                'closed_at'          => null,
                'closed_by_id'       => null,
            ])->save();

            event(new AuditableModelSaved($locked, self::ACTION_REOPENED, ['status' => FiscalYear::STATUS_CLOSED, 'closing_journal_id' => $journal?->getKey()], [
                'status'         => FiscalYear::STATUS_OPEN,
                'fiscal_year_id' => $locked->getKey(),
                'reason'         => $note,
                'actor_id'       => $actor?->getKey(),
            ]));
        }, 2);

        return $notify;
    }

    /**
     * Akun yang dipakai jurnal penutup menurut pratinjau: akun laba rugi bersaldo dan akun laba ditahan.
     *
     * @return list<string>
     */
    private function accountIdsToLock(ClosingPreview $preview): array {
        $ids = array_column($preview->rows, 'account_id');
        if ($preview->retainedAccountId !== null) {
            $ids[] = $preview->retainedAccountId;
        }

        return array_values(array_unique(array_map('strval', $ids)));
    }

    private function isConcurrencyError(DeadlockException|QueryException $e): bool {
        return $e instanceof DeadlockException || app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e);
    }

    /**
     * Satu jurnal penutup: tiap akun laba rugi bersaldo tidak nol dinolkan (dikredit bila saldonya debit, sebaliknya),
     * selisih bersihnya pada akun laba ditahan (kredit bila laba, debit bila rugi). Seimbang menurut konstruksi.
     * `postingKey` memakai urutan karena tahun yang dibuka kembali dapat ditutup lagi: penutupan pertama
     * `fiscal_year:{id}:closing`, berikutnya `fiscal_year:{id}:closing:{urutan}` (U-6-37).
     */
    private function postClosingJournal(FiscalYear $year, ClosingPreview $preview, ?Account $retained): Journal {
        $description = __('finances/yearEndClosing.line_description', ['year' => $year->name]);
        $lines       = array_map(fn (array $row): JournalLineDraft => new JournalLineDraft(
            accountId: $row['account_id'],
            debit: $row['closing_debit'],
            credit: $row['closing_credit'],
            description: $description,
        ), $preview->rows);

        $net = BigDecimal::of($preview->netProfit);
        if (! $net->isZero() && $retained !== null) {
            $lines[] = new JournalLineDraft(
                accountId: (string) $retained->getKey(),
                debit: $net->isNegative() ? (string) $net->abs() : 0,
                credit: $net->isPositive() ? (string) $net : 0,
                description: $description,
            );
        }

        $type     = $year->getMorphClass();
        $sequence = Journal::query()->withoutGlobalScopes()
            ->where('source_type', $type)->where('source_id', (string) $year->getKey())
            ->where('is_closing', true)->whereNull('reverses_journal_id')->count() + 1;

        return $this->journals->post(new JournalDraft(
            transactionDate: $this->periods->bookingDate($preview->closingDate),
            lines: $lines,
            postingKey: "fiscal_year:{$year->getKey()}:closing" . ($sequence === 1 ? '' : ":{$sequence}"),
            description: __('finances/yearEndClosing.journal_description', ['year' => $year->name]),
            sourceType: $type,
            sourceId: (string) $year->getKey(),
            allowSoftClosed: true,
            isClosing: true,
        ));
    }

    /**
     * Saldo akun laba rugi tahun fiskal itu (tanpa jurnal penutup, hanya baris bertanggal dalam tahun itu), dibulatkan ke
     * minor unit mata uang dasar per akun; laba bersih = jumlah (kredit - debit). Akun terhapus, nonaktif, atau grup yang
     * masih bersaldo dikembalikan sebagai tidak tersedia (jurnal penutup tidak dapat memostingnya).
     *
     * @return array{0: list<array<string, string>>, 1: string, 2: list<string>}
     */
    private function closingRows(FiscalYear $year, int $minor): array {
        $start = $this->periods->storageDayStart($year->start_date->toDateString());
        $end   = $this->periods->storageDayStart($year->end_date->toDateString(), 1);

        $totals = DB::table('report_ledger_line_view')
            ->where('report_type', StatementSection::REPORT_PROFIT_LOSS)
            ->where('is_closing', 0)
            ->where('transaction_date', '>=', $start)
            ->where('transaction_date', '<', $end)
            ->selectRaw('account_id, MIN(account_number) as account_number, MIN(account_name) as account_name, SUM(debit) as debit, SUM(credit) as credit')
            ->groupBy('account_id')
            ->get();

        $rows = [];
        $net  = BigDecimal::zero();
        foreach ($totals as $total) {
            $debit   = BigDecimal::of($this->amount($total->debit));
            $credit  = BigDecimal::of($this->amount($total->credit));
            $balance = $debit->minus($credit)->toScale($minor, RoundingMode::HALF_UP);
            if ($balance->isZero()) {
                continue;
            }
            $rows[] = [
                'account_id'     => (string) $total->account_id,
                'account_number' => (string) $total->account_number,
                'account_name'   => (string) $total->account_name,
                'debit'          => (string) $debit->toScale($minor, RoundingMode::HALF_UP),
                'credit'         => (string) $credit->toScale($minor, RoundingMode::HALF_UP),
                'balance'        => (string) $balance,
                'closing_debit'  => $balance->isNegative() ? (string) $balance->abs() : '0',
                'closing_credit' => $balance->isPositive() ? (string) $balance : '0',
            ];
            $net = $net->minus($balance);
        }
        usort($rows, fn (array $a, array $b): int => [$a['account_number'], $a['account_id']] <=> [$b['account_number'], $b['account_id']]);

        $unavailable = [];
        if ($rows !== []) {
            $ids = array_column($rows, 'account_id');
            foreach (array_chunk($ids, InListLimit::OTHER) as $batch) {
                $found = DB::table('accounts')->whereIn('id', $batch)
                    ->where(fn ($query) => $query->whereNotNull('deleted_at')->orWhere('is_disabled', true)->orWhere('is_group', true))
                    ->pluck('account_number');
                foreach ($found as $number) {
                    $unavailable[] = (string) $number;
                }
            }
            sort($unavailable);
        }

        return [$rows, (string) $net->toScale($minor, RoundingMode::HALF_UP), $unavailable];
    }

    /**
     * Akun peran `retained_earnings` pada profil yang berlaku di hari penutupan, dan penghalangnya bila belum dipetakan,
     * akunnya tidak dapat dipakai (terhapus, nonaktif, atau grup), atau bukan akun ekuitas neraca (D-24: operator atau
     * akuntan yang memilih akunnya; sistem tidak menebak).
     *
     * @return array{0: Account|null, 1: string|null}
     */
    private function retainedAccount(CarbonImmutable $closingDate): array {
        try {
            $account = app(AccountRoleResolver::class)->resolveClosingRole(AccountRole::RetainedEarnings, $closingDate);
        } catch (UnresolvedAccountRoleException $e) {
            return [null, $e->accountProblem === null ? 'role_unmapped' : 'retained_earnings_unavailable'];
        }

        if ($account->root_type !== 'equity' || $account->report_type !== StatementSection::REPORT_BALANCE_SHEET) {
            return [$account, 'retained_earnings_not_equity'];
        }

        return [$account, null];
    }

    /**
     * Akun laba ditahan dari jurnal penutup tahun yang sudah ditutup (untuk tampilan; tidak menebak dari profil sekarang).
     *
     * @return array{0: Account|null}
     */
    private function retainedAccountById(FiscalYear $year): array {
        if ($year->closing_journal_id === null) {
            return [null];
        }

        $id = DB::table('general_ledgers as gl')
            ->join('accounts as a', 'a.id', '=', 'gl.account_id')
            ->where('gl.journal_id', $year->closing_journal_id)
            ->where('a.report_type', StatementSection::REPORT_BALANCE_SHEET)
            ->value('a.id');

        return [$id === null ? null : Account::query()->withoutGlobalScopes()->find($id)];
    }

    /**
     * Kunci akun menurut id menaik (urutan yang sama dengan `JournalService`).
     *
     * @param  list<string>  $accountIds
     */
    private function lockAccounts(array $accountIds): void {
        $ids = array_values(array_unique($accountIds));
        sort($ids, SORT_STRING);
        foreach (array_chunk($ids, InListLimit::PRIMARY_KEY) as $batch) {
            DB::table('accounts')->whereIn('id', $batch)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    private function assertActorHolds(?User $actor, string $action): void {
        if ($actor === null || ! $this->periods->userHolds($actor, $action, YearEndClosing::class)) {
            throw new AuthorizationException(__('finances/yearEndClosing.errors.permission_required', ['permission' => $action]));
        }
    }

    /**
     * @param  array<string, scalar>  $replace
     * @return array{code: string, replace: array<string, scalar>}
     */
    private function blocker(string $code, array $replace = []): array {
        return ['code' => $code, 'replace' => $replace];
    }

    private function amount(float|int|string|null $value): string {
        return (string) BigDecimal::of(Decimal::normalize($value ?? 0))->toScale(4, RoundingMode::HALF_UP);
    }
}
