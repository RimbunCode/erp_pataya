<?php

namespace Tests\Feature\Finances\Ledger;

use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Models\Core\Log;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Models\User\User;
use App\Notifications\PeriodReopenedNotification;
use App\Services\Core\Notification\NotifyUser;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 3 (3.1 sampai 3.3): penegakan status periode di `JournalService` lewat
 * `FiscalPeriodService::assertCanPost()` (matriks status x pengguna x izin x `allowSoftClosed`, P-1), transisi
 * `softClose`/`hardClose`/`reopen` (izin, urutan D-23, riwayat, audit, notifikasi, idempotensi dan konkurensi, atomik,
 * P-10), dan pra-pemeriksaan tanggal dokumen (D-21).
 *
 * `lockForUpdate`/`sharedLock` tidak berefek di SQLite; konkurensi diuji dengan instance model basi (stale) yang
 * dipegang dua "operator", karena service selalu membaca ulang baris di bawah kunci.
 */
class FiscalPeriodStatusTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FiscalPeriodService $service;
    private JournalService $journals;
    private Account $cash;
    private Account $revenue;
    private User $holder;
    private User $closer;
    private User $nobody;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class]);
        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->service  = app(FiscalPeriodService::class);
        $this->journals = app(JournalService::class);
        $this->service->generateYear(2026);

        // `holder` memegang semua izin penutupan; `closer` hanya menutup/membuka; `nobody` tanpa peran.
        $this->holder = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->holder, ['close_period', 'hard_close_period', 'reopen_period', 'post_in_soft_closed']);
        $this->closer = User::factory()->create();
        $this->grantFiscalPeriodPermissions($this->closer, ['close_period']);
        $this->nobody = User::factory()->create();
    }

    private function period(string $name): FiscalPeriod {
        return FiscalPeriod::query()->where('name', $name)->firstOrFail();
    }

    private function setStatus(string $name, string $status): FiscalPeriod {
        $period = $this->period($name);
        $period->forceFill(['status' => $status])->save();

        return $period->refresh();
    }

    private function draft(string $date, bool $allowSoftClosed = false, ?string $key = null): JournalDraft {
        return new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->cash->id, 1000, 0, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, 0, 1000, againstAccountId: $this->cash->id),
            ],
            postingKey: $key,
            branchId: $this->branch->id,
            allowSoftClosed: $allowSoftClosed,
        );
    }

    /**
     * Putaran pemeriksaan selesai untuk periode itu, dibuat langsung (tanpa menjalankan check). Putaran yang bukan `fail`
     * memuat item `pass` untuk setiap check blocking terdaftar, karena gerbang hard close mewajibkannya (Fase 6, Task 4).
     */
    private function finishedRun(FiscalPeriod $period, string $status = PeriodCloseRun::STATUS_PASS, ?CarbonImmutable $startedAt = null): PeriodCloseRun {
        $startedAt ??= CarbonImmutable::now()->addMinute();

        $run = PeriodCloseRun::forceCreate([
            'fiscal_period_id' => $period->id,
            'started_at'       => $startedAt,
            'finished_at'      => $startedAt->addSecond(),
            'status'           => $status,
            'triggered_by_id'  => $this->holder->id,
            'stale'            => false,
        ]);

        foreach (app(PeriodCloseService::class)->blockingKeys() as $key) {
            PeriodCloseRunItem::forceCreate([
                'period_close_run_id' => $run->id,
                'check_key'           => $key,
                'severity'            => 'blocking',
                'status'              => $status === PeriodCloseRun::STATUS_FAIL ? PeriodCloseRun::STATUS_FAIL : PeriodCloseRun::STATUS_PASS,
            ]);
        }

        return $run;
    }

    /**
     * Soft close yang lolos gerbang checklist (Requirement 2.8, Task 5): putaran lulus yang segar diberikan tepat sebelumnya.
     * Tes gerbang itu sendiri memakai `service->softClose()` langsung.
     */
    private function softCloseWithRun(FiscalPeriod $period, ?User $actor, ?string $reason = null): FiscalPeriod {
        $this->givePassingCheckRun($period);

        return $this->service->softClose($period, $actor, $reason);
    }

    /* ------------------------------------------------------------------ P-1: matriks penegakan */

    public function test_assert_can_post_matrix_over_status_user_permission_and_allow_soft_closed(): void {
        $this->setStatus('2026-02', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);

        $creatorOnly  = User::factory()->create();
        $disabledRole = User::factory()->create();
        $otherPerms   = User::factory()->create();
        $this->grantFiscalPeriodPermissions($creatorOnly, ['post_in_soft_closed'], onlyCreator: true);
        $this->grantFiscalPeriodPermissions($disabledRole, ['post_in_soft_closed'], roleDisabled: true);
        $this->grantFiscalPeriodPermissions($otherPerms, ['close_period', 'reopen_period', 'hard_close_period']);

        // [pengguna, apakah boleh memposting pada periode soft close tanpa allowSoftClosed]
        $users = [
            'tanpa pengguna (job)'               => [null, false],
            'tanpa peran'                        => [$this->nobody, false],
            'izin hanya-pembuat'                 => [$creatorOnly, false],
            'peran dinonaktifkan'                => [$disabledRole, false],
            'izin penutupan lain, bukan posting' => [$otherPerms, false],
            'pemegang post_in_soft_closed'       => [$this->holder, true],
        ];
        $dates = ['open' => '2026-01-15', 'soft_closed' => '2026-02-15', 'hard_closed' => '2026-03-15'];

        $checked = 0;
        foreach ($dates as $status => $date) {
            foreach ($users as $label => [$user, $mayPostInSoft]) {
                foreach ([false, true] as $allowSoftClosed) {
                    $draft    = $this->draft($date, $allowSoftClosed);
                    $expected = match ($status) {
                        'open'        => true,
                        'soft_closed' => $allowSoftClosed || $mayPostInSoft,
                        'hard_closed' => false,
                    };
                    $case = "{$status} / {$label} / allowSoftClosed=" . ($allowSoftClosed ? 'ya' : 'tidak');

                    try {
                        $period = $this->service->assertCanPost($draft->transactionDate, $user, $draft);
                        $this->assertTrue($expected, "Seharusnya ditolak: {$case}");
                        $this->assertSame($status, $period->status, $case);
                    } catch (ClosedPeriodException $e) {
                        $this->assertFalse($expected, "Seharusnya diizinkan: {$case}");
                        $this->assertStringContainsString($status === 'soft_closed' ? '2026-02' : '2026-03', $e->getMessage(), $case);
                    }
                    $checked++;
                }
            }
        }
        $this->assertSame(36, $checked);
    }

    public function test_hard_closed_message_differs_from_soft_closed_message(): void {
        $this->setStatus('2026-02', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);

        $soft = $hard = null;
        try {
            $this->service->assertCanPost(CarbonImmutable::parse('2026-02-15'), $this->nobody, $this->draft('2026-02-15'));
        } catch (ClosedPeriodException $e) {
            $soft = $e->getMessage();
        }
        try {
            $this->service->assertCanPost(CarbonImmutable::parse('2026-03-15'), $this->holder, $this->draft('2026-03-15', true));
        } catch (ClosedPeriodException $e) {
            $hard = $e->getMessage();
        }

        $this->assertStringContainsString('soft closed', (string) $soft);
        $this->assertStringContainsString('hard closed', (string) $hard);
    }

    public function test_a_date_without_a_period_is_rejected_for_everyone(): void {
        foreach ([null, $this->holder] as $user) {
            foreach ([false, true] as $allow) {
                try {
                    $draft = $this->draft('2030-01-10', $allow);
                    $this->service->assertCanPost($draft->transactionDate, $user, $draft);
                    $this->fail('Tanggal tanpa periode harus ditolak.');
                } catch (ClosedPeriodException $e) {
                    $this->assertStringContainsString('2030-01-10', $e->getMessage());
                }
            }
        }
    }

    public function test_journal_draft_keeps_allow_soft_closed_when_the_date_is_replaced(): void {
        $draft = $this->draft('2026-02-15', true);

        $this->assertTrue($draft->withTransactionDate(CarbonImmutable::parse('2026-02-16'))->allowSoftClosed);
        $this->assertFalse($this->draft('2026-02-15')->withTransactionDate(CarbonImmutable::parse('2026-02-16'))->allowSoftClosed);
    }

    /* ------------------------------------------------------------------ JournalService + penanda audit */

    public function test_journal_service_enforces_status_and_flags_soft_close_and_reopened_periods(): void {
        $this->switchPeriodEnforcement();
        $this->setStatus('2026-02', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);

        // Periode terbuka: siapa pun, tanpa penanda.
        Auth::login($this->nobody);
        $open = $this->journals->post($this->draft('2026-01-15'));
        $this->assertFalse($open->posted_in_soft_closed);
        $this->assertFalse($open->posted_in_reopened_period);
        $this->assertFalse($open->fresh()->is_closing);
        $this->assertFalse($open->fresh()->is_revaluation);

        // Soft close: tanpa izin ditolak; tidak ada jurnal atau baris GL yang tersisa.
        $before = Journal::query()->count();
        try {
            $this->journals->post($this->draft('2026-02-15'));
            $this->fail('Pengguna tanpa izin harus ditolak pada periode soft close.');
        } catch (ClosedPeriodException) {
            $this->assertSame($before, Journal::query()->count());
        }

        // Job tanpa pengguna ditolak, kecuali draft menandai allowSoftClosed.
        Auth::logout();
        try {
            $this->journals->post($this->draft('2026-02-15'));
            $this->fail('Posting tanpa pengguna harus ditolak pada periode soft close.');
        } catch (ClosedPeriodException) {
            $this->assertSame($before, Journal::query()->count());
        }
        $system = $this->journals->post($this->draft('2026-02-15', true, 'system:1'));
        $this->assertTrue($system->posted_in_soft_closed);

        // Pemegang izin boleh dan jurnalnya ditandai.
        Auth::login($this->holder);
        $privileged = $this->journals->post($this->draft('2026-02-16'));
        $this->assertTrue($privileged->posted_in_soft_closed);
        $this->assertFalse($privileged->posted_in_reopened_period);
        $this->assertTrue($privileged->fresh()->posted_in_soft_closed);

        // Hard close: tidak ada jalan, termasuk allowSoftClosed dan pemegang izin.
        foreach ([false, true] as $allow) {
            try {
                $this->journals->post($this->draft('2026-03-15', $allow));
                $this->fail('Periode hard close harus menolak semua posting.');
            } catch (ClosedPeriodException $e) {
                $this->assertStringContainsString('2026-03', $e->getMessage());
            }
        }

        // Periode yang pernah dibuka kembali: jurnal berikutnya ditandai.
        $this->service->reopen($this->period('2026-03'), $this->holder, 'Koreksi pajak');
        $this->assertSame('soft_closed', $this->period('2026-03')->status);
        $reopened = $this->journals->post($this->draft('2026-03-15'));
        $this->assertTrue($reopened->posted_in_reopened_period);
        $this->assertTrue($reopened->posted_in_soft_closed);

        // Pembuatan baris GL ikut tertulis dengan benar (tidak ada jurnal setengah jadi dari penolakan di atas).
        $this->assertSame(Journal::query()->count() * 2, GeneralLedger::query()->count());
    }

    public function test_without_enforcement_the_status_is_ignored_but_the_audit_flags_still_mirror_the_period(): void {
        $this->setStatus('2026-02', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);
        Auth::login($this->nobody);

        $this->assertFalse((bool) FinanceSetting::current()->enforce_fiscal_period, 'Penegakan tetap nonaktif secara bawaan.');

        $soft = $this->journals->post($this->draft('2026-02-15'));
        $hard = $this->journals->post($this->draft('2026-03-15'));
        $open = $this->journals->post($this->draft('2026-01-15'));

        $this->assertTrue($soft->posted_in_soft_closed);
        $this->assertFalse($hard->posted_in_soft_closed);
        $this->assertFalse($open->posted_in_soft_closed);
    }

    /* ------------------------------------------------------------------ transisi: sah dan tidak sah */

    public function test_legal_transitions_record_history_actor_reason_and_stamps(): void {
        $period = $this->period('2026-01');
        $run    = $this->finishedRun($period);

        $soft = $this->softCloseWithRun($period, $this->holder, 'Tutup Januari');
        $this->assertSame('soft_closed', $soft->status);
        $this->assertSame($this->holder->id, $soft->soft_closed_by_id);
        $this->assertNotNull($soft->soft_closed_at);

        $hard = $this->service->hardClose($soft, $this->holder, 'Final');
        $this->assertSame('hard_closed', $hard->status);
        $this->assertSame($this->holder->id, $hard->hard_closed_by_id);
        $this->assertNotNull($hard->hard_closed_at);

        $backToSoft = $this->service->reopen($hard, $this->holder, 'Koreksi');
        $this->assertSame('soft_closed', $backToSoft->status, 'Pembukaan kembali hard close menghasilkan soft close, bukan open.');
        $this->assertNull($backToSoft->hard_closed_at);
        $this->assertSame('Koreksi', $backToSoft->reopen_reason);
        $this->assertSame($this->holder->id, $backToSoft->reopened_by_id);

        $open = $this->service->reopen($backToSoft, $this->holder, 'Koreksi lanjutan');
        $this->assertSame('open', $open->status);
        $this->assertNull($open->soft_closed_at);
        $this->assertNull($open->closed_at);

        $history = FiscalPeriodTransition::query()->where('fiscal_period_id', $period->id)->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(
            [['open', 'soft_closed'], ['soft_closed', 'hard_closed'], ['hard_closed', 'soft_closed'], ['soft_closed', 'open']],
            $history->map(fn (FiscalPeriodTransition $row) => [$row->from_status, $row->to_status])->all(),
        );
        $this->assertSame(['Tutup Januari', 'Final', 'Koreksi', 'Koreksi lanjutan'], $history->pluck('reason')->all());
        $this->assertSame([$this->holder->id], $history->pluck('user_id')->unique()->values()->all());
        $this->assertSame($run->id, $history[1]->period_close_run_id, 'Hard close mencatat putaran pemeriksaan yang dipakai.');
        $this->assertSame($run->id, $history[0]->period_close_run_id, 'Soft close mencatat putaran pemeriksaan yang dipakai gerbangnya.');
        $this->assertNull($history[2]->period_close_run_id, 'Pembukaan kembali tidak digerbang putaran.');
    }

    public function test_illegal_transitions_are_rejected_and_leave_no_trace(): void {
        $this->setStatus('2026-02', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);
        $this->setCloseSequential(false);

        $illegal = [
            'hard close dari open'       => fn () => $this->service->hardClose($this->period('2026-01'), $this->holder),
            'soft close dari hard close' => fn () => $this->softCloseWithRun($this->period('2026-03'), $this->holder),
            'reopen dari open'           => fn () => $this->service->reopen($this->period('2026-01'), $this->holder, 'alasan'),
        ];
        foreach ($illegal as $label => $attempt) {
            try {
                $attempt();
                $this->fail("Transisi tidak sah harus ditolak: {$label}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->errors(), $label);
                $this->assertNoRawStatusCode($e->errors()['status'][0], $label);
            }
        }

        $this->assertSame(['open', 'soft_closed', 'hard_closed'], [$this->period('2026-01')->status, $this->period('2026-02')->status, $this->period('2026-03')->status]);
        $this->assertSame(0, FiscalPeriodTransition::query()->count());
        $this->assertSame(0, Log::query()->where('loggable_type', FiscalPeriod::class)->whereIn('action', ['soft_closed', 'hard_closed', 'reopened'])->count());
    }

    public function test_reopen_requires_a_non_blank_reason(): void {
        $this->setStatus('2026-01', FiscalPeriod::STATUS_SOFT_CLOSED);

        foreach ([null, '', '   '] as $reason) {
            try {
                $this->service->reopen($this->period('2026-01'), $this->holder, $reason);
                $this->fail('Alasan wajib pada pembukaan kembali.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('reason', $e->errors());
            }
        }
        $this->assertSame('soft_closed', $this->period('2026-01')->status);
    }

    /* ------------------------------------------------------------------ transisi: izin */

    public function test_transitions_require_their_own_permission_from_a_role_at_database_level(): void {
        $reopenOnly   = User::factory()->create();
        $hardOnly     = User::factory()->create();
        $creatorOnly  = User::factory()->create();
        $disabledRole = User::factory()->create();
        $this->grantFiscalPeriodPermissions($reopenOnly, ['reopen_period']);
        $this->grantFiscalPeriodPermissions($hardOnly, ['hard_close_period']);
        $this->grantFiscalPeriodPermissions($creatorOnly, ['close_period', 'reopen_period'], onlyCreator: true);
        $this->grantFiscalPeriodPermissions($disabledRole, ['close_period'], roleDisabled: true);
        $this->finishedRun($this->period('2026-01'));

        foreach ([null, $this->nobody, $reopenOnly, $creatorOnly, $disabledRole] as $user) {
            try {
                $this->softCloseWithRun($this->period('2026-01'), $user);
                $this->fail('Soft close tanpa close_period harus ditolak.');
            } catch (AuthorizationException) {
                $this->assertSame('open', $this->period('2026-01')->status);
            }
        }

        // Hard close menuntut close_period DAN hard_close_period.
        $this->softCloseWithRun($this->period('2026-01'), $this->closer);
        foreach ([$this->closer, $hardOnly] as $user) {
            try {
                $this->service->hardClose($this->period('2026-01'), $user);
                $this->fail('Hard close tanpa kedua izin harus ditolak.');
            } catch (AuthorizationException) {
                $this->assertSame('soft_closed', $this->period('2026-01')->status);
            }
        }
        $this->service->hardClose($this->period('2026-01'), $this->holder);

        // Reopen menuntut reopen_period; close_period saja tidak cukup.
        foreach ([$this->closer, $creatorOnly] as $user) {
            try {
                $this->service->reopen($this->period('2026-01'), $user, 'alasan');
                $this->fail('Reopen tanpa reopen_period harus ditolak.');
            } catch (AuthorizationException) {
                $this->assertSame('hard_closed', $this->period('2026-01')->status);
            }
        }
        $this->assertSame('soft_closed', $this->service->reopen($this->period('2026-01'), $reopenOnly, 'alasan')->status);
    }

    /* ------------------------------------------------------------------ transisi: urutan (D-23) */

    public function test_closing_must_follow_the_order_and_reopening_must_start_from_the_latest(): void {
        // Menutup Februari saat Januari masih terbuka ditolak.
        try {
            $this->softCloseWithRun($this->period('2026-02'), $this->holder);
            $this->fail('Melompati periode sebelumnya harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2026-01', $e->errors()['status'][0]);
        }

        $this->softCloseWithRun($this->period('2026-01'), $this->holder);
        $this->softCloseWithRun($this->period('2026-02'), $this->holder);
        $this->softCloseWithRun($this->period('2026-03'), $this->holder);

        // Membuka Januari penuh saat Februari dan Maret masih tertutup ditolak; dari yang terakhir diperbolehkan.
        try {
            $this->service->reopen($this->period('2026-01'), $this->holder, 'alasan');
            $this->fail('Membuka dari periode awal harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2026-02', $e->errors()['status'][0]);
        }
        $this->assertSame('open', $this->service->reopen($this->period('2026-03'), $this->holder, 'alasan')->status);
        $this->assertSame('open', $this->service->reopen($this->period('2026-02'), $this->holder, 'alasan')->status);
        $this->assertSame('open', $this->service->reopen($this->period('2026-01'), $this->holder, 'alasan')->status);
    }

    public function test_a_hard_closed_later_period_blocks_reopening_an_earlier_period(): void {
        $this->setStatus('2026-01', FiscalPeriod::STATUS_HARD_CLOSED);
        $this->setStatus('2026-02', FiscalPeriod::STATUS_HARD_CLOSED);

        try {
            $this->service->reopen($this->period('2026-01'), $this->holder, 'alasan');
            $this->fail('Periode setelahnya hard close harus menghalangi pembukaan periode sebelumnya.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2026-02', $e->errors()['status'][0]);
        }
        $this->assertSame('hard_closed', $this->period('2026-01')->status);

        $this->assertSame('soft_closed', $this->service->reopen($this->period('2026-02'), $this->holder, 'alasan')->status);
        $this->assertSame('soft_closed', $this->service->reopen($this->period('2026-01'), $this->holder, 'alasan')->status);
    }

    public function test_the_order_is_only_enforced_within_a_fiscal_year_and_can_be_switched_off(): void {
        $next = $this->service->generateYear(2027);
        $this->assertCount(12, $next->periods);

        // Awal tahun berikutnya tidak menuntut penutupan Desember tahun lalu (urutan per tahun fiskal).
        $this->assertSame('soft_closed', $this->softCloseWithRun(FiscalPeriod::query()->where('name', '2027-01')->firstOrFail(), $this->holder)->status);

        $this->setCloseSequential(false);
        $this->assertSame('soft_closed', $this->softCloseWithRun($this->period('2026-05'), $this->holder)->status, 'Setting dimatikan: urutan tidak diperiksa.');
        $this->assertSame('open', $this->service->reopen($this->period('2026-05'), $this->holder, 'alasan')->status);
    }

    /* ------------------------------------------------------------------ transisi: gerbang hard close */

    public function test_hard_close_requires_a_fresh_passing_check_run(): void {
        // Status soft close dipasang langsung: tes ini mengamati gerbang hard close tanpa putaran apa pun sebelumnya.
        $period = $this->setStatus('2026-01', FiscalPeriod::STATUS_SOFT_CLOSED);
        $at     = fn (string $time): CarbonImmutable => CarbonImmutable::parse("2026-01-10 {$time}");

        // Tanpa putaran pemeriksaan: gagal tertutup.
        $this->assertHardCloseRejected($period, 'hard_close_needs_run');

        // Putaran yang belum selesai.
        PeriodCloseRun::forceCreate(['fiscal_period_id' => $period->id, 'started_at' => $at('09:00:00'), 'stale' => false]);
        $this->assertHardCloseRejected($period, 'hard_close_needs_run');

        // Putaran terbaru gagal (blocking fail).
        $this->finishedRun($period, PeriodCloseRun::STATUS_FAIL, $at('09:10:00'));
        $this->assertHardCloseRejected($period, 'hard_close_run_failed');

        // Putaran terbaru lulus, lalu jurnal baru diposting pada periode itu sesudahnya: kedaluwarsa (Requirement 2.7).
        $passed = $this->finishedRun($period, PeriodCloseRun::STATUS_PASS, $at('09:20:00'));
        $this->travelTo($at('09:30:00'));
        $journal = $this->journals->post($this->draft('2026-01-20'));
        $this->assertTrue($journal->posted_at->greaterThan($passed->started_at));
        $this->assertHardCloseRejected($period, 'hard_close_run_stale');

        // Run yang ditandai kedaluwarsa tetap ditolak walau tanpa jurnal baru.
        $marked = $this->finishedRun($period, PeriodCloseRun::STATUS_PASS, $at('09:40:00'));
        $marked->forceFill(['stale' => true])->save();
        $this->assertHardCloseRejected($period, 'hard_close_run_stale');

        // Putaran terbaru (sesudah jurnal) yang hanya peringatan: diterima, dan tercatat pada riwayat transisi.
        $good = $this->finishedRun($period, PeriodCloseRun::STATUS_WARN, $at('09:50:00'));
        $this->travelTo($at('10:00:00'));
        $this->assertSame('hard_closed', $this->service->hardClose($period->refresh(), $this->holder)->status);
        $this->assertSame($good->id, FiscalPeriodTransition::query()->where('to_status', 'hard_closed')->firstOrFail()->period_close_run_id);
    }

    /* ------------------------------------------------------------------ transisi: gerbang soft close (Requirement 2.8, U-6-13) */

    public function test_soft_close_requires_a_fresh_run_without_blocking_failures_but_lets_deferrable_checks_wait(): void {
        $period = $this->period('2026-01');
        $past   = CarbonImmutable::now()->subMinutes(5);

        // Tanpa putaran, atau putaran yang belum selesai: gagal tertutup.
        $this->assertSoftCloseRejected($period, 'soft_close_needs_run');
        PeriodCloseRun::forceCreate(['fiscal_period_id' => $period->id, 'started_at' => $past->addSeconds(1), 'stale' => false]);
        $this->assertSoftCloseRejected($period, 'soft_close_needs_run');

        // Putaran terbaru gagal pada check blocking biasa.
        $this->finishedRun($period, PeriodCloseRun::STATUS_FAIL, $past->addSeconds(2));
        $this->assertSoftCloseRejected($period, 'soft_close_run_failed');

        // Putaran lulus tanpa item (tidak membuktikan apa pun): tidak lengkap.
        PeriodCloseRun::forceCreate(['fiscal_period_id' => $period->id, 'started_at' => $past->addSeconds(3), 'finished_at' => $past->addSeconds(4), 'status' => PeriodCloseRun::STATUS_PASS, 'stale' => false]);
        $this->assertSoftCloseRejected($period, 'soft_close_run_incomplete');

        // Putaran lulus, lalu jurnal baru diposting pada periode itu: kedaluwarsa.
        $this->finishedRun($period, PeriodCloseRun::STATUS_PASS, $past->addSeconds(5));
        $this->journals->post($this->draft('2026-01-20'));
        $this->assertSoftCloseRejected($period, 'soft_close_run_stale');

        // Putaran yang ditandai kedaluwarsa tetap ditolak.
        $marked = $this->finishedRun($period, PeriodCloseRun::STATUS_PASS, CarbonImmutable::now()->addMinute());
        $marked->forceFill(['stale' => true])->save();
        $this->assertSoftCloseRejected($period, 'soft_close_run_stale');

        // Hanya check yang boleh ditunda (revaluasi FX, periode sebelumnya) yang gagal: soft close diterima, dan putaran
        // tercatat pada riwayat. Putaran yang sama tetap menolak hard close.
        $deferrable = (array) config('finance.closing.deferrable_for_soft_close');
        $deferred   = $this->finishedRun($period, PeriodCloseRun::STATUS_PASS, CarbonImmutable::now()->addMinutes(2));
        PeriodCloseRunItem::query()->where('period_close_run_id', $deferred->id)->whereIn('check_key', $deferrable)->update(['status' => PeriodCloseRun::STATUS_FAIL]);
        $deferred->forceFill(['status' => PeriodCloseRun::STATUS_FAIL])->save();
        $this->assertSame(\count($deferrable), PeriodCloseRunItem::query()->where('period_close_run_id', $deferred->id)->where('status', PeriodCloseRun::STATUS_FAIL)->count());

        $this->assertSame('soft_closed', $this->service->softClose($period->refresh(), $this->holder)->status);
        $this->assertSame($deferred->id, FiscalPeriodTransition::query()->where('to_status', 'soft_closed')->firstOrFail()->period_close_run_id);
        $this->assertHardCloseRejected($period, 'hard_close_run_failed');
    }

    public function test_the_gate_applies_to_soft_close_only_not_to_reopening(): void {
        $this->setStatus('2026-01', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-02', FiscalPeriod::STATUS_HARD_CLOSED);

        // Tanpa putaran apa pun, pembukaan kembali tetap berjalan (hard -> soft, soft -> open).
        $this->assertSame('soft_closed', $this->service->reopen($this->period('2026-02'), $this->holder, 'koreksi')->status);
        $this->assertSame('open', $this->service->reopen($this->period('2026-02'), $this->holder, 'koreksi lanjutan')->status);
        $this->assertSame(0, PeriodCloseRun::query()->count());
    }

    public function test_close_gate_reports_the_problem_without_throwing_or_writing(): void {
        $period = $this->period('2026-01');

        $this->assertSame(['run_id' => null, 'problem' => 'needs_run'], $this->service->closeGate($period, true));
        $this->assertSame(['run_id' => null, 'problem' => 'needs_run'], $this->service->closeGate($period, false));

        $run = $this->finishedRun($period);
        $this->assertSame(['run_id' => $run->id, 'problem' => null], $this->service->closeGate($period, true));
        $this->assertSame(0, FiscalPeriodTransition::query()->count());
    }

    private function assertSoftCloseRejected(FiscalPeriod $period, string $messageKey): void {
        try {
            $this->service->softClose($period->refresh(), $this->holder);
            $this->fail('Soft close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__("finances/fiscalPeriod.errors.{$messageKey}", ['period' => $period->name])], $e->errors()['status']);
            $this->assertSame('open', $this->period($period->name)->status);
        }
    }

    /**
     * @param  string  $messageKey  kunci pesan di `finances/fiscalPeriod.errors` yang harus muncul (alasan penolakan)
     */
    private function assertHardCloseRejected(FiscalPeriod $period, string $messageKey): void {
        try {
            $this->service->hardClose($period->refresh(), $this->holder);
            $this->fail('Hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__("finances/fiscalPeriod.errors.{$messageKey}", ['period' => $period->name])], $e->errors()['status']);
            $this->assertSame('soft_closed', $this->period($period->name)->status);
        }
    }

    /* ------------------------------------------------------------------ idempotensi, konkurensi, atomik */

    public function test_two_operators_closing_the_same_period_produce_one_transition(): void {
        $first  = $this->period('2026-01');
        $second = $this->period('2026-01');

        $this->softCloseWithRun($first, $this->holder, 'operator 1');
        $result = $this->softCloseWithRun($second, $this->closer, 'operator 2');

        $this->assertSame('soft_closed', $result->status);
        $this->assertSame(1, FiscalPeriodTransition::query()->where('fiscal_period_id', $first->id)->count());
        $this->assertSame($this->holder->id, $this->period('2026-01')->soft_closed_by_id, 'Penutup pertama yang tercatat.');
    }

    public function test_two_operators_reopening_a_hard_closed_period_never_open_it_two_steps(): void {
        $this->finishedRun($this->period('2026-01'));
        $this->softCloseWithRun($this->period('2026-01'), $this->holder);
        $this->service->hardClose($this->period('2026-01'), $this->holder);

        $first  = $this->period('2026-01');
        $second = $this->period('2026-01');

        $this->service->reopen($first, $this->holder, 'operator 1');
        $this->assertSame('soft_closed', $this->service->reopen($second, $this->holder, 'operator 2')->status, 'Instance basi hanya mengulang langkah yang sama (idempoten).');
        $this->assertSame('soft_closed', $this->period('2026-01')->status);

        // Instance basi yang melihat status lain dari yang sebenarnya ditolak, bukan dieksekusi sembarang.
        $stale = $this->period('2026-01');
        $this->service->reopen($this->period('2026-01'), $this->holder, 'ke open');
        $stale->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);
        try {
            $this->service->reopen($stale, $this->holder, 'basi');
            $this->fail('Status yang sudah berubah harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2026-01', $e->errors()['status'][0]);
            $this->assertStringContainsString('open', $e->errors()['status'][0], 'Label status (bukan kode) muncul pada pesan.');
            $this->assertNoRawStatusCode($e->errors()['status'][0], 'status berubah');
        }
        $this->assertSame('open', $this->period('2026-01')->status);
    }

    private function assertNoRawStatusCode(string $message, string $context): void {
        foreach (['soft_closed', 'hard_closed'] as $code) {
            $this->assertStringNotContainsString($code, $message, "Kode status mentah tampil pada pesan ({$context}).");
        }
    }

    public function test_status_labels_follow_the_active_language_in_errors_and_notifications(): void {
        $period = $this->period('2026-01');

        foreach (['en' => ['soft closed', 'hard closed'], 'id' => ['soft close', 'hard close']] as $locale => [$soft, $hard]) {
            app()->setLocale($locale);

            $this->assertSame($soft, FiscalPeriod::statusLabel('soft_closed'));
            $this->assertSame($hard, FiscalPeriod::statusLabel('hard_closed'));
            $this->assertSame('tidak_dikenal', FiscalPeriod::statusLabel('tidak_dikenal'));

            $data = (new PeriodReopenedNotification($period, $this->holder, 'Koreksi', 'hard_closed', 'soft_closed'))->toArray($this->holder);
            $this->assertStringContainsString($hard, $data['message'], $locale);
            $this->assertStringContainsString($soft, $data['message'], $locale);
            $this->assertNoRawStatusCode($data['message'], "notifikasi {$locale}");

            try {
                $this->service->hardClose($this->period('2026-01'), $this->holder);
                $this->fail('Hard close dari open harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString($hard, $e->errors()['status'][0], $locale);
                $this->assertNoRawStatusCode($e->errors()['status'][0], "galat {$locale}");
            }
        }
    }

    public function test_a_failure_in_the_middle_of_a_transition_rolls_everything_back(): void {
        Event::listen(AuditableModelSaved::class, function (): void {
            throw new RuntimeException('suntikan kegagalan');
        });

        try {
            $this->softCloseWithRun($this->period('2026-01'), $this->holder, 'alasan');
            $this->fail('Kegagalan harus diteruskan.');
        } catch (RuntimeException $e) {
            $this->assertSame('suntikan kegagalan', $e->getMessage());
        }

        $fresh = $this->period('2026-01');
        $this->assertSame('open', $fresh->status);
        $this->assertNull($fresh->soft_closed_at);
        $this->assertNull($fresh->closed_by_id);
        $this->assertSame(0, FiscalPeriodTransition::query()->count());
    }

    /* ------------------------------------------------------------------ audit (P-10) dan notifikasi */

    public function test_every_transition_is_audited_with_user_and_reason(): void {
        $this->finishedRun($this->period('2026-01'));
        $this->actingAs($this->holder);

        $this->softCloseWithRun($this->period('2026-01'), $this->holder, 'a');
        $this->service->hardClose($this->period('2026-01'), $this->holder, 'b');
        $this->service->reopen($this->period('2026-01'), $this->holder, 'c');

        $logs = Log::query()->where('loggable_type', FiscalPeriod::class)->where('loggable_id', $this->period('2026-01')->id)
            ->whereIn('action', ['soft_closed', 'hard_closed', 'reopened'])->orderBy('created_at')->orderBy('id')->get();

        $this->assertSame(['soft_closed', 'hard_closed', 'reopened'], $logs->pluck('action')->all());
        $this->assertSame(['a', 'b', 'c'], $logs->map(fn (Log $log) => data_get($log->data_after, 'reason'))->all());
        $this->assertSame(['open', 'soft_closed', 'hard_closed'], $logs->map(fn (Log $log) => data_get($log->data_before, 'status'))->all());
        $this->assertSame([$this->holder->id], $logs->pluck('user_id')->unique()->values()->all());
        $this->assertSame([$this->holder->id], $logs->map(fn (Log $log) => data_get($log->data_after, 'actor_id'))->unique()->values()->all());
    }

    public function test_reopening_notifies_close_period_holders_and_only_them(): void {
        Notification::fake();
        $this->setStatus('2026-01', FiscalPeriod::STATUS_SOFT_CLOSED);

        $this->service->reopen($this->period('2026-01'), $this->holder, 'Koreksi jurnal');

        Notification::assertSentTo($this->holder, PeriodReopenedNotification::class);
        Notification::assertSentTo($this->closer, PeriodReopenedNotification::class, fn (PeriodReopenedNotification $n) => $n->reason === 'Koreksi jurnal'
            && $n->period->name === '2026-01' && $n->from === 'soft_closed' && $n->to === 'open');
        Notification::assertNotSentTo($this->nobody, PeriodReopenedNotification::class);
    }

    public function test_closing_and_idempotent_repeats_do_not_notify(): void {
        Notification::fake();

        $this->softCloseWithRun($this->period('2026-01'), $this->holder);
        $this->softCloseWithRun($this->period('2026-01'), $this->holder);

        Notification::assertNothingSent();
    }

    public function test_a_notification_failure_does_not_undo_the_reopening(): void {
        $this->setStatus('2026-01', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->app->bind(NotifyUser::class, fn () => new class extends NotifyUser
        {
            public function send($notifiable, \Illuminate\Notifications\Notification $notification): void {
                throw new RuntimeException('pengiriman gagal');
            }
        });

        $result = $this->service->reopen($this->period('2026-01'), $this->holder, 'Koreksi');

        $this->assertSame('open', $result->status);
        $this->assertSame('open', $this->period('2026-01')->status);
        $this->assertSame(1, FiscalPeriodTransition::query()->count());
    }

    /* ------------------------------------------------------------------ D-21: tanggal dokumen */

    public function test_booking_date_is_the_document_day_in_the_company_timezone(): void {
        $this->assertSame('Asia/Jakarta', $this->service->companyTimezone());

        // Dokumen menyimpan instan; 17.30 UTC tanggal 30 September = 00.30 WIB tanggal 1 Oktober (hari dokumen = 1 Oktober).
        $booking = $this->service->bookingDate(CarbonImmutable::parse('2026-09-30 17:30:00', 'UTC'));
        $this->assertSame('2026-10-01', $this->service->businessDay($booking));
        $this->assertSame('2026-10-01 12:00:00', $booking->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-01', $booking->setTimezone('UTC')->toDateString(), 'Hari UTC tersimpan sama dengan hari dokumen.');

        $this->assertSame('2026-09-30', $this->service->businessDay($this->service->bookingDate('2026-09-30')));
        $this->assertSame('2026-09', $this->service->resolve($this->service->bookingDate('2026-09-30'))->name);
    }

    public function test_document_date_guard_is_a_noop_without_enforcement(): void {
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);

        $this->service->assertDocumentDateCanBePosted($this->service->bookingDate('2026-03-15'), $this->nobody);
        $this->service->assertDocumentDateCanBePosted($this->service->bookingDate('2030-03-15'), null);

        $this->addToAssertionCount(1);
    }

    public function test_document_date_guard_rejects_closed_and_undefined_periods_with_a_clear_message(): void {
        $this->switchPeriodEnforcement();
        $this->setStatus('2026-02', FiscalPeriod::STATUS_SOFT_CLOSED);
        $this->setStatus('2026-03', FiscalPeriod::STATUS_HARD_CLOSED);

        // Terbuka: diterima. Soft close: hanya pemegang izin.
        $this->service->assertDocumentDateCanBePosted($this->service->bookingDate('2026-01-15'), $this->nobody);
        $this->service->assertDocumentDateCanBePosted($this->service->bookingDate('2026-02-15'), $this->holder);

        foreach ([['2026-02-15', $this->nobody, '2026-02'], ['2026-03-15', $this->holder, '2026-03'], ['2026-03-15', null, '2026-03']] as [$date, $user, $name]) {
            try {
                $this->service->assertDocumentDateCanBePosted($this->service->bookingDate($date), $user);
                $this->fail("Dokumen bertanggal {$date} harus ditolak.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($name, $e->errors()['date'][0]);
                $this->assertStringContainsString('document', $e->errors()['date'][0]);
            }
        }

        try {
            $this->service->assertDocumentDateCanBePosted($this->service->bookingDate('2031-05-05'), $this->holder);
            $this->fail('Tanggal tanpa periode harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2031-05-05', $e->errors()['date'][0]);
        }
    }
}
