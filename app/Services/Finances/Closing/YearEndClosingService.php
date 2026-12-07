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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
 * kunci): penegakan periode aktif (U-6-38); seluruh periode minimal `soft_closed` dan periode terakhir tepat
 * `soft_closed` (jurnal penutup diposting di sana; `hard_closed` menolak posting apa pun, jadi periode terakhir yang
 * sudah hard close dibuka kembali lebih dulu), dengan putaran pemeriksaan segar yang lulus pada gerbang hard close
 * periode terakhir (Requirement 6.2: pemeriksaan pra-penutupan dan revaluasi periode terakhir); tahun fiskal sebelumnya
 * sudah `closed` selama `finance_close_sequential` aktif (D-23); peran `retained_earnings` dipetakan ke akun ekuitas
 * neraca (D-24); semua akun laba rugi bersaldo masih dapat diposting. Tahun tanpa saldo laba rugi ditutup tanpa jurnal
 * (U-6-40).
 *
 * Urutan kunci (anti-deadlock; sama dengan posting biasa, yang mengunci akun lalu periode): akun laba rugi dan akun laba
 * ditahan menurut id menaik, lalu seluruh baris `fiscal_years` (tetangga untuk urutan antartahun) menurut tanggal mulai,
 * lalu periode tahun itu menurut tanggal. Pratinjau dihitung ulang di bawah kunci dan dicocokkan dengan sidik jari yang
 * dilihat operator. Kegagalan di tengah membatalkan semuanya.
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
        $current     = FiscalYear::query()->whereKey($year->getKey())->first() ?? $year;
        $minor       = $this->journals->baseCurrency()[1];
        $closingDay  = $current->end_date->toDateString();
        $closingDate = $this->periods->bookingDate($closingDay);
        $closed      = $current->status === FiscalYear::STATUS_CLOSED;
        $blockers    = [];

        /** @var Collection<int, FiscalPeriod> $periods */
        $periods = FiscalPeriod::query()->where('fiscal_year_id', $current->getKey())->orderBy('start_date')->orderBy('id')->get();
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
                    $blockers[] = $this->blocker('period_open', ['periods' => $open->pluck('name')->take(5)->implode(', ')]);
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
                $previous = FiscalYear::query()->whereDate('start_date', '<', $current->start_date->toDateString())->orderByDesc('start_date')->orderByDesc('id')->first();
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
     * Menutup tahun buku. Hanya pelaku dengan izin `close` pada `YearEndClosing` (dibaca dari peran di database); id tahun
     * berasal dari rute dan isi jurnal dihitung di server dari buku besar, bukan dari input. `$fingerprint` (dari
     * `preview()`) bila diberikan harus masih sama: yang ditutup adalah yang dilihat operator. Idempoten: tahun yang sudah
     * `closed` mengembalikan jurnal penutup yang ada tanpa menulis apa pun.
     *
     * @return Journal|null jurnal penutup; null bila tahun itu tidak punya saldo laba rugi untuk dinolkan
     *
     * @throws AuthorizationException bila pelaku tidak berhak
     * @throws YearClosingException bila ada penghalang atau pratinjau berubah
     */
    public function close(FiscalYear $year, ?User $actor, ?string $fingerprint = null): ?Journal {
        $this->assertActorHolds($actor, 'close');

        return DB::transaction(function () use ($year, $actor, $fingerprint): ?Journal {
            $closingDate = $this->periods->bookingDate($year->end_date->toDateString());
            $retained    = $this->retainedAccount($closingDate)[0];

            // 1. Akun laba rugi dan laba ditahan, 2. tahun fiskal, 3. periode tahun itu (urutan kunci kelas ini).
            $this->lockAccounts($this->profitAndLossAccountIds(), $retained === null ? [] : [(string) $retained->getKey()]);
            $years  = FiscalYear::query()->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();
            $locked = $years->firstWhere('id', $year->getKey()) ?? throw (new ModelNotFoundException)->setModel(FiscalYear::class, [$year->getKey()]);
            /** @var Collection<int, FiscalPeriod> $periods */
            $periods = FiscalPeriod::query()->where('fiscal_year_id', $locked->getKey())->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();

            if ($locked->status === FiscalYear::STATUS_CLOSED) {
                return $locked->closing_journal_id === null ? null : Journal::query()->withoutGlobalScopes()->whereKey($locked->closing_journal_id)->first();
            }

            $preview = $this->preview($locked);
            foreach ($preview->blockers as $blocker) {
                throw YearClosingException::because($blocker['code'], $blocker['replace']);
            }
            if ($fingerprint !== null && ! hash_equals($preview->fingerprint(), $fingerprint)) {
                throw YearClosingException::because('preview_changed');
            }

            $journal = $preview->needsJournal() ? $this->postClosingJournal($locked, $preview, $retained) : null;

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

            event(new AuditableModelSaved($locked, self::ACTION_CLOSED, ['status' => FiscalYear::STATUS_OPEN], [
                'status'             => FiscalYear::STATUS_CLOSED,
                'fiscal_year_id'     => $locked->getKey(),
                'closing_journal_id' => $journal?->getKey(),
                'accounts'           => $preview->accountCount(),
                'net_profit'         => $preview->netProfit,
                'actor_id'           => $actor?->getKey(),
            ]));

            return $journal;
        });
    }

    /**
     * Membuka kembali tahun buku yang sudah ditutup (izin `reopen`, alasan WAJIB, Requirement 7.2-7.3): periode terakhir
     * `hard_closed` menjadi `soft_closed` (supaya jurnal pembalik dapat diposting), jurnal penutup dibalik pada tanggal
     * yang sama lewat `JournalReversalService`, dan tahun menjadi `open`. Periode lain tetap `hard_closed`; operator
     * membukanya satu per satu dari yang terakhir lewat halaman Tutup Periode (D-23). Ditolak bila tahun berikutnya sudah
     * ditutup. Idempoten: tahun yang tidak `closed` tidak diubah. Pemegang izin `close_period` diberi tahu (Requirement 7.6).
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

        $notify = null;
        DB::transaction(function () use ($year, $actor, $note, &$notify): void {
            $journalId = FiscalYear::query()->whereKey($year->getKey())->value('closing_journal_id');
            $this->lockAccounts($journalId === null ? [] : DB::table('general_ledgers')->where('journal_id', $journalId)->pluck('account_id')->map(fn ($id): string => (string) $id)->all(), []);
            $years  = FiscalYear::query()->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();
            $locked = $years->firstWhere('id', $year->getKey()) ?? throw (new ModelNotFoundException)->setModel(FiscalYear::class, [$year->getKey()]);
            /** @var Collection<int, FiscalPeriod> $periods */
            $periods = FiscalPeriod::query()->where('fiscal_year_id', $locked->getKey())->orderBy('start_date')->orderBy('id')->lockForUpdate()->get();

            if ($locked->status !== FiscalYear::STATUS_CLOSED) {
                return;
            }

            $startDay = $locked->start_date->toDateString();
            $next     = $years->first(fn (FiscalYear $other): bool => $other->start_date->toDateString() > $startDay);
            if ($next !== null && $next->status === FiscalYear::STATUS_CLOSED) {
                throw YearClosingException::because('next_year_closed', ['year' => $next->name]);
            }

            $last = $periods->last();
            if ($last !== null && $last->isHardClosed()) {
                $this->periods->transitionForYearEnd($last, FiscalPeriod::STATUS_SOFT_CLOSED, $actor, $note);
                $notify = $last;
            }

            $journal = $locked->closing_journal_id === null ? null : Journal::query()->withoutGlobalScopes()->whereKey($locked->closing_journal_id)->first();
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
        });

        if ($notify instanceof FiscalPeriod) {
            $this->periods->notifyReopened($notify->refresh(), $actor, $note, FiscalPeriod::STATUS_HARD_CLOSED, FiscalPeriod::STATUS_SOFT_CLOSED);
        }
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
     * Akun peran `retained_earnings` pada profil yang berlaku di hari penutupan, dan penghalangnya bila belum dipetakan
     * atau bukan akun ekuitas neraca (D-24: operator atau akuntan yang memilih akunnya; sistem tidak menebak).
     *
     * @return array{0: Account|null, 1: string|null}
     */
    private function retainedAccount(CarbonImmutable $closingDate): array {
        try {
            $account = app(AccountRoleResolver::class)->resolveClosingRole(AccountRole::RetainedEarnings, $closingDate);
        } catch (UnresolvedAccountRoleException) {
            return [null, 'role_unmapped'];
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
     * @return list<string>
     */
    private function profitAndLossAccountIds(): array {
        return DB::table('accounts')
            ->where('report_type', StatementSection::REPORT_PROFIT_LOSS)
            ->where('is_group', false)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();
    }

    /**
     * Kunci akun menurut id menaik (urutan yang sama dengan `JournalService`).
     *
     * @param  list<string>  $first
     * @param  list<string>  $second
     */
    private function lockAccounts(array $first, array $second): void {
        $ids = array_values(array_unique([...$first, ...$second]));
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
