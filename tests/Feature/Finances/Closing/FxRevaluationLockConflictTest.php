<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\RateType;
use App\Events\Core\AuditableModelSaved;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Services\Finances\Closing\Exceptions\RevaluationException;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 6 (putaran perbaikan ketiga): deadlock atau lock wait timeout saat `FxRevaluationService::post()`
 * dicoba ulang satu kali oleh `DB::transaction` dan, bila tetap gagal, menjadi penolakan `lock_conflict` tanpa data yang
 * tersimpan. Berbeda dari `FxRevaluationServiceTest`, kelas ini TIDAK memakai transaksi pembungkus `RefreshDatabase`
 * (`beginDatabaseTransaction()` dikosongkan; basis data dimigrasi ulang sesudah tiap tes), supaya `post()` memiliki transaksinya sendiri (level 0 saat dipanggil): hanya dengan
 * begitu retry dan rollback sungguhan terjadi. Deadlock disimulasikan dengan listener event audit yang dipicu saat
 * jurnal revaluasi diposting, sesudah penulisan jurnal di dalam transaksi.
 */
class FxRevaluationLockConflictTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FxRevaluationService $service;

    /**
     * Sengaja tanpa transaksi pembungkus: data benar-benar di-commit, jadi `post()` berada di level transaksi 0.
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

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $gain    = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $loss    = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $profile = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $gain, 'unrealized_fx_loss' => $loss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }
        app(FiscalPeriodService::class)->generateYear(2026);
        $this->service = app(FxRevaluationService::class);
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['select', 'read', 'post']);

        $this->bookedSalesInvoice(1000, '15500');
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
    }

    private function period(): FiscalPeriod {
        return FiscalPeriod::query()->where('name', '2026-01')->firstOrFail();
    }

    public function test_a_single_deadlock_is_retried_once_and_the_posting_succeeds(): void {
        $this->assertSame(0, DB::transactionLevel(), 'Prasyarat: tanpa transaksi pembungkus.');
        $calls = 0;
        Event::listen(AuditableModelSaved::class, function () use (&$calls): void {
            if (++$calls === 1) {
                throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $revaluation = $this->service->post($this->period(), $this->user);

        $this->assertGreaterThanOrEqual(2, $calls, 'Percobaan pertama gagal, percobaan kedua dijalankan.');
        $this->assertSame(1, FxRevaluation::query()->count());
        $this->assertSame(1, Journal::query()->where('is_revaluation', true)->count(), 'Jurnal percobaan pertama dibatalkan, bukan ganda.');
        $this->assertSame('200000.0000', $revaluation->total_gain);
    }

    public function test_a_persistent_deadlock_becomes_lock_conflict_and_nothing_is_saved(): void {
        Event::listen(AuditableModelSaved::class, fn () => throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction'));

        try {
            $this->service->post($this->period(), $this->user);
            $this->fail('Harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('lock_conflict', $e->reason);
        }

        $this->assertSame(0, FxRevaluation::query()->count());
        $this->assertSame(0, Journal::query()->where('is_revaluation', true)->count(), 'Rollback penuh: tidak ada jurnal revaluasi tersisa.');
    }
}
