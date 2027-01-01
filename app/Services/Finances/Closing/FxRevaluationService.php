<?php

namespace App\Services\Finances\Closing;

use App\Enums\AccountRole;
use App\Enums\JournalStatus;
use App\Enums\RateType;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\FxRevaluationLine;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\Exceptions\RevaluationException;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\InListLimit;
use App\Services\Finances\Ledger\Branch\BranchSubject;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Finances\Posting\Rules\PaymentSettlementRule;
use App\Services\Finances\Settlement\ControlAccountSet;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\PartyLedgerService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Revaluasi unrealized FX akhir periode (Finance Fase 6, Requirement 4, Q-P6-1 dan Q-P6-2).
 *
 * Cakupan: piutang dan utang valas per dokumen (open item `PartyLedgerService` jenis `invoice` dan `credit`; uang muka
 * belum dicakup, Q-P6-2) dan saldo kas/bank bermata uang asing (`accounts.currency_code` selain mata uang dasar, jenis
 * akun `cash`/`bank`, bukan akun kontrol). Penyesuaian satu pos = (saldo asing x kurs `closing`, dibulatkan ke minor unit
 * mata uang dasar) dikurangi nilai dasar tercatat saat ini, yang sudah memuat revaluasi aktif sebelumnya; karena itu
 * tepat sesudah diposting, `preview()` tidak menemukan penyesuaian lagi (dasar keselarasan `FxRevaluationPostedCheck`).
 * Selisih positif (didebit pada akun pos) diakui ke `unrealized_fx_gain`, negatif ke `unrealized_fx_loss`.
 *
 * Kurs penutup (U-6-28, diubah 12 Desember 2026): kurs `closing` TERBARU bertanggal pada atau sebelum akhir periode,
 * dalam batas `fx_max_age_days` (IAS 21 / PSAK 10; praktik Odoo, ERPNext, SAP), sehingga akhir periode di akhir pekan
 * atau hari libur tanpa kurs resmi tidak menahan penutupan. Tanggal kurs yang dipakai dicatat pada
 * `fx_revaluation_lines.rate_date`, pratinjau (`rateDates`, peringatan bila bukan akhir periode), dan audit log. Kurs
 * bertanggal sesudah akhir periode tidak pernah dipakai.
 *
 * Fail-closed (tidak menebak nilai): kurs yang lebih lama dari batas umur, atau tidak ada, dilaporkan sebagai mata uang
 * tanpa kurs dan menahan posting; akun kas/bank dan dokumen yang nilai
 * bersih baris aktifnya tanpa jumlah asing tidak nol (selain jurnal revaluasi sendiri, baris penyerapan pembulatan
 * pelunasan, dan pasangan baris yang saling meniadakan) dilaporkan tidak dapat direvaluasi dan dilewati (U-6-30); peran
 * `unrealized_fx_*` yang belum dipetakan, serta pembalikan revaluasi periode sebelumnya yang masih tertunda, menahan posting.
 *
 * Jurnal: satu per periode per cakupan, `is_revaluation`, `postingKey` `fx_revaluation:{periode}:{cakupan}:{urutan}`
 * (urutan karena revaluasi ulang sesudah pembalikan diizinkan, Requirement 4.8), `allowSoftClosed`. Baris akun kontrol
 * membawa pihak tetapi merujuk revaluasi itu sendiri (bukan dokumen invoice), sehingga open item dan penyerapan
 * pembulatan pelunasan tidak tersentuh; rincian per dokumen ada pada `fx_revaluation_lines`. Pembalikan otomatis pada
 * hari pertama periode berikutnya lewat `JournalReversalService`.
 */
final class FxRevaluationService {
    public const SCOPE_ALL       = 'all';
    public const ACTION_POSTED   = 'fx_revaluation_posted';
    public const ACTION_REVERSED = 'fx_revaluation_reversed';
    private const SCALE          = 4;
    private const PARTY_CHUNK    = 100;
    private const MAX_REASON     = 1000;

    public function __construct(
        private readonly FiscalPeriodService $periods,
        private readonly JournalService $journals,
        private readonly JournalReversalService $reversals,
        private readonly FxEngine $fx,
    ) {}

    /**
     * Rincian revaluasi tanpa menulis apa pun. Tidak melempar karena kurs atau peran: kekurangannya dikembalikan pada
     * hasil (`missingCurrencies`, `blockers`, `unmappedRoles`).
     */
    public function preview(FiscalPeriod $period, RateType $type = RateType::Closing): RevaluationPreview {
        $asOf                  = $period->end_date->toDateString();
        [$base, $minor]        = $this->journals->baseCurrency();
        $blockers              = [];
        $unmapped              = [];
        [$next, $nextBlockers] = $this->nextPeriod($period);
        $blockers              = [...$blockers, ...$nextBlockers];

        if ($period->isHardClosed()) {
            $blockers[] = 'period_hard_closed';
        }
        // Revaluasi yang masih berlaku harus dibalik dulu; yang jurnalnya sudah dibalik di luar halaman ini tidak dihitung (CLS-2).
        $posted = DB::table('fx_revaluations as r')->join('journals as j', 'j.id', '=', 'r.journal_id')
            ->where('r.fiscal_period_id', $period->getKey())->where('r.scope', self::SCOPE_ALL)
            ->where('r.status', FxRevaluation::STATUS_POSTED)->whereNull('j.reversed_by_journal_id');
        if ($posted->exists()) {
            $blockers[] = 'already_posted';
        }
        // Pembalikan revaluasi periode sebelumnya belum terjadi: nilai tercatat masih memuatnya, jadi revaluasi periode
        // ini akan salah begitu pembaliknya diposting (selaras dengan `RevaluationReversalPendingCheck`).
        if ($this->pendingReversals($asOf)->exists()) {
            $blockers[] = 'previous_reversal_pending';
        }
        if ($base === null) {
            return new RevaluationPreview($period, $asOf, $type->value, null, $minor, [], [], [], [...$blockers, 'no_base_currency'], [], 0, $next?->start_date->toDateString(), $next?->name);
        }

        foreach ([AccountRole::UnrealizedFxGain, AccountRole::UnrealizedFxLoss] as $role) {
            try {
                $this->resolveRole($role, $period);
            } catch (UnresolvedAccountRoleException) {
                $unmapped[] = $role->value;
            }
        }
        if ($unmapped !== []) {
            $blockers[] = 'role_unmapped';
        }

        $day   = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, $this->periods->companyTimezone());
        $end   = $this->periods->storageDayStart($asOf, 1);
        $rates = [];
        // Kurs penutup = kurs terbaru bertanggal pada atau sebelum akhir periode dalam batas `fx_max_age_days` (U-6-28,
        // 12 Desember 2026); `ExchangeRateService` tidak pernah memakai kurs bertanggal sesudah `$day`. Tanggal yang
        // benar-benar dipakai dicatat per mata uang.
        $rate = function (string $currency) use (&$rates, $day, $type, $base): ?array {
            if (! \array_key_exists($currency, $rates)) {
                $rates[$currency] = null;
                try {
                    $conversion       = $this->fx->convert('1', $currency, $base, $day, $type);
                    $rates[$currency] = ['stored' => (string) $conversion->storedRate, 'inverse' => $conversion->inverse, 'rate' => $conversion->rate, 'date' => $conversion->rateDate->toDateString()];
                } catch (NoExchangeRateException) {
                    // Tanpa kurs: dilaporkan pada `missingCurrencies`.
                }
            }

            return $rates[$currency];
        };

