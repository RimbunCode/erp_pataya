<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\FormStatus;
use App\Models\Core\GlPostingStatus;
use App\Models\Core\Log;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\User\User;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 4.1, 4.4, dan 4.5: `PeriodCloseService` (kerangka putaran, normalisasi hasil, kedaluwarsa,
 * override warning) dan hubungannya dengan gerbang hard close `FiscalPeriodService`.
 */
class PeriodCloseServiceTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private PeriodCloseService $service;
    private FiscalPeriodService $periods;
    private JournalService $journals;
    private Account $cash;
    private Account $revenue;
    private User $holder;
    private User $overrider;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, GlPostingStatus::class, SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, DeliveryNote::class, PurchaseReceipt::class, StockEntry::class]);
        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->service  = app(PeriodCloseService::class);
        $this->periods  = app(FiscalPeriodService::class);
        $this->journals = app(JournalService::class);
        $this->periods->generateYear(2026);

        $this->holder = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->holder, ['close_period', 'hard_close_period', 'reopen_period', 'post_in_soft_closed']);
        $this->overrider = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->overrider, ['override_close_warning']);
    }

    private function period(string $name = '2026-01'): FiscalPeriod {
        return FiscalPeriod::query()->where('name', $name)->firstOrFail();
    }

    private function postJournal(string $date): Journal {
        return $this->journals->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->cash->id, 1000, 0, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, 0, 1000, againstAccountId: $this->cash->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    /**
     * @param  list<class-string<PeriodCloseCheck>>  $checks
     */
    private function useChecks(array $checks): void {
        config(['finance.closing.checks' => $checks]);
    }

    /** Satu invoice draf di Januari: check `pending_documents` berstatus warn. */
    private function draftInvoice(): SalesInvoice {
        $receivable = Account::query()->where('account_number', '1200')->first() ?? $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');

        return $this->makeSalesInvoice($receivable, $this->revenue, ['date' => '2026-01-15', 'status' => [FormStatus::DRAFT]]);
    }

    private function pendingPosting(): void {
        DB::table('gl_posting_statuses')->insert(['id' => (string) Str::ulid(), 'referenceable_type' => 'App\\Models\\Finances\\SalesInvoice', 'referenceable_id' => (string) Str::ulid(), 'status' => 'pending', 'retry_count' => 0, 'created_at' => '2026-01-10 08:00:00', 'updated_at' => '2026-01-10 08:00:00']);
    }

    /* ------------------------------------------------------------------ 4.1 kerangka */

    public function test_run_checks_stores_a_finished_run_with_one_item_per_registered_check(): void {
        $this->postJournal('2026-01-10');

        $run = $this->service->runChecks($this->period(), $this->holder);

        $this->assertSame('pass', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame($this->holder->id, $run->triggered_by_id);
        $this->assertFalse($run->stale);
        $this->assertSame($this->period()->id, $run->fiscal_period_id);

        $items = $run->items()->get()->keyBy('check_key');
        $this->assertSame(array_map(fn (string $class) => app($class)->key(), config('finance.closing.checks')), $this->service->orderedItems($run)->pluck('check_key')->all(), 'Urutan mengikuti konfigurasi.');
        $this->assertCount(12, $items);
        $this->assertSame(9, $items->where('severity', 'blocking')->count());
        $this->assertSame(3, $items->where('severity', 'warning')->count());
        $this->assertSame(['pass'], $items->pluck('status')->unique()->values()->all());
        $this->assertSame(0, $items->where('overridden', true)->count());
        $this->assertSame($run->id, $this->service->latestRun($this->period())->id);

        $log = Log::query()->where('loggable_type', FiscalPeriod::class)->where('loggable_id', $this->period()->id)->where('action', 'close_checks_run')->firstOrFail();
        $this->assertSame($run->id, data_get($log->data_after, 'run_id'));
    }

    public function test_run_checks_refuses_a_hard_closed_period_under_the_lock_and_stores_nothing(): void {
        // Instance pemanggil basi (masih terbuka), baris di database sudah hard close.
        $stale = $this->period();
        DB::table('fiscal_periods')->where('id', $stale->id)->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);

        try {
            $this->service->runChecks($stale, $this->holder);
            $this->fail('Periode hard close tidak boleh diperiksa.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/periodClose.errors.run_hard_closed')], $e->errors()['run']);
        }

        $this->assertSame(0, PeriodCloseRun::query()->count());
        $this->assertSame(0, Log::query()->where('action', 'close_checks_run')->count());
    }

    public function test_run_status_follows_blocking_failures_then_unresolved_warnings(): void {
        $this->draftInvoice();
        $this->assertSame('warn', $this->service->runChecks($this->period())->status, 'Hanya warning: warn.');

        $this->pendingPosting();
        $run = $this->service->runChecks($this->period());
        $this->assertSame('fail', $run->status, 'Blocking gagal menang atas warning.');
        $this->assertSame(['posting_queue'], $this->service->blockingFailures($run)->pluck('check_key')->all());
        $this->assertSame($run->id, $this->service->latestRun($this->period())->id, 'Putaran terbaru dipakai.');
    }

    public function test_blocking_failures_for_soft_close_skip_the_deferrable_checks(): void {
        $run = $this->service->runChecks($this->period('2026-03'));

        $this->assertSame('fail', $run->status);
        $this->assertSame(['previous_periods_closed'], $this->service->blockingFailures($run)->pluck('check_key')->all());
        $this->assertSame([], $this->service->blockingFailures($run, forSoftClose: true)->all(), 'Ditunda sampai hard close (Requirement 2.8).');

        $this->pendingPosting();
        $this->assertSame(['posting_queue'], $this->service->blockingFailures($this->service->runChecks($this->period('2026-03')), forSoftClose: true)->pluck('check_key')->all());
    }

    public function test_results_are_normalized_toward_the_safe_side_and_crashes_are_contained(): void {
        $this->useChecks([StubBlockingWarns::class, StubWarningFails::class, StubBlockingCrashes::class, StubWarningCrashes::class]);

        $run   = $this->service->runChecks($this->period());
        $items = $run->items()->get()->keyBy('check_key');

        $this->assertSame('fail', $items['stub_blocking_warns']->status, 'Blocking tidak boleh hanya warn.');
        $this->assertSame('warn', $items['stub_warning_fails']->status, 'Warning tidak boleh fail.');
        $this->assertSame('fail', $items['stub_blocking_crashes']->status, 'Check blocking yang galat: gagal tertutup.');
        $this->assertSame('warn', $items['stub_warning_crashes']->status);
        $this->assertSame(__('finances/periodClose.errors.check_crashed'), $items['stub_blocking_crashes']->message);
        $this->assertStringNotContainsString('rahasia', (string) json_encode($items->toArray()), 'Pesan galat tidak bocor ke hasil.');
        $this->assertSame([['route' => 'gl-posting-statuses.index']], $items['stub_blocking_warns']->details['links']);
        $this->assertSame('fail', $run->status);
    }

    public function test_misconfigured_check_lists_are_rejected(): void {
        $this->useChecks([StubBlockingWarns::class, StubBlockingWarns::class]);
        try {
            $this->service->runChecks($this->period());
            $this->fail('Kunci ganda harus ditolak.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('stub_blocking_warns', $e->getMessage());
        }
        $this->assertSame(0, PeriodCloseRun::query()->count(), 'Tidak ada putaran yang dibuat.');

        $this->useChecks([\stdClass::class]);
        $this->expectException(LogicException::class);
        $this->service->runChecks($this->period());
    }

    public function test_a_failure_while_saving_removes_the_half_finished_run(): void {
        $this->useChecks([StubUnsavableDetails::class]);

        try {
            $this->service->runChecks($this->period());
            $this->fail('Galat penyimpanan harus dilempar ulang.');
        } catch (\Throwable) {
            $this->assertSame(0, PeriodCloseRun::query()->count(), 'Putaran tanpa hasil tidak boleh tertinggal.');
            $this->assertSame(0, PeriodCloseRunItem::query()->count());
        }
    }

    public function test_run_checks_reads_the_period_from_the_database_not_from_the_caller_instance(): void {
        $stale = $this->period();
        $stale->forceFill(['start_date' => '2030-01-01', 'end_date' => '2030-01-31']);

        $run = $this->service->runChecks($stale);

        $this->assertSame($this->period()->id, $run->fiscal_period_id);
        $this->assertSame('pass', $run->status, 'Tanggal palsu pada instance diabaikan.');
    }

    /* ------------------------------------------------------------------ kedaluwarsa (Requirement 2.7) */

    public function test_a_run_goes_stale_when_a_journal_is_posted_in_the_period_afterwards(): void {
        $this->postJournal('2026-01-10');
        $this->travel(3)->seconds();
        $run = $this->service->runChecks($this->period());
        $this->assertFalse($this->service->isStale($run));

        $this->travel(5)->seconds();
        $this->postJournal('2026-02-10');
        $this->assertFalse($this->service->isStale($run), 'Jurnal periode lain tidak membuat putaran basi.');

        $journal = $this->postJournal('2026-01-20');
        $this->assertTrue($this->service->isStale($run));
        $this->assertFalse($run->fresh()->stale, 'isStale tidak menulis.');

        $this->service->refreshStale($run);
        $this->assertTrue($run->fresh()->stale);
        $this->assertNotNull($journal->id);
    }

    public function test_staleness_also_covers_unperioded_journals_dated_in_the_period_and_voided_journals(): void {
        $first = $this->postJournal('2026-01-10');
        $this->travel(3)->seconds();
        $run = $this->service->runChecks($this->period());

        $this->travel(3)->seconds();
        DB::table('journals')->where('id', $first->id)->update(['updated_at' => now()]);
        $this->assertTrue($this->service->isStale($run), 'Jurnal yang berubah (mis. di-void) sesudah putaran.');

        $this->travel(3)->seconds();
        $second = $this->service->runChecks($this->period());
        $this->assertFalse($this->service->isStale($second));
        $this->travel(5)->seconds();
        $extra = $this->postJournal('2026-01-25');
        DB::table('journals')->where('id', $extra->id)->update(['fiscal_period_id' => null, 'updated_at' => $second->started_at->subDay()]);
        $this->assertTrue($this->service->isStale($second), 'Jurnal tanpa periode yang bertanggal dalam rentang periode.');
    }

    public function test_a_new_pending_or_failed_posting_after_the_run_makes_it_stale(): void {
        $run = $this->service->runChecks($this->period());
        $this->assertFalse($this->service->isStale($run));

        $this->travel(5)->seconds();
        DB::table('gl_posting_statuses')->insert(['id' => (string) Str::ulid(), 'referenceable_type' => 'App\Models\Finances\SalesInvoice', 'referenceable_id' => (string) Str::ulid(), 'status' => 'posted', 'retry_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse($this->service->isStale($run), 'Antrean yang sudah posted tidak membuat basi.');

        foreach (['pending', 'failed'] as $status) {
            $id = (string) Str::ulid();
            DB::table('gl_posting_statuses')->insert(['id' => $id, 'referenceable_type' => 'App\Models\Finances\SalesInvoice', 'referenceable_id' => (string) Str::ulid(), 'status' => $status, 'retry_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $this->assertTrue($this->service->isStale($run), "Antrean {$status} baru sesudah putaran.");
            DB::table('gl_posting_statuses')->where('id', $id)->delete();
        }
        $this->assertFalse($this->service->isStale($run));
    }

    public function test_a_run_whose_period_cannot_be_found_is_stale(): void {
        $orphan = (new PeriodCloseRun)->forceFill(['fiscal_period_id' => (string) Str::ulid(), 'started_at' => now(), 'stale' => false]);

        $this->assertTrue($this->service->isStale($orphan), 'Gagal tertutup.');
    }

    public function test_run_checks_refuses_a_configuration_without_blocking_checks(): void {
        $this->useChecks([StubWarningFails::class]);

        try {
            $this->service->runChecks($this->period());
            $this->fail('Tanpa check blocking, putaran tidak membuktikan apa pun.');
        } catch (LogicException) {
            $this->assertSame(0, PeriodCloseRun::query()->count());
        }
    }

    /* ------------------------------------------------------------------ 4.4 override */

    public function test_a_warning_can_be_overridden_with_a_reason_by_a_holder_of_the_permission(): void {
        $this->draftInvoice();
        $run = $this->service->runChecks($this->period());
        $this->assertSame('warn', $run->status);

        $item = $this->service->overrideWarning($this->period(), $run->id, 'pending_documents', $this->overrider, '  Draf akan dihapus  ');

        $this->assertTrue($item->overridden);
        $this->assertSame('Draf akan dihapus', $item->override_reason);
        $this->assertSame($this->overrider->id, $item->overridden_by_id);
        $this->assertSame('warn', $item->status, 'Status asli item tetap tercatat.');
        $this->assertSame('pass', $run->fresh()->status, 'Semua warning sudah di-override: putaran lulus.');

        $log = Log::query()->where('action', 'close_warning_overridden')->firstOrFail();
        $this->assertSame('pending_documents', data_get($log->data_after, 'check_key'));
        $this->assertSame('Draf akan dihapus', data_get($log->data_after, 'reason'));

        // Idempoten: panggilan kedua tidak mengubah alasan dan tidak mencatat audit baru.
        $again = $this->service->overrideWarning($this->period(), $run->id, 'pending_documents', $this->overrider, 'alasan lain');
        $this->assertSame('Draf akan dihapus', $again->override_reason);
        $this->assertSame(1, Log::query()->where('action', 'close_warning_overridden')->count());
    }

    public function test_override_requires_the_permission_from_the_database_roles(): void {
        $this->draftInvoice();
        $run = $this->service->runChecks($this->period());

        $creatorOnly = User::factory()->create();
        $this->grantFiscalPeriodPermissions($creatorOnly, ['override_close_warning'], onlyCreator: true);
        $disabled = User::factory()->create();
        $this->grantFiscalPeriodPermissions($disabled, ['override_close_warning'], roleDisabled: true);
        $otherPermissions = $this->holder;

        foreach ([null, User::factory()->create(), $creatorOnly, $disabled, $otherPermissions] as $actor) {
            try {
                $this->service->overrideWarning($this->period(), $run->id, 'pending_documents', $actor, 'alasan');
                $this->fail('Override tanpa izin harus ditolak.');
            } catch (AuthorizationException) {
                $this->assertFalse((bool) $run->items()->where('check_key', 'pending_documents')->value('overridden'));
            }
        }
    }

    public function test_blocking_items_passing_items_and_bad_ids_cannot_be_overridden(): void {
        $this->draftInvoice();
        $this->pendingPosting();
        $run = $this->service->runChecks($this->period());
        $this->assertSame('fail', $run->status);

        $reject = function (string $field, string $runId, string $key, string $reason = 'alasan') use ($run): void {
            try {
                $this->service->overrideWarning($this->period(), $runId, $key, $this->overrider, $reason);
                $this->fail("Override harus ditolak ({$field}).");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
            $this->assertSame(0, $run->items()->where('overridden', true)->count());
        };

        $reject('check_key', $run->id, 'posting_queue');            // blocking gagal
        $reject('check_key', $run->id, 'unclassified_tax');         // warning yang lulus
        $reject('check_key', $run->id, 'tidak_ada');                // kunci tidak dikenal
        $reject('run', (string) Str::ulid(), 'pending_documents');  // id putaran asal-asalan
        $reject('reason', $run->id, 'pending_documents', "  \n ");
        $reject('reason', $run->id, 'pending_documents', str_repeat('x', 1001));

        // Putaran milik periode lain tidak dapat dipakai lewat periode ini.
        $other = $this->service->runChecks($this->period('2026-02'));
        $reject('run', $other->id, 'pending_documents');
    }

    public function test_only_the_latest_fresh_run_can_be_overridden(): void {
        $this->draftInvoice();
        $old = $this->service->runChecks($this->period());
        $this->travel(5)->seconds();
        $new = $this->service->runChecks($this->period());

        try {
            $this->service->overrideWarning($this->period(), $old->id, 'pending_documents', $this->overrider, 'alasan');
            $this->fail('Putaran lama tidak boleh dipakai.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('run', $e->errors());
        }

        $this->travel(5)->seconds();
        $this->postJournal('2026-01-20');
        try {
            $this->service->overrideWarning($this->period(), $new->id, 'pending_documents', $this->overrider, 'alasan');
            $this->fail('Putaran kedaluwarsa tidak boleh dipakai.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/periodClose.errors.run_outdated')], $e->errors()['run']);
        }
    }

    public function test_a_hard_closed_period_locks_its_results_against_override(): void {
        $this->draftInvoice();
        $run = $this->service->runChecks($this->period());
        $this->softClosed();
        DB::table('fiscal_periods')->where('id', $this->period()->id)->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);

        try {
            $this->service->overrideWarning($this->period(), $run->id, 'pending_documents', $this->overrider, 'alasan');
            $this->fail('Periode hard close mengunci hasil.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/periodClose.errors.period_hard_closed')], $e->errors()['run']);
            $this->assertFalse((bool) $run->items()->where('check_key', 'pending_documents')->value('overridden'));
        }
    }

    /* ------------------------------------------------------------------ gerbang hard close memakai putaran nyata */

    private function softClosed(string $name = '2026-01'): FiscalPeriod {
        $this->setCloseSequential(false);

        $period = $this->period($name);
        $this->givePassingCheckRun($period);

        return $this->periods->softClose($period, $this->holder);
    }

    public function test_hard_close_accepts_a_real_passing_run_and_records_it_on_the_transition(): void {
        $this->postJournal('2026-01-10');
        $period = $this->softClosed();
        $this->travel(3)->seconds();
        $run = $this->service->runChecks($period, $this->holder);
        $this->assertSame('pass', $run->status);

        $this->assertSame('hard_closed', $this->periods->hardClose($period->refresh(), $this->holder)->status);
        $this->assertSame($run->id, FiscalPeriodTransition::query()->where('to_status', 'hard_closed')->firstOrFail()->period_close_run_id);
    }

    public function test_hard_close_is_refused_after_a_blocking_failure_a_new_journal_or_an_inconsistent_run(): void {
        $this->postJournal('2026-01-10');
        $period = $this->softClosed();
        $this->travel(3)->seconds();

        $this->pendingPosting();
        $failed = $this->service->runChecks($period, $this->holder);
        $this->assertHardCloseRefused($period, 'hard_close_run_failed');

        DB::table('gl_posting_statuses')->delete();
        $this->travel(5)->seconds();
        $passed = $this->service->runChecks($period, $this->holder);
        $this->assertSame('pass', $passed->status);

        // Jurnal baru sesudah putaran: kedaluwarsa.
        $this->travel(5)->seconds();
        $this->journals->post(new JournalDraft(CarbonImmutable::parse('2026-01-20'), [
            new JournalLineDraft($this->cash->id, 10, 0, againstAccountId: $this->revenue->id),
            new JournalLineDraft($this->revenue->id, 0, 10, againstAccountId: $this->cash->id),
        ], branchId: $this->branch->id, allowSoftClosed: true));
        $this->assertHardCloseRefused($period, 'hard_close_run_stale');

        // Putaran segar yang statusnya menyimpang dari itemnya (blocking gagal tetapi status pass): gagal tertutup.
        $this->travel(5)->seconds();
        $inconsistent = $this->service->runChecks($period, $this->holder);
        PeriodCloseRunItem::query()->where('period_close_run_id', $inconsistent->id)->where('check_key', 'trial_balance')->update(['status' => 'fail']);
        $this->assertSame('pass', $inconsistent->fresh()->status);
        $this->assertHardCloseRefused($period, 'hard_close_run_failed');
        $this->assertNotSame($failed->id, $inconsistent->id);
    }

    public function test_hard_close_allows_unresolved_warnings_because_only_blocking_failures_hold_it(): void {
        $this->draftInvoice();
        $period = $this->softClosed();
        $this->travel(3)->seconds();
        $run = $this->service->runChecks($period, $this->holder);
        $this->assertSame('warn', $run->status);

        $this->assertSame('hard_closed', $this->periods->hardClose($period->refresh(), $this->holder)->status);
    }

    public function test_hard_close_requires_every_registered_blocking_check_to_have_a_passing_item(): void {
        $this->postJournal('2026-01-10');
        $period = $this->softClosed();
        $this->travel(3)->seconds();
        $run = $this->service->runChecks($period, $this->holder);
        $this->assertSame('pass', $run->status);

        // Item blocking hilang dari putaran (mis. putaran dari daftar check yang lebih lama): ditolak.
        PeriodCloseRunItem::query()->where('period_close_run_id', $run->id)->where('check_key', 'subledger')->delete();
        $this->assertHardCloseRefused($period, 'hard_close_run_incomplete');

        // Tanpa check blocking terdaftar sama sekali: ditolak, bukan dilewati.
        $this->travel(3)->seconds();
        $fresh = $this->service->runChecks($period, $this->holder);
        $this->assertSame('pass', $fresh->status);
        $this->useChecks([StubWarningFails::class]);
        $this->assertHardCloseRefused($period, 'hard_close_run_incomplete');
    }

    private function assertHardCloseRefused(FiscalPeriod $period, string $messageKey): void {
        try {
            $this->periods->hardClose($period->refresh(), $this->holder);
            $this->fail('Hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__("finances/fiscalPeriod.errors.{$messageKey}", ['period' => $period->name])], $e->errors()['status']);
            $this->assertSame('soft_closed', $this->period($period->name)->status);
        }
    }
}

final class StubBlockingWarns implements PeriodCloseCheck {
    public function key(): string {
        return 'stub_blocking_warns';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        return CheckResult::warn('hanya peringatan', [], [['route' => 'gl-posting-statuses.index']]);
    }
}

final class StubWarningFails implements PeriodCloseCheck {
    public function key(): string {
        return 'stub_warning_fails';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Warning;
    }

    public function run(FiscalPeriod $period): CheckResult {
        return CheckResult::fail('gagal');
    }
}

final class StubBlockingCrashes implements PeriodCloseCheck {
    public function key(): string {
        return 'stub_blocking_crashes';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        throw new \RuntimeException('detail rahasia database');
    }
}

final class StubWarningCrashes implements PeriodCloseCheck {
    public function key(): string {
        return 'stub_warning_crashes';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Warning;
    }

    public function run(FiscalPeriod $period): CheckResult {
        throw new \RuntimeException('detail rahasia database');
    }
}

final class StubUnsavableDetails implements PeriodCloseCheck {
    public function key(): string {
        return 'stub_unsavable_details';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        return CheckResult::pass('lulus', ['nilai' => NAN]);
    }
}
