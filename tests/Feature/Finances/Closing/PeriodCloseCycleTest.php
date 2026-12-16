<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\RateType;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Models\User\User;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 7.1 (bagian kode): siklus penuh tutup bulan dengan pemeriksaan sungguhan (bukan putaran palsu).
 *
 * Urutan benar: kurs closing -> revaluasi -> pemeriksaan -> soft close -> (jurnal baru pada masa soft close membuat
 * putaran kedaluwarsa) -> pemeriksaan ulang -> hard close -> buka kembali (alasan) -> tutup lagi. Revaluasi diposting
 * SEBELUM pemeriksaan karena jurnalnya sendiri memperbarui buku besar periode itu dan membuat putaran yang lebih lama
 * kedaluwarsa (Requirement 2.7; `FiscalPeriodService::hasLedgerActivitySince()` tidak membedakan jurnal revaluasi).
 */
class PeriodCloseCycleTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FxRevaluationService $revaluations;
    private PeriodCloseService $closing;
    private FiscalPeriodService $periods;
    private Account $usdBank;
    private Account $equity;
    private User $holder;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $gain          = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $loss          = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $this->usdBank = $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $this->usdBank->forceFill(['currency_code' => 'USD'])->save();
        $this->equity = $this->makeAccount('3000', 'Modal', 'equity', 'credit');

        $profile = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $gain, 'unrealized_fx_loss' => $loss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }

        $this->periods = app(FiscalPeriodService::class);
        $this->periods->generateYear(2026);
        $this->revaluations = app(FxRevaluationService::class);
        $this->closing      = app(PeriodCloseService::class);

        $this->grantModelPermissions($this->user, FxRevaluation::class, ['select', 'read', 'post']);
        $this->holder = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->holder, ['close_period', 'hard_close_period', 'reopen_period', 'post_in_soft_closed']);

        $this->switchPeriodEnforcement();
        $this->setCloseSequential(true);
    }

    private function january(): FiscalPeriod {
        return FiscalPeriod::query()->where('name', '2026-01')->firstOrFail();
    }

    /** Saldo bank USD 1.000 @15.500 pada Januari, kurs closing 15.700: revaluasi +200.000. */
    private function bookForeignBalanceAndClosingRate(): void {
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-01-05 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($this->usdBank->id, debit: '15500000', foreign: new ForeignAmount('USD', '1000', '15500')),
                new JournalLineDraft($this->equity->id, credit: '15500000'),
            ],
        ));
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
    }

    /** Jurnal biasa tanpa valas (tidak mengubah kelengkapan revaluasi) oleh pengguna yang sedang login. */
    private function postPlainJournal(string $date, string $amount): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date . ' 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($this->cash->id, debit: $amount),
                new JournalLineDraft($this->equity->id, credit: $amount),
            ],
        ));
    }

    /** @return array<string, string> status item putaran menurut kunci check */
    private function itemStatuses(PeriodCloseRun $run): array {
        return $run->items()->pluck('status', 'check_key')->all();
    }

    private function assertTrialBalanceIsBalanced(): void {
        $debit  = (string) DB::table('general_ledgers')->sum('debit');
        $credit = (string) DB::table('general_ledgers')->sum('credit');
        $this->assertSame(0, bccomp(number_format((float) $debit, 2, '.', ''), number_format((float) $credit, 2, '.', ''), 2), "Neraca saldo tidak seimbang: debit {$debit}, kredit {$credit}.");
    }

    private function assertStatus(string $status): void {
        $this->assertSame($status, $this->january()->status);
    }

    private function gateProblem(bool $forSoftClose): ?string {
        return $this->periods->closeGate($this->january(), $forSoftClose)['problem'];
    }

    public function test_the_full_month_end_cycle_in_the_correct_order(): void {
        $this->bookForeignBalanceAndClosingRate();

        // 1. Revaluasi lebih dulu: jurnalnya revaluasi dan seimbang.
        $revaluation = $this->revaluations->post($this->january(), $this->user);
        $this->assertTrue($revaluation->journal->is_revaluation);
        $this->assertTrialBalanceIsBalanced();

        // 2. Pemeriksaan sesudah revaluasi: lulus (termasuk fx_revaluation_posted) dan tidak kedaluwarsa oleh jurnal revaluasinya.
        $this->travelTo(now()->addSeconds(5));
        $run = $this->closing->runChecks($this->january(), $this->holder);
        $this->assertSame(PeriodCloseRun::STATUS_PASS, $run->status, json_encode($this->itemStatuses($run)));
        $this->assertSame('pass', $this->itemStatuses($run)['fx_revaluation_posted']);
        $this->assertFalse($this->closing->isStale($run));
        $this->assertNull($this->gateProblem(forSoftClose: true));
        $this->assertNull($this->gateProblem(forSoftClose: false));

        // 3. Soft close memakai putaran itu.
        $this->periods->softClose($this->january(), $this->holder);
        $this->assertStatus(FiscalPeriod::STATUS_SOFT_CLOSED);

        // 4. Jurnal baru pada masa soft close (izin post_in_soft_closed): putaran kedaluwarsa, hard close ditolak.
        $this->travelTo(now()->addSeconds(5));
        $this->actingAs($this->holder);
        $late = $this->postPlainJournal('2026-01-20', '1000');
        $this->assertTrue($late->posted_in_soft_closed);
        $this->assertTrue($this->closing->isStale($run->fresh()));
        $this->assertSame('run_stale', $this->gateProblem(forSoftClose: false));
        try {
            $this->periods->hardClose($this->january(), $this->holder);
            $this->fail('Hard close dengan putaran kedaluwarsa harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }
        $this->assertStatus(FiscalPeriod::STATUS_SOFT_CLOSED);

        // 5. Pemeriksaan ulang, lalu hard close tercatat dengan putaran yang segar.
        $this->travelTo(now()->addSeconds(5));
        $rerun = $this->closing->runChecks($this->january(), $this->holder);
        $this->assertSame(PeriodCloseRun::STATUS_PASS, $rerun->status, json_encode($this->itemStatuses($rerun)));
        $this->assertNotSame($run->getKey(), $rerun->getKey());
        $this->periods->hardClose($this->january(), $this->holder);
        $this->assertStatus(FiscalPeriod::STATUS_HARD_CLOSED);
        $this->assertSame($rerun->getKey(), FiscalPeriodTransition::query()->where('to_status', FiscalPeriod::STATUS_HARD_CLOSED)->latest('id')->firstOrFail()->period_close_run_id);

        // Hasil terkunci selama hard close.
        try {
            $this->closing->runChecks($this->january(), $this->holder);
            $this->fail('Pemeriksaan pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('run', $e->errors());
        }

        // 6. Pembalikan otomatis di periode berikutnya: seimbang; putaran Januari kedaluwarsa karena jurnal revaluasi Januari berubah.
        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->assertSame(1, $this->revaluations->autoReverseDue(now()));
        $revaluation->refresh();
        $this->assertSame(FxRevaluation::STATUS_REVERSED, $revaluation->status);
        $this->assertTrue($revaluation->reversalJournal->is_revaluation);
        $this->assertTrialBalanceIsBalanced();
        // Membalik mengubah baris jurnal revaluasi Januari (penanda `reversed_by_journal_id`, `updated_at`), sehingga putaran
        // Januari kedaluwarsa walau pembaliknya bertanggal Februari (jurnal periode "berubah", Requirement 2.7).
        $this->assertTrue($this->closing->isStale($rerun->fresh()));

        // 7. Buka kembali: alasan wajib; hard_closed -> soft_closed -> open.
        try {
            $this->periods->reopen($this->january(), $this->holder, '  ');
            $this->fail('Alasan wajib.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $this->assertStatus(FiscalPeriod::STATUS_HARD_CLOSED);
        $this->periods->reopen($this->january(), $this->holder, 'Koreksi jurnal akhir bulan');
        $this->assertStatus(FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->periods->reopen($this->january(), $this->holder, 'Koreksi jurnal akhir bulan');
        $this->assertStatus(FiscalPeriod::STATUS_OPEN);

        // 8. Tutup lagi: pemeriksaan baru, soft close, hard close.
        $this->travelTo(now()->addSeconds(5));
        $again = $this->closing->runChecks($this->january(), $this->holder);
        $this->assertSame(PeriodCloseRun::STATUS_PASS, $again->status, json_encode($this->itemStatuses($again)));
        $this->periods->softClose($this->january(), $this->holder);
        $this->periods->hardClose($this->january(), $this->holder);
        $this->assertStatus(FiscalPeriod::STATUS_HARD_CLOSED);

        // Riwayat: tutup, jurnal telat ditolak (tidak tercatat), buka dua langkah, tutup lagi.
        $this->assertSame(
            ['open>soft_closed', 'soft_closed>hard_closed', 'hard_closed>soft_closed', 'soft_closed>open', 'open>soft_closed', 'soft_closed>hard_closed'],
            FiscalPeriodTransition::query()->where('fiscal_period_id', $this->january()->id)->orderBy('id')->get()->map(fn (FiscalPeriodTransition $t): string => $t->from_status . '>' . $t->to_status)->all(),
        );
        $this->assertTrialBalanceIsBalanced();
        // Jurnal revaluasi dan pembaliknya saling meniadakan pada akun belum terealisasi (neraca saldo akhir tetap utuh).
        $this->assertSame(0, bccomp((string) DB::table('general_ledgers')->whereIn('account_id', Account::query()->whereIn('account_number', ['4900', '5900-U'])->pluck('id'))->sum(DB::raw('debit - credit')), '0', 2));
    }

    /**
     * Urutan yang keliru (pemeriksaan sebelum revaluasi): soft close masih dapat lewat (fx_revaluation_posted boleh
     * ditunda untuk soft close), tetapi posting revaluasi sesudahnya membuat putaran kedaluwarsa, sehingga hard close
     * ditolak sampai pemeriksaan diulang. Inilah alasan revaluasi harus lebih dulu.
     */
    public function test_checking_before_revaluing_leaves_the_run_stale_for_hard_close(): void {
        $this->bookForeignBalanceAndClosingRate();

        $this->travelTo(now()->addSeconds(5));
        $early = $this->closing->runChecks($this->january(), $this->holder);
        $this->assertSame('fail', $this->itemStatuses($early)['fx_revaluation_posted']);
        $this->assertSame('run_failed', $this->gateProblem(forSoftClose: false));

        // Soft close masih lolos karena check itu boleh ditunda; revaluasi lalu diposting pada masa soft close.
        $this->periods->softClose($this->january(), $this->holder);
        $this->travelTo(now()->addSeconds(5));
        $this->actingAs($this->holder);
        $revaluation = $this->revaluations->post($this->january(), $this->user);
        $this->assertTrue($revaluation->journal->is_revaluation);
        $this->assertTrue($revaluation->journal->posted_in_soft_closed);
        $this->assertTrue($this->closing->isStale($early->fresh()), 'Jurnal revaluasi memperbarui buku besar periode: putaran lama kedaluwarsa.');

        // Pemeriksaan ulang sesudah revaluasi lulus dan hard close berjalan.
        $this->travelTo(now()->addSeconds(5));
        $late = $this->closing->runChecks($this->january(), $this->holder);
        $this->assertSame(PeriodCloseRun::STATUS_PASS, $late->status, json_encode($this->itemStatuses($late)));
        $this->periods->hardClose($this->january(), $this->holder);
        $this->assertStatus(FiscalPeriod::STATUS_HARD_CLOSED);
        $this->assertTrialBalanceIsBalanced();
    }

    /**
     * Pembalikan otomatis revaluasi Januari pada 1 Februari mengubah jurnal Januari: bila Januari baru soft close,
     * putarannya kedaluwarsa dan hard close butuh pemeriksaan ulang (perilaku yang ada, sesuai "berubah" pada Requirement 2.7).
     */
    public function test_auto_reversal_after_soft_close_makes_the_run_stale_until_it_is_rerun(): void {
        $this->bookForeignBalanceAndClosingRate();
        $this->revaluations->post($this->january(), $this->user);
        $this->travelTo(now()->addSeconds(5));
        $run = $this->closing->runChecks($this->january(), $this->holder);
        $this->assertSame(PeriodCloseRun::STATUS_PASS, $run->status, json_encode($this->itemStatuses($run)));
        $this->periods->softClose($this->january(), $this->holder);

        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->assertSame(1, $this->revaluations->autoReverseDue(now()));
        $this->assertSame('run_stale', $this->gateProblem(forSoftClose: false));

        $this->travelTo(now()->addSeconds(5));
        $this->closing->runChecks($this->january(), $this->holder);
        $this->assertNull($this->gateProblem(forSoftClose: false));
        $this->periods->hardClose($this->january(), $this->holder);
        $this->assertStatus(FiscalPeriod::STATUS_HARD_CLOSED);
        $this->assertTrialBalanceIsBalanced();
    }
}