        $positions     = [];
        $nonRevaluable = [];
        $missing       = [];
        $skipped       = 0;
        $controlIds    = app(ControlAccountSet::class)->ids();

        [$documents, $skipped] = $this->documentPositions($asOf, $end, $base, $controlIds);
        foreach ($documents as $document) {
            $currency = $document['currency'];
            if ($document['missing_foreign'] > 0 || $document['account_id'] === null || $document['sign_mismatch']) {
                $nonRevaluable[] = [
                    'kind'          => $document['kind'], 'account_id' => $document['account_id'], 'reason' => $document['account_id'] === null ? 'no_control_line' : ($document['sign_mismatch'] ? 'sign_mismatch' : 'lines_without_foreign'),
                    'count'         => max(1, $document['missing_foreign']), 'party_type' => $document['party_type'], 'party_id' => $document['party_id'],
                    'document_type' => $document['document_type'], 'document_id' => $document['document_id'], 'document_code' => $document['code'], 'currency' => $currency,
                ];

                continue;
            }
            // Tanpa saldo asing (dokumen lunas yang masih membawa revaluasi aktif) nilainya nol pada kurs berapa pun.
            $found = BigDecimal::of($document['outstanding'])->isZero() ? $this->zeroRate($asOf) : $rate($currency);
            if ($found === null) {
                $missing[$currency] = true;

                continue;
            }

            $foreign = BigDecimal::of($document['outstanding'])->multipliedBy($document['sign']);
            $target  = BigDecimal::of($this->toBase($document['outstanding'], $found, $minor))->multipliedBy($document['sign']);
            $this->addPosition($positions, [
                'key'         => "{$document['document_type']}:{$document['document_id']}", 'kind' => $document['kind'], 'account_id' => $document['account_id'],
                'party_type'  => $document['party_type'], 'party_id' => $document['party_id'], 'document_type' => $document['document_type'],
                'document_id' => $document['document_id'], 'document_code' => $document['code'], 'currency' => $currency,
            ], $foreign, BigDecimal::of($document['carrying']), $target, $found, $minor);
        }

        foreach ($this->bankAccounts($base, $controlIds) as $account) {
            $totals = $this->accountTotals($account->id, $account->currency_code, $end);
            if ($totals['lines'] === 0 || (BigDecimal::of($totals['foreign'])->isZero() && BigDecimal::of($totals['base'])->isZero() && $totals['missing_foreign'] === 0)) {
                continue;
            }
            if ($account->deleted_at !== null || $account->is_disabled) {
                $nonRevaluable[] = ['kind' => 'cash_bank', 'account_id' => $account->id, 'reason' => 'account_unavailable', 'count' => $totals['lines'], 'party_type' => null, 'party_id' => null, 'document_type' => null, 'document_id' => null, 'document_code' => null, 'currency' => $account->currency_code];

                continue;
            }
            if ($totals['missing_foreign'] > 0) {
                $nonRevaluable[] = ['kind' => 'cash_bank', 'account_id' => $account->id, 'reason' => 'lines_without_foreign', 'count' => $totals['missing_foreign'], 'party_type' => null, 'party_id' => null, 'document_type' => null, 'document_id' => null, 'document_code' => null, 'currency' => $account->currency_code];

                continue;
            }
            $found = BigDecimal::of($totals['foreign'])->isZero() ? $this->zeroRate($asOf) : $rate($account->currency_code);
            if ($found === null) {
                $missing[$account->currency_code] = true;

                continue;
            }

            $foreign = BigDecimal::of($totals['foreign']);
            $target  = BigDecimal::of($foreign->isNegative() ? '-' . $this->toBase((string) $foreign->abs(), $found, $minor) : $this->toBase((string) $foreign, $found, $minor));
            $this->addPosition($positions, [
                'key'           => "account:{$account->id}", 'kind' => 'cash_bank', 'account_id' => $account->id, 'party_type' => null, 'party_id' => null,
                'document_type' => null, 'document_id' => null, 'document_code' => null, 'currency' => $account->currency_code,
            ], $foreign, BigDecimal::of($totals['base']), $target, $found, $minor);
        }

        usort($positions, fn (array $a, array $b): int => [$a['kind'], $a['currency'], $a['key']] <=> [$b['kind'], $b['currency'], $b['key']]);
        $missingCurrencies = array_keys($missing);
        sort($missingCurrencies);
        // Dari kurs yang benar-benar diambil (memo `$rates`), bukan dari pos: pos bersasaran nol memakai `zeroRate()` yang
        // selalu bertanggal akhir periode dan tidak boleh menimpa tanggal kurs sungguhan.
        $rateDates = [];
        foreach ($rates as $currency => $found) {
            if ($found !== null) {
                $rateDates[$currency] = $found['date'];
            }
        }
        ksort($rateDates);

