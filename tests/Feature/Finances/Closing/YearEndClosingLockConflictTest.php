<?php

namespace Tests\Feature\Finances\Closing;

use App\Events\Core\AuditableModelSaved;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\YearEndClosing;
use App\Services\Finances\Closing\Exceptions\YearClosingException;
use App\Services\Finances\Closing\YearEndClosingService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 8 (putaran perbaikan review): deadlock atau lock wait timeout saat `YearEndClosingService::close()`
 * dan `reopen()` dicoba ulang satu kali oleh `DB::transaction` dan, bila tetap gagal, menjadi penolakan `lock_conflict`
 * tanpa data yang tersimpan. Berbeda dari `YearEndClosingServiceTest`, kelas ini TIDAK memakai transaksi pembungkus
 * `RefreshDatabase` (`beginDatabaseTransaction()` dikosongkan; basis data dimigrasi ulang sesudah tiap tes), supaya layanan
 * memiliki transaksinya sendiri (level 0 saat dipanggil): hanya dengan begitu retry dan rollback sungguhan terjadi.
 * Deadlock disimulasikan dengan listener event audit yang dipicu di akhir transaksi layanan. Tes konkurensi MySQL yang
 * sebenarnya (dua koneksi) tidak mungkin di suite ini: itu batas yang dicatat di `design.md`.
 */
class YearEndClosingLockConflictTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private YearEndClosingService $service;
    private Account $cash;
    private Account $revenue;
    private Account $retained;

    /**
     * Sengaja tanpa transaksi pembungkus: data benar-benar di-commit, jadi layanan berada di level transaksi 0.
     */
    public function beginDatabaseTransaction(): void {}

    protected function tearDown(): void {
        parent::tearDown();

        // Basis data tes ini kotor (tanpa rollback): paksa tes berikutnya di proses yang sama memigrasi basis data baru.
        RefreshDatabaseState::$migrated            = false;
        RefreshDatabaseState::$inMemoryConnections = [];
    }

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, PostingProfile::class, YearEndClosing::class]);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));

        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4000', 'Pendapatan', 'income', 'credit');
        $this->retained = $this->makeAccount('3100', 'Laba Ditahan', 'equity', 'credit');
        $this->enableEnginePosting(['retained_earnings' => $this->retained]);

        $periods = app(FiscalPeriodService::class);
        $periods->generateYear(2026);
        $this->switchPeriodEnforcement(true);
        $this->grantModelPermissions($this->user, YearEndClosing::class, ['select', 'read', 'close', 'reopen']);
        $this->service = app(YearEndClosingService::class);

        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-03-15 12:00:00', 'UTC'),
            [new JournalLineDraft($this->cash->id, debit: '1000'), new JournalLineDraft($this->revenue->id, credit: '1000')],
        ));
        $this->setCloseSequential(false);
        foreach ($this->year()->periods as $period) {
            $this->softClosePeriodForTest($period);
        }
        $this->setCloseSequential(true);
        $this->givePassingCheckRun($this->lastPeriod());
    }

    private function year(): FiscalYear {
        return FiscalYear::query()->where('name', '2026')->firstOrFail();
    }

    private function lastPeriod(): FiscalPeriod {
        return $this->year()->periods()->reorder('end_date', 'desc')->firstOrFail();
    }

    private function failWithDeadlock(string $action): void {
        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event) use ($action): void {
            if ($event->action === $action) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });
    }

    public function test_a_single_deadlock_while_closing_is_retried_once_and_the_closing_succeeds(): void {
        $this->assertSame(0, DB::transactionLevel(), 'Prasyarat: tanpa transaksi pembungkus.');
        $calls = 0;
        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event) use (&$calls): void {
            if ($event->action === YearEndClosingService::ACTION_CLOSED && ++$calls === 1) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $journal = $this->service->close($this->year(), $this->user);

        $this->assertSame(2, $calls, 'Percobaan pertama gagal, percobaan kedua dijalankan.');
        $this->assertSame(1, Journal::query()->where('is_closing', true)->count(), 'Jurnal percobaan pertama dibatalkan, bukan ganda.');
        $this->assertSame($journal->id, $this->year()->closing_journal_id);
        $this->assertSame(FiscalYear::STATUS_CLOSED, $this->year()->status);
    }

    public function test_a_persistent_deadlock_while_closing_becomes_lock_conflict_and_nothing_is_saved(): void {
        $this->failWithDeadlock(YearEndClosingService::ACTION_CLOSED);

        try {
            $this->service->close($this->year(), $this->user);
            $this->fail('Harus ditolak.');
        } catch (YearClosingException $e) {
            $this->assertSame('lock_conflict', $e->reason);
        }

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_OPEN, null], [$year->status, $year->closing_journal_id]);
        $this->assertSame(0, Journal::query()->where('is_closing', true)->count(), 'Rollback penuh: tidak ada jurnal penutup tersisa.');
        $this->assertSame(['soft_closed'], $year->periods->pluck('status')->unique()->values()->all());
    }

    public function test_a_persistent_deadlock_while_reopening_becomes_lock_conflict_and_the_year_stays_closed(): void {
        $journal = $this->service->close($this->year(), $this->user);
        $this->travelTo(now()->addMinute());
        $this->failWithDeadlock(YearEndClosingService::ACTION_REOPENED);

        try {
            $this->service->reopen($this->year(), $this->user, 'koreksi');
            $this->fail('Harus ditolak.');
        } catch (YearClosingException $e) {
            $this->assertSame('lock_conflict', $e->reason);
        }

        $year = $this->year();
        $this->assertSame([FiscalYear::STATUS_CLOSED, $journal->id], [$year->status, $year->closing_journal_id]);
        $this->assertSame('posted', $journal->fresh()->status);
        $this->assertSame('hard_closed', $this->lastPeriod()->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());
    }
}