        return new RevaluationPreview(
            $period,
            $asOf,
            $type->value,
            $base,
            $minor,
            $positions,
            $missingCurrencies,
            $nonRevaluable,
            $blockers,
            $unmapped,
            $skipped,
            $next?->start_date->toDateString(),
            $next?->name,
            $rateDates,
            // Hanya untuk teks pesan; sumbernya sama dengan `ExchangeRateService` (setting `fx_max_age_days`).
            max(0, (int) app(SettingsService::class)->getForRead(FinanceSetting::class)->fx_max_age_days),
        );
    }

    /**
     * Posting revaluasi periode (cakupan `all`). Hanya pelaku dengan izin `post` pada `FxRevaluation` (dibaca dari
     * peran di database); id periode dan isi penyesuaian dihitung di server dari buku besar dan kurs, bukan dari input.
     * `$fingerprint` (dari `preview()`) bila diberikan harus masih sama: yang diposting adalah yang dilihat operator.
     *
     * Prasyarat: jangan dipanggil di dalam transaksi luar bila penolakan `lock_conflict` (deadlock atau lock wait timeout,
     * dicoba ulang satu kali) harus menjamin tidak ada yang tersimpan; di dalam transaksi luar galat konkurensi aslinya
     * dilempar ulang dan pemanggil bertanggung jawab membatalkan transaksinya.
     *
     * @throws AuthorizationException bila pelaku tidak berhak
     * @throws RevaluationException bila revaluasi ganda, ada penghalang, kurs kurang, atau tidak ada penyesuaian
     */
    public function post(FiscalPeriod $period, ?User $actor, ?string $fingerprint = null, string $scope = self::SCOPE_ALL): FxRevaluation {
        $this->assertActorHolds($actor);
        if ($scope !== self::SCOPE_ALL) {
            throw RevaluationException::because('scope_unsupported');
        }

        // Pemetaan `lock_conflict` hanya benar bila `post()` memiliki transaksinya sendiri: di dalam transaksi luar Laravel
        // tidak me-rollback savepoint saat deadlock, jadi data setengah tertulis bisa ikut tersimpan bila pemanggil menangkap
        // penolakan lalu commit. Karena itu di dalam transaksi luar galat aslinya dilempar ulang.
        $ownsTransaction = DB::transactionLevel() === 0;

        try {
            return $this->postUnderLock($period, $actor, $fingerprint, $scope);
        } catch (DeadlockException|QueryException $e) {
            // Deadlock atau lock wait timeout dengan posting lain yang sedang berjalan (transaksi dicoba ulang satu kali oleh
            // `DB::transaction`): penolakan bisnis yang jelas, bukan 500. Tidak ada yang tertulis (transaksi dibatalkan).
            if ($ownsTransaction && ($e instanceof DeadlockException || app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e))) {
                throw RevaluationException::because('lock_conflict');
            }

            throw $e;
        }
    }

    private function postUnderLock(FiscalPeriod $period, ?User $actor, ?string $fingerprint, string $scope): FxRevaluation {
        // Di luar transaksi dan tanpa kunci: peran dan akun yang akan dipakai. Hanya akun itu yang dikunci (bukan seluruh
        // akun kontrol dan kas/bank valas); isinya dihitung ulang di bawah kunci dan tidak boleh keluar dari himpunan ini.
        [$gain, $loss] = $this->resolveRolePair($period);
        $lockIds       = $this->accountIdsToLock($this->preview($period), (string) $gain->getKey(), (string) $loss->getKey());

        return DB::transaction(function () use ($period, $actor, $fingerprint, $scope, $gain, $loss, $lockIds): FxRevaluation {
            // Pernyataan pertama transaksi adalah kunci akun (id menaik), lalu periode (urutan sama dengan posting biasa),
            // sehingga pembacaan sesudahnya melihat data terbaru, bukan snapshot sebelum kunci didapat. `JournalService`
            // mengunci ulang akun yang sama di dalam transaksi ini.
            $this->lockAccountIds($lockIds);
            $locked = FiscalPeriod::query()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();

            [$gainNow, $lossNow] = $this->resolveRolePair($locked);
            if ((string) $gainNow->getKey() !== (string) $gain->getKey() || (string) $lossNow->getKey() !== (string) $loss->getKey()) {
                throw RevaluationException::because('preview_changed');
            }

            $this->syncExternalReversals($locked);
            $active = DB::table('fx_revaluations')->where('fiscal_period_id', $locked->getKey())->where('scope', $scope)->where('status', FxRevaluation::STATUS_POSTED)->exists();
            if ($active) {
                throw RevaluationException::because('already_posted', ['period' => $locked->name]);
            }

            $preview = $this->preview($locked);
            foreach ($preview->blockers as $blocker) {
                throw RevaluationException::because($blocker, ['period' => $locked->name, 'roles' => implode(', ', $preview->unmappedRoles)]);
            }
            if ($preview->missingCurrencies !== []) {
                throw RevaluationException::because('missing_rates', ['currencies' => implode(', ', $preview->missingCurrencies), 'date' => $preview->asOf, 'days' => $preview->rateMaxAgeDays]);
            }
            if ($fingerprint !== null && ! hash_equals($preview->fingerprint(), $fingerprint)) {
                throw RevaluationException::because('preview_changed');
            }
            if (array_diff($this->accountIdsToLock($preview, (string) $gain->getKey(), (string) $loss->getKey()), $lockIds) !== []) {
                // Akun yang dipakai bertambah sejak akun dikunci: pratinjau harus dimuat ulang.
                throw RevaluationException::because('preview_changed');
            }
            $pending = $preview->pending();
            if ($pending === []) {
                throw RevaluationException::because('nothing_to_post');
            }

            $id          = (string) Str::ulid();
            $sequence    = DB::table('fx_revaluations')->where('fiscal_period_id', $locked->getKey())->where('scope', $scope)->count() + 1;
            $bookingDate = $this->periods->bookingDate($locked->end_date->toDateString());
            $lines       = $this->journalLines($pending, $gain, $loss, $bookingDate);

            try {
                $journal = $this->journals->post(new JournalDraft(
                    transactionDate: $bookingDate,
                    lines: $lines,
                    postingKey: "fx_revaluation:{$locked->getKey()}:{$scope}:{$sequence}",
                    description: __('finances/fxRevaluation.journal_description', ['period' => $locked->name, 'date' => $preview->asOf]),
                    sourceType: (new FxRevaluation)->getMorphClass(),
                    sourceId: $id,
                    allowSoftClosed: true,
                    isRevaluation: true,
                ));
            } catch (DuplicatePostingException) {
                // Kunci posting sudah dipakai (posting bersamaan atau sisa percobaan lain): sama dengan revaluasi ganda.
                throw RevaluationException::because('already_posted', ['period' => $locked->name]);
            }

            $revaluation = FxRevaluation::forceCreate([
                'id'               => $id,
                'fiscal_period_id' => $locked->getKey(),
                'as_of_date'       => $preview->asOf,
                'rate_type'        => $preview->rateType,
                'scope'            => $scope,
                'status'           => FxRevaluation::STATUS_POSTED,
                'journal_id'       => $journal->getKey(),
                'reverse_on'       => $preview->reverseOn,
                'total_gain'       => $preview->totalGain(),
                'total_loss'       => $preview->totalLoss(),
                'created_by_id'    => $actor?->getKey(),
            ]);
            foreach ($pending as $position) {
                FxRevaluationLine::forceCreate([
                    'fx_revaluation_id' => $id,
                    'account_id'        => $position['account_id'],
                    'party_type'        => $position['party_type'],
                    'party_id'          => $position['party_id'],
                    'document_type'     => $position['document_type'],
                    'document_id'       => $position['document_id'],
                    'currency_code'     => $position['currency'],
                    'foreign_amount'    => $position['foreign_amount'],
                    'carrying_base'     => $position['carrying_base'],
                    'target_base'       => $position['target_base'],
                    'adjustment'        => $position['adjustment'],
                    'rate'              => $position['rate'],
                    'rate_date'         => $position['rate_date'],
                ]);
            }

            event(new AuditableModelSaved($revaluation, self::ACTION_POSTED, [], [
                'fx_revaluation_id' => $id,
                'fiscal_period_id'  => $locked->getKey(),
                'journal_id'        => $journal->getKey(),
                'lines'             => \count($pending),
                'total_gain'        => $preview->totalGain(),
                'total_loss'        => $preview->totalLoss(),
                'rate_dates'        => $preview->rateDates,
                'actor_id'          => $actor?->getKey(),
            ]));

            return $revaluation->refresh();
        }, 2);
    }

    /**
     * Baris jurnal revaluasi per cabang (Finance G1b, Requirement 9.1 dan 3.4; U-G1b-8). Posisi dokumen (faktur penjualan/
     * pembelian) memakai cabang dokumennya; kas/bank dan dokumen tanpa cabang tak tentu (cabang kosong). Baris posisi tetap
     * dalam urutan posisi pratinjau (Requirement 4.1). Lawan untung/rugi belum terealisasi dipecah per kelompok cabang
     * sehingga setiap kelompok seimbang sendiri dan tiap cabang melihat selisih kursnya; baris lawan ditulis sesudah semua
     * posisi, per kelompok (tanpa cabang lebih dulu, lalu id cabang menaik), masing-masing untung lalu rugi. Satu kelompok
     * saja memberi urutan lama (posisi, untung, rugi). Jumlah total, `posting_key`, dan data `fx_revaluation_lines` tidak berubah.
     *
     * @param  list<array<string, mixed>>  $pending
     * @return list<JournalLineDraft>
     */
    private function journalLines(array $pending, Account $gain, Account $loss, CarbonImmutable $date): array {
        $subjects = [];
        foreach ($pending as $position) {
            $subjects[] = $position['document_id'] === null ? null : new BranchSubject((string) $position['document_type'], (string) $position['document_id'], null, $date);
        }
        $branches = app(SourceBranchRegistry::class);
        $branches->preload(array_values(array_filter($subjects)));

        $positionLines = [];
        /** @var array<string, array{debit: BigDecimal, credit: BigDecimal}> $groups */
        $groups = [];
        foreach ($pending as $index => $position) {
            $branchId   = $subjects[$index] === null ? null : $branches->resolve($subjects[$index])->branchId;
            $key        = $branchId ?? '';
            $adjustment = BigDecimal::of((string) $position['adjustment']);
            $label      = $position['document_code'] ?? $position['currency'];
            $groups[$key] ??= ['debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero()];

            $positionLines[] = new JournalLineDraft(
                accountId: (string) $position['account_id'],
                debit: $adjustment->isPositive() ? (string) $adjustment : 0,
                credit: $adjustment->isNegative() ? (string) $adjustment->abs() : 0,
                description: __('finances/fxRevaluation.line_description', ['currency' => $position['currency'], 'rate' => $position['rate'], 'reference' => $label]),
                partyType: $position['party_type'],
                partyId: $position['party_id'],
                branchId: $branchId,
            );
            $adjustment->isPositive()
                ? $groups[$key]['credit'] = $groups[$key]['credit']->plus($adjustment)
                : $groups[$key]['debit']  = $groups[$key]['debit']->plus($adjustment->abs());
        }
        ksort($groups, SORT_STRING);

        $lines = $positionLines;
        foreach ($groups as $key => $group) {
            $branchId = $key === '' ? null : (string) $key;
            if ($group['credit']->isPositive()) {
                $lines[] = new JournalLineDraft((string) $gain->getKey(), credit: (string) $group['credit'], description: __('finances/fxRevaluation.counter_gain'), branchId: $branchId);
            }
            if ($group['debit']->isPositive()) {
                $lines[] = new JournalLineDraft((string) $loss->getKey(), debit: (string) $group['debit'], description: __('finances/fxRevaluation.counter_loss'), branchId: $branchId);
            }
        }

        return $lines;
    }

    /**
     * Pembalikan manual (izin `post`): tanggal pembalik tetap `reverse_on` (hari pertama periode berikutnya), periode
     * tujuan boleh `open` atau `soft_closed` (keputusan operator, bukan job); `hard_closed` ditolak.
     *
     * @throws AuthorizationException
     * @throws RevaluationException
     */
    public function reverse(FxRevaluation $revaluation, ?User $actor, ?string $reason = null): FxRevaluation {
        $this->assertActorHolds($actor);
        $reason = $reason === null ? null : trim($reason);
        if ($reason === null || $reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            throw RevaluationException::because('reason_invalid', ['max' => self::MAX_REASON]);
        }

        $result = $this->reverseRow((string) $revaluation->getKey(), manual: true, actor: $actor, reason: $reason);

        return $result ?? throw RevaluationException::because('not_reversible');
    }

    /**
     * Membalik revaluasi yang `reverse_on`-nya sudah tiba (hari perusahaan `$today`), dipanggil perintah terjadwal.
     * Periode tujuan harus `open`; bila tidak, revaluasi dibiarkan (muncul pada `RevaluationReversalPendingCheck`) dan
     * dilewati. Kegagalan satu revaluasi tidak menghentikan yang lain.
     *
     * @return int jumlah revaluasi yang dibalik
     */
    public function autoReverseDue(CarbonInterface $today): int {
        $day = $this->periods->businessDay($today);
        $ids = DB::table('fx_revaluations')
            ->where('status', FxRevaluation::STATUS_POSTED)
            ->whereNotNull('reverse_on')
            ->whereDate('reverse_on', '<=', $day)
            ->orderBy('reverse_on')
            ->orderBy('id')
            ->pluck('id');

        $count = 0;
        foreach ($ids as $id) {
            try {
                if ($this->reverseRow((string) $id, manual: false, actor: null, reason: null) !== null) {
                    $count++;
                }
            } catch (Throwable $e) {
                Log::warning('fx_revaluation.auto_reverse_failed', ['fx_revaluation_id' => $id, 'exception' => $e::class]);
            }
        }

        return $count;
    }

    /**
     * Revaluasi yang `reverse_on`-nya sudah tiba tetapi belum dibalik (untuk laporan perintah).
     */
    public function dueCount(CarbonInterface $today): int {
        return DB::table('fx_revaluations')
            ->where('status', FxRevaluation::STATUS_POSTED)
            ->whereNotNull('reverse_on')
            ->whereDate('reverse_on', '<=', $this->periods->businessDay($today))
            ->count();
    }

    /**
     * Isi pembalikan satu revaluasi. Null = tidak ada yang dibalik (sudah dibalik, atau periode tujuan belum terbuka
     * pada mode otomatis).
     *
     * @throws RevaluationException pada mode manual bila periode tujuan tidak ada atau hard close
     */
    private function reverseRow(string $id, bool $manual, ?User $actor, ?string $reason): ?FxRevaluation {
        return DB::transaction(function () use ($id, $manual, $actor, $reason): ?FxRevaluation {
            $row = FxRevaluation::query()->withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $journal = Journal::query()->withoutGlobalScopes()->whereKey($row->journal_id)->firstOrFail();

            if ($row->status !== FxRevaluation::STATUS_POSTED) {
                return null;
            }
            if ($journal->reversed_by_journal_id !== null) {
                // Dibalik lewat halaman Jurnal: samakan statusnya (tanpa jurnal baru).
                $this->markReversed($row, (string) $journal->reversed_by_journal_id);

                return $row->refresh();
            }

            $reverseOn = $row->reverse_on?->toDateString();
            if ($reverseOn === null) {
                throw RevaluationException::because('not_reversible');
            }
            $target = $this->periods->resolve($this->periods->bookingDate($reverseOn));
            if ($target === null || $target->isHardClosed() || (! $manual && ! $target->isOpen())) {
                if ($manual) {
                    throw RevaluationException::because($target === null ? 'reverse_period_missing' : 'reverse_period_closed', ['date' => $reverseOn]);
                }

                return null;
            }

            $reversal = $this->reversals->reverse($journal, $this->periods->bookingDate($reverseOn), $reason ?? __('finances/fxRevaluation.auto_reverse_reason'), allowSoftClosed: true);
            $this->markReversed($row, (string) $reversal->getKey());

            event(new AuditableModelSaved($row, self::ACTION_REVERSED, ['status' => FxRevaluation::STATUS_POSTED], [
                'status'              => FxRevaluation::STATUS_REVERSED,
                'reversal_journal_id' => $reversal->getKey(),
                'manual'              => $manual,
                'actor_id'            => $actor?->getKey(),
                'reason'              => $reason,
            ]));

            return $row->refresh();
        });
    }

    private function markReversed(FxRevaluation $row, string $reversalJournalId): void {
        DB::table('fx_revaluations')->where('id', $row->getKey())->update([
            'status'              => FxRevaluation::STATUS_REVERSED,
            'reversal_journal_id' => $reversalJournalId,
            'updated_at'          => now(),
        ]);
    }

    /** Menyamakan status revaluasi periode yang jurnalnya sudah dibalik lewat halaman Jurnal. */
    private function syncExternalReversals(FiscalPeriod $period): void {
        $rows = DB::table('fx_revaluations as r')
            ->join('journals as j', 'j.id', '=', 'r.journal_id')
            ->where('r.fiscal_period_id', $period->getKey())
            ->where('r.status', FxRevaluation::STATUS_POSTED)
            ->whereNotNull('j.reversed_by_journal_id')
            ->get(['r.id', 'j.reversed_by_journal_id']);
        foreach ($rows as $row) {
            DB::table('fx_revaluations')->where('id', $row->id)->update(['status' => FxRevaluation::STATUS_REVERSED, 'reversal_journal_id' => $row->reversed_by_journal_id, 'updated_at' => now()]);
        }
    }

    /**
     * Periode berikutnya (tanggal mulai tepat sesudah periode ini) dan penghalangnya: harus ada dan `open` supaya
     * pembalikan otomatis dapat diposting (Requirement 4.7), apa pun setting penegakan.
     *
     * @return array{0: FiscalPeriod|null, 1: list<string>}
     */
    private function nextPeriod(FiscalPeriod $period): array {
        $next = FiscalPeriod::query()
            ->whereDate('start_date', '>', $period->end_date->toDateString())
            ->orderBy('start_date')
            ->first();

        if ($next === null || $next->start_date->toDateString() !== $period->end_date->copy()->addDay()->toDateString()) {
            return [null, ['next_period_missing']];
        }

        return [$next, $next->isOpen() ? [] : ['next_period_not_open']];
    }

    /**
     * Pelaku boleh memposting dan membalik revaluasi (U-6-33, disetujui pemilik produk 7 Desember 2026): memegang izin
     * `post` pada `FxRevaluation` (dibaca dari peran di database, bukan hanya-pembuat) dan tidak berbatas cabang.
     * Jurnal revaluasi bersifat lintas cabang, jadi pengguna berbatas cabang hanya melihat ringkasan. Batas cabang dibaca
     * untuk `$actor` sendiri (`FinanceBranchAccess::allowedBranchIdsFor()`): pelaku yang sedang login memakai pilihan
     * cabang sesinya, pelaku lain (job atau perintah dengan pelaku tertentu) dinilai dari cabang bawaannya.
     */
    public function mayPost(?User $actor): bool {
        return $actor !== null
            && $this->periods->userHolds($actor, 'post', FxRevaluation::class)
            && app(FinanceBranchAccess::class)->allowedBranchIdsFor($actor) === null;
    }

    private function assertActorHolds(?User $actor): void {
        if ($actor === null || ! $this->periods->userHolds($actor, 'post', FxRevaluation::class)) {
            throw new AuthorizationException(__('finances/fxRevaluation.errors.permission_required'));
        }
        if (app(FinanceBranchAccess::class)->allowedBranchIdsFor($actor) !== null) {
            throw new AuthorizationException(__('finances/fxRevaluation.errors.branch_limited'));
        }
    }

    /**
     * @throws UnresolvedAccountRoleException
     */
    private function resolveRole(AccountRole $role, FiscalPeriod $period): Account {
        return app(AccountRoleResolver::class)->resolveClosingRole($role, $this->periods->bookingDate($period->end_date->toDateString()));
    }

    /**
     * Akun untung dan rugi belum terealisasi; peran yang belum dipetakan menjadi penghalang `role_unmapped`, bukan galat
     * tak tertangani.
     *
     * @return array{0: Account, 1: Account}
     *
     * @throws RevaluationException
     */
    private function resolveRolePair(FiscalPeriod $period): array {
        $accounts = [];
        $unmapped = [];
        foreach ([AccountRole::UnrealizedFxGain, AccountRole::UnrealizedFxLoss] as $role) {
            try {
                $accounts[] = $this->resolveRole($role, $period);
            } catch (UnresolvedAccountRoleException) {
                $unmapped[] = $role->value;
            }
        }
        if ($unmapped !== []) {
            throw RevaluationException::because('role_unmapped', ['period' => $period->name, 'roles' => implode(', ', $unmapped)]);
        }

        return [$accounts[0], $accounts[1]];
    }

    /**
     * Akun yang dipakai jurnal revaluasi: akun pos yang disesuaikan ditambah akun untung dan rugi, id menaik. Hanya ini
     * yang dikunci saat posting.
     *
     * @return list<string>
     */
    private function accountIdsToLock(RevaluationPreview $preview, string ...$extra): array {
        $ids = [...$extra];
        foreach ($preview->pending() as $position) {
            $ids[] = (string) $position['account_id'];
        }
        $ids = array_values(array_unique(array_map('strval', $ids)));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @param  list<string>  $ids  id menaik
     */
    private function lockAccountIds(array $ids): void {
        foreach (array_chunk($ids, InListLimit::PRIMARY_KEY) as $batch) {
            DB::table('accounts')->whereIn('id', $batch)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * Revaluasi `posted` yang jadwal pembaliknya (`reverse_on`) sudah tiba pada `$endDate` tetapi jurnalnya belum dibalik
     * (pembalikan lewat halaman Jurnal tidak dihitung). Dipakai penghalang `previous_reversal_pending` pada `preview()`
     * dan `RevaluationReversalPendingCheck`, supaya keduanya selalu sepakat.
     */
    public function pendingReversals(string $endDate): Builder {
        return DB::table('fx_revaluations as r')
            ->join('journals as j', 'j.id', '=', 'r.journal_id')
            ->where('r.status', FxRevaluation::STATUS_POSTED)
            ->whereNull('j.reversed_by_journal_id')
            ->whereNotNull('r.reverse_on')
            ->whereDate('r.reverse_on', '<=', $endDate);
    }

    /**
     * Akun kas/bank bermata uang asing: `currency_code` selain mata uang dasar, jenis `cash`/`bank`, bukan grup, bukan
     * akun kontrol (tidak dinilai dua kali). Akun terhapus atau nonaktif ikut (dilaporkan tidak dapat direvaluasi bila
     * bersaldo).
     *
     * @param  list<string>  $controlIds
     * @return Collection<int, object>
     */
    private function bankAccounts(string $base, array $controlIds): Collection {
        return DB::table('accounts')
            ->whereNotNull('currency_code')
            ->where('currency_code', '!=', $base)
            ->where('is_group', false)
            ->whereIn('account_type', ['cash', 'bank'])
            ->when($controlIds !== [], fn ($query) => $query->whereNotIn('id', $controlIds))
            ->orderBy('id')
            ->get(['id', 'currency_code', 'is_disabled', 'deleted_at']);
    }

    /**
     * Jumlah satu akun kas/bank sampai `$end` (eksklusif): saldo dasar seluruh baris aktif (termasuk revaluasi aktif),
     * saldo asing baris berjumlah asing pada mata uang akun, dan baris yang tidak membawa jumlah asing (selain milik
     * jurnal revaluasi dan pembaliknya). Baris tanpa jumlah asing dihitung menurut NILAI BERSIHNYA (U-6-30): pasangan yang
     * saling meniadakan (mis. sudah dibalik) tidak membuat akun tidak dapat direvaluasi; `missing_foreign` baru terisi
     * (jumlah barisnya) bila nilai bersih baris-baris itu tidak nol.
     *
     * @return array{lines: int, base: string, foreign: string, missing_foreign: int}
     */
    private function accountTotals(string $accountId, string $currency, string $end): array {
        $untraced = 'j.is_revaluation = ? AND (gl.foreign_currency_code IS NULL OR gl.foreign_currency_code <> ?) AND (gl.debit <> 0 OR gl.credit <> 0)';
        $row      = DB::table('general_ledgers as gl')
            ->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->whereNull('gl.deleted_at')
            ->whereIn('j.status', [JournalStatus::Posted->value, JournalStatus::Reversed->value])
            ->where('gl.account_id', $accountId)
            ->where('gl.transaction_date', '<', $end)
            // Bukan `lines`: kata itu khusus di MariaDB dan membuat kueri gagal.
            ->selectRaw(
                'COUNT(*) as line_count, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit, '
                . 'COALESCE(SUM(CASE WHEN gl.foreign_currency_code = ? THEN COALESCE(gl.foreign_debit, 0) - COALESCE(gl.foreign_credit, 0) ELSE 0 END), 0) as sum_foreign, '
                . "COALESCE(SUM(CASE WHEN {$untraced} THEN 1 ELSE 0 END), 0) as missing, "
                . "COALESCE(SUM(CASE WHEN {$untraced} THEN gl.debit - gl.credit ELSE 0 END), 0) as missing_net",
                [$currency, false, $currency, false, $currency],
            )
            ->first();

        return [
            'lines'           => (int) $row->line_count,
            'base'            => (string) $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit))->toScale(self::SCALE),
            'foreign'         => (string) $this->amount($row->sum_foreign)->toScale(self::SCALE),
            'missing_foreign' => $this->amount($row->missing_net)->isZero() ? 0 : (int) $row->missing,
        ];
    }

    /**
     * Pos piutang/utang per dokumen: open item invoice/retur bermata uang asing ditambah dokumen yang sudah lunas tetapi
     * masih membawa revaluasi aktif (penyesuaiannya perlu ditiadakan).
     *
     * @param  list<string>  $controlIds
     * @return array{0: list<array<string, mixed>>, 1: int} dokumen dan jumlah uang muka valas yang dilewati
     */
    private function documentPositions(string $asOf, string $end, string $base, array $controlIds): array {
        $ledger    = app(PartyLedgerService::class);
        $sales     = (new SalesInvoice)->getMorphClass();
        $purchase  = (new PurchaseInvoice)->getMorphClass();
        $skipped   = 0;
        $documents = [];

        foreach ([(new Customer)->getMorphClass(), (new Supplier)->getMorphClass()] as $partyType) {
            $partyIds = [];
            foreach ($ledger->partiesWithEntries($asOf, 500, $partyType) as $party) {
                $partyIds[] = $party['id'];
            }
            foreach (array_chunk($partyIds, self::PARTY_CHUNK) as $chunk) {
                foreach ($ledger->openItemsByParty($partyType, $chunk, $asOf) as $partyId => $items) {
                    foreach ($items as $item) {
                        $currency = (string) $item['currency_code'];
                        if ($currency === '' || $currency === $base) {
                            continue;
                        }
                        if (! \in_array($item['document_type'], [$sales, $purchase], true)) {
                            $skipped++;

                            continue;
                        }
                        $isSales                                                      = $item['document_type'] === $sales;
                        $isReturn                                                     = $item['kind'] === 'credit';
                        $documents["{$item['document_type']}:{$item['document_id']}"] = [
                            'kind'          => $isSales ? 'receivable' : 'payable',
                            'party_type'    => $partyType,
                            'party_id'      => (string) $partyId,
                            'document_type' => $item['document_type'],
                            'document_id'   => $item['document_id'],
                            'code'          => $item['code'],
                            'currency'      => $currency,
                            'sign'          => $isSales !== $isReturn ? 1 : -1,
                            'outstanding'   => $item['outstanding'],
                            'base'          => $item['outstanding_base'],
                            'revaluation'   => '0',
                            'account_id'    => null,
                        ];
                    }
                }
            }
        }

        foreach ($this->activeRevaluationLines($end) as $row) {
            $key = "{$row->document_type}:{$row->document_id}";
            if (! isset($documents[$key])) {
                $isSales           = $row->document_type === $sales;
                [$code, $isReturn] = $this->documentMeta($row->document_type, (string) $row->document_id);
                $documents[$key]   = [
                    'kind'          => $isSales ? 'receivable' : 'payable', 'party_type' => $row->party_type, 'party_id' => (string) $row->party_id,
                    'document_type' => $row->document_type, 'document_id' => (string) $row->document_id, 'code' => $code,
                    'currency'      => $row->currency_code, 'sign' => $isSales !== $isReturn ? 1 : -1, 'outstanding' => '0', 'base' => '0', 'revaluation' => '0', 'account_id' => $row->account_id,
                ];
            }
            $documents[$key]['revaluation'] = (string) BigDecimal::of($documents[$key]['revaluation'])->plus($this->amount($row->total));
        }

        $this->attachControlLines($documents, $controlIds, $end);
        foreach ($documents as &$document) {
            $document['carrying']      = (string) BigDecimal::of($document['base'])->plus($document['revaluation'])->toScale(self::SCALE);
            $outstandingBase           = BigDecimal::of($document['base']);
            $document['sign_mismatch'] = ! BigDecimal::of($document['outstanding'])->isZero() && ! $outstandingBase->isZero() && $outstandingBase->getSign() !== $document['sign'];
        }
        unset($document);

        $documents = array_filter($documents, fn (array $document): bool => ! BigDecimal::of($document['outstanding'])->isZero() || ! BigDecimal::of($document['carrying'])->isZero());

        return [array_values($documents), $skipped];
    }

    /**
     * Jumlah penyesuaian revaluasi yang masih aktif pada `$end` (eksklusif) per dokumen: revaluasi yang jurnalnya sudah
     * berlaku dan pembaliknya belum berlaku (jurnal yang dibalik dibaca dari `journals.reversed_by_journal_id`, jadi
     * pembalikan lewat halaman Jurnal ikut).
     *
     * @return Collection<int, object>
     */
    private function activeRevaluationLines(string $end): Collection {
        return DB::table('fx_revaluation_lines as l')
            ->join('fx_revaluations as r', 'r.id', '=', 'l.fx_revaluation_id')
            ->join('journals as j', 'j.id', '=', 'r.journal_id')
            ->leftJoin('journals as rj', 'rj.id', '=', 'j.reversed_by_journal_id')
            ->whereNotNull('l.document_id')
            ->whereIn('j.status', [JournalStatus::Posted->value, JournalStatus::Reversed->value])
            ->where('j.transaction_date', '<', $end)
            ->where(fn ($query) => $query->whereNull('rj.id')->orWhere('rj.transaction_date', '>=', $end))
            ->groupBy('l.document_type', 'l.document_id', 'l.party_type', 'l.party_id', 'l.account_id', 'l.currency_code')
            ->selectRaw('l.document_type, l.document_id, l.party_type, l.party_id, l.account_id, l.currency_code, COALESCE(SUM(l.adjustment), 0) as total')
            ->get();
    }

    /**
     * Akun kontrol utama dan jumlah baris tanpa jumlah asing tiap dokumen, dari baris aktif yang merujuk dokumen itu pada
     * akun kontrol (bukan baris revaluasi). Menurut nilai bersih (U-6-30): baris penyerapan pembulatan pelunasan
     * (Requirement 7.9 Fase 4, jurnal `settlement` dan pembaliknya) tidak dihitung, dan pasangan baris yang saling
     * meniadakan tidak membuat dokumen tidak dapat direvaluasi; jumlah barisnya baru dilaporkan bila nilai bersih baris
     * tanpa jumlah asing pada satu akun tidak nol. Hanya baris bertanggal sebelum `$end` (eksklusif) yang dibaca, sama
     * dengan nilai tercatat dokumen dan `accountTotals()`: pasangan yang saling meniadakan baru pada periode berikutnya tetap
     * dihitung tidak nol, dan baris yang baru bertanggal sesudahnya tidak mempengaruhi periode ini.
     *
     * Pengecualian baris pembulatan dikenali dari akhiran `posting_key` `:settlement` (dan `:settlement:reversal`), dengan
     * asumsi `PaymentSettlementRule` hanya membuat baris akun kontrol tanpa kolom asing untuk penyerapan pembulatan (baris
     * per alokasi selalu membawa `foreign`); ubah keduanya bersama.
     *
     * @param  array<string, array<string, mixed>>  $documents
     * @param  list<string>  $controlIds
     */
    private function attachControlLines(array &$documents, array $controlIds, string $end): void {
        $byType = [];
        foreach ($documents as $key => $document) {
            $documents[$key]['missing_foreign']   = 0;
            $byType[$document['document_type']][] = $document['document_id'];
        }
        if ($controlIds === []) {
            return;
        }

        $settlement = ['%:' . PaymentSettlementRule::PURPOSE, '%:' . PaymentSettlementRule::PURPOSE . ':' . JournalReversalService::REVERSAL_PURPOSE];
        $untraced   = 'gl.foreign_currency_code IS NULL AND (j.posting_key IS NULL OR (j.posting_key NOT LIKE ? AND j.posting_key NOT LIKE ?))';
        $best       = [];
        foreach ($byType as $type => $ids) {
            foreach (array_chunk($ids, InListLimit::OTHER) as $batch) {
                $rows = DB::table('general_ledgers as gl')
                    ->join('journals as j', 'j.id', '=', 'gl.journal_id')
                    ->whereNull('gl.deleted_at')
                    ->whereIn('j.status', [JournalStatus::Posted->value, JournalStatus::Reversed->value])
                    ->where('j.is_revaluation', false)
                    ->where('gl.transaction_date', '<', $end)
                    ->where('gl.referenceable_type', $type)
                    ->whereIn('gl.referenceable_id', $batch)
                    ->whereIn('gl.account_id', $controlIds)
                    ->groupBy('gl.referenceable_id', 'gl.account_id')
                    ->selectRaw(
                        'gl.referenceable_id, gl.account_id, COALESCE(SUM(gl.debit), 0) as sum_debit, COALESCE(SUM(gl.credit), 0) as sum_credit, '
                        . "COALESCE(SUM(CASE WHEN {$untraced} THEN 1 ELSE 0 END), 0) as missing, "
                        . "COALESCE(SUM(CASE WHEN {$untraced} THEN gl.debit - gl.credit ELSE 0 END), 0) as missing_net",
                        [...$settlement, ...$settlement],
                    )
                    ->get();

                foreach ($rows as $row) {
                    $key = "{$type}:{$row->referenceable_id}";
                    if (! isset($documents[$key])) {
                        continue;
                    }
                    $documents[$key]['missing_foreign'] += $this->amount($row->missing_net)->isZero() ? 0 : (int) $row->missing;
                    $size = $this->amount($row->sum_debit)->minus($this->amount($row->sum_credit))->abs();
                    if (! isset($best[$key]) || $size->isGreaterThan($best[$key]) || ($size->isEqualTo($best[$key]) && (string) $row->account_id < $documents[$key]['account_id'])) {
                        $best[$key]                    = $size;
                        $documents[$key]['account_id'] = (string) $row->account_id;
                    }
                }
            }
        }
    }

    /**
     * Kode dan status retur dokumen (tanda pos mengikuti jenis dokumen dan retur, sama dengan open item).
     *
     * @return array{0: string|null, 1: bool}
     */
    private function documentMeta(string $type, string $id): array {
        $table = $type === (new SalesInvoice)->getMorphClass() ? (new SalesInvoice)->getTable() : (new PurchaseInvoice)->getTable();
        $row   = DB::table($table)->where('id', $id)->first(['code', 'return_against_id']);

        return [$row?->code, $row !== null && $row->return_against_id !== null];
    }

    /**
     * @param  list<array<string, string|null>>  $positions
     * @param  array<string, string|null>  $identity
     * @param  array{stored: string, inverse: bool, rate: string, date: string}  $rate
     */
    private function addPosition(array &$positions, array $identity, BigDecimal $foreign, BigDecimal $carrying, BigDecimal $target, array $rate, int $minor): void {
        $adjustment  = $target->minus($carrying)->toScale($minor, RoundingMode::HALF_UP);
        $positions[] = [
            ...$identity,
            'foreign_amount' => (string) $foreign->toScale(self::SCALE),
            'carrying_base'  => (string) $carrying->toScale(self::SCALE),
            'target_base'    => (string) $target->toScale(self::SCALE),
            'adjustment'     => (string) $adjustment->toScale(self::SCALE),
            'rate'           => $rate['rate'],
            'rate_date'      => $rate['date'],
        ];
    }

    /**
     * "Kurs" pengganti untuk pos tanpa saldo asing: nilai sasarannya nol, jadi tidak membutuhkan kurs `closing`.
     *
     * @return array{stored: string, inverse: bool, rate: string, date: string}
     */
    private function zeroRate(string $asOf): array {
        return ['stored' => '0', 'inverse' => false, 'rate' => '0', 'date' => $asOf];
    }

    /**
     * @param  array{stored: string, inverse: bool}  $rate
     */
    private function toBase(string $amount, array $rate, int $minor): string {
        return $rate['inverse']
            ? Decimal::divide($amount, $rate['stored'], $minor)
            : Decimal::roundHalfUp(Decimal::multiply($amount, $rate['stored']), $minor);
    }

    private function amount(float|int|string|null $value): BigDecimal {
        return BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($value ?? 0), self::SCALE));
    }
}
