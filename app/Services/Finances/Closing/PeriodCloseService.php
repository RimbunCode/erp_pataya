<?php

namespace App\Services\Finances\Closing;

use App\Events\Core\AuditableModelSaved;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Models\User\User;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Kerangka pemeriksaan pra-penutupan periode (Finance Fase 6, Requirement 2). `runChecks()` menjalankan semua
 * `PeriodCloseCheck` terdaftar (`config/finance.php: closing.checks`) dan menyimpan satu putaran beserta itemnya; hanya
 * itu yang ditulisnya (check hanya membaca). Hasilnya dibaca `FiscalPeriodService::hardClose()` (gerbang gagal
 * tertutup) dan, kelak, gerbang soft close (Requirement 2.8) serta halaman Tutup Periode (Task 5).
 *
 * Aturan: blocking `fail` tidak pernah dapat di-override; warning `warn` dapat di-override dengan alasan wajib oleh
 * pemegang `override_close_warning` (dibaca dari peran di database), hanya pada putaran terbaru yang belum kedaluwarsa.
 * Status putaran: `fail` bila ada blocking gagal; `warn` bila masih ada warning yang belum di-override; selain itu `pass`.
 */
final class PeriodCloseService {
    public const ACTION_RUN         = 'close_checks_run';
    public const ACTION_OVERRIDE    = 'close_warning_overridden';
    private const MAX_REASON_LENGTH = 1000;

    public function __construct(private readonly FiscalPeriodService $periods) {}

    /**
     * Check terdaftar, berurutan. Kelas yang bukan `PeriodCloseCheck` atau kunci ganda adalah kesalahan konfigurasi.
     *
     * @return list<PeriodCloseCheck>
     *
     * @throws LogicException
     */
    public function checks(): array {
        $checks = [];
        $keys   = [];
        foreach ((array) config('finance.closing.checks', []) as $class) {
            $check = app($class);
            if (! $check instanceof PeriodCloseCheck) {
                throw new LogicException("{$class} bukan PeriodCloseCheck.");
            }
            if (isset($keys[$check->key()])) {
                throw new LogicException("Kunci check ganda: {$check->key()}.");
            }
            $keys[$check->key()] = true;
            $checks[]            = $check;
        }

        return $checks;
    }

    /**
     * Kunci check blocking yang terdaftar sekarang: gerbang hard close mewajibkan tiap kunci ini berstatus `pass` pada
     * putaran terbaru.
     *
     * @return list<string>
     */
    public function blockingKeys(): array {
        return array_values(array_map(
            fn (PeriodCloseCheck $check): string => $check->key(),
            array_filter($this->checks(), fn (PeriodCloseCheck $check): bool => $check->severity() === CheckSeverity::Blocking),
        ));
    }

    /**
     * Menjalankan semua check untuk `$period` dan menyimpan putarannya. Check yang melempar galat dicatat sebagai gagal
     * (blocking: `fail`, warning: `warn`) dengan pesan umum; galatnya dilaporkan ke log, bukan ke hasil. Galat di luar
     * check (mis. database) membatalkan putaran yang setengah jadi dan dilempar ulang, sehingga tidak ada putaran
     * tanpa hasil yang dapat dikira selesai.
     *
     * Baris periode dikunci singkat (`lockForUpdate`, dalam transaksi) SEBELUM `started_at` dicatat: posting yang sedang
     * berjalan memegang kunci bersama pada baris itu (penegakan aktif) sehingga selesai lebih dulu, dan jurnalnya tidak
     * lolos dari penanda kedaluwarsa. Batas sisa (usulan U-6-16): tanpa penegakan posting tidak mengunci periode, jadi
     * satu-satunya pengaman adalah margin satu detik pada `started_at`.
     *
     * Aturan pemanggil (Task 5.0): panggil di luar transaksi lain. Kunci periode dilepas saat transaksi singkat di sini
     * selesai; bila pemanggil sudah berada di dalam transaksi, kunci tertahan sampai transaksi luar selesai. Penjaga
     * `DB::transactionLevel()` tidak dipasang karena tes (RefreshDatabase) berjalan di dalam transaksi tes.
     *
     * @throws LogicException bila tidak ada check blocking terdaftar (putaran seperti itu tidak membuktikan apa pun)
     * @throws ValidationException bila periode `hard_closed` (hasilnya terkunci sampai dibuka kembali)
     */
    public function runChecks(FiscalPeriod $period, ?User $actor = null): PeriodCloseRun {
        $checks = $this->checks();
        if (! \in_array(CheckSeverity::Blocking, array_map(fn (PeriodCloseCheck $check): CheckSeverity => $check->severity(), $checks), true)) {
            throw new LogicException('Tidak ada check blocking terdaftar di config/finance.php (closing.checks).');
        }

        [$period, $run] = DB::transaction(function () use ($period, $actor): array {
            // Tanggal dan status dibaca ulang dari database (di bawah kunci), bukan dari instance pemanggil.
            /** @var FiscalPeriod $locked */
            $locked = FiscalPeriod::query()->whereKey($period->getKey())->lockForUpdate()->firstOrFail();

            // Hasil periode hard close terkunci: ditolak di bawah kunci (status instance pemanggil dapat sudah basi).
            if ($locked->isHardClosed()) {
                throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.run_hard_closed')]);
            }

            // Mulai satu detik lebih awal: jurnal yang diposting pada detik yang sama tidak boleh lolos dari penanda kedaluwarsa.
            $run = PeriodCloseRun::forceCreate([
                'fiscal_period_id' => $locked->getKey(),
                'started_at'       => now()->subSecond(),
                'triggered_by_id'  => $actor?->getKey(),
                'stale'            => false,
            ]);

            return [$locked, $run];
        });

        try {
            $results = [];
            foreach ($checks as $check) {
                $results[$check->key()] = [$check->severity(), $this->execute($check, $period)];
            }

            DB::transaction(function () use ($run, $results): void {
                foreach ($results as $key => [$severity, $result]) {
                    PeriodCloseRunItem::forceCreate([
                        'period_close_run_id' => $run->getKey(),
                        'check_key'           => $key,
                        'severity'            => $severity->value,
                        'status'              => $result->status,
                        'message'             => $result->message,
                        'details'             => $result->links === [] ? $result->details : [...$result->details, 'links' => $result->links],
                    ]);
                }

                $run->forceFill(['finished_at' => now(), 'status' => $this->summarize($run->items()->get())])->save();
            });
        } catch (Throwable $e) {
            PeriodCloseRun::query()->whereKey($run->getKey())->delete();
            throw $e;
        }

        $run->refresh();
        event(new AuditableModelSaved($period, self::ACTION_RUN, [], [
            'run_id'            => $run->getKey(),
            'status'            => $run->status,
            'blocking_failures' => $run->items()->where('severity', CheckSeverity::Blocking->value)->where('status', PeriodCloseRun::STATUS_FAIL)->count(),
            'warnings'          => $run->items()->where('status', PeriodCloseRun::STATUS_WARN)->count(),
            'actor_id'          => $actor?->getKey(),
        ]));

        return $run;
    }

    /**
     * Item putaran menurut urutan check pada konfigurasi (kunci yang tidak lagi terdaftar di akhir).
     *
     * @return Collection<int, PeriodCloseRunItem>
     */
    public function orderedItems(PeriodCloseRun $run): Collection {
        $order = array_flip(array_map(fn (PeriodCloseCheck $check): string => $check->key(), $this->checks()));

        return $run->items()->get()->sortBy(fn (PeriodCloseRunItem $item): int => $order[$item->check_key] ?? PHP_INT_MAX)->values();
    }

    /**
     * Putaran terbaru periode (apa pun statusnya), atau null.
     */
    public function latestRun(FiscalPeriod $period): ?PeriodCloseRun {
        return PeriodCloseRun::query()
            ->where('fiscal_period_id', $period->getKey())
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Putaran kedaluwarsa bila sudah ditandai, ada jurnal periode yang diposting atau berubah sesudah putaran dimulai,
     * atau ada antrean posting `pending`/`failed` baru (Requirement 2.7, lihat `hasLedgerActivitySince()`). Periode yang
     * tidak ditemukan dianggap kedaluwarsa.
     */
    public function isStale(PeriodCloseRun $run): bool {
        if ($run->stale) {
            return true;
        }

        $period = FiscalPeriod::query()->find($run->fiscal_period_id);

        // Gagal tertutup: periode yang tidak ditemukan tidak dapat dibuktikan segar.
        return $period === null || $this->periods->hasLedgerActivitySince($period, $run->started_at);
    }

    /**
     * Menandai putaran yang sudah kedaluwarsa (`stale = true`) agar keadaannya tahan terhadap perubahan sesudahnya.
     */
    public function refreshStale(PeriodCloseRun $run): PeriodCloseRun {
        if (! $run->stale && $this->isStale($run)) {
            $run->forceFill(['stale' => true])->save();
        }

        return $run;
    }

    /**
     * Item blocking yang tidak lulus pada putaran. Untuk soft close, check yang boleh ditunda sampai hard close
     * (`closing.deferrable_for_soft_close`, Requirement 2.8) tidak dihitung.
     *
     * @return Collection<int, PeriodCloseRunItem>
     */
    public function blockingFailures(PeriodCloseRun $run, bool $forSoftClose = false): Collection {
        $deferrable = $forSoftClose ? (array) config('finance.closing.deferrable_for_soft_close', []) : [];

        return $run->items()
            ->where('severity', CheckSeverity::Blocking->value)
            ->where('status', '!=', PeriodCloseRun::STATUS_PASS)
            ->get()
            ->reject(fn (PeriodCloseRunItem $item): bool => \in_array($item->check_key, $deferrable, true))
            ->values();
    }

    /**
     * Override sebuah warning dengan alasan wajib (Requirement 2.6). Id putaran dan kunci check dari pemanggil diverifikasi
     * terhadap `$period`: putaran harus milik periode itu dan putaran terbaru yang belum kedaluwarsa. Hanya item warning
     * berstatus `warn`; blocking tidak pernah dapat di-override. Idempoten: item yang sudah di-override dikembalikan.
     *
     * @throws AuthorizationException bila pelaku tidak memegang `override_close_warning`
     * @throws ValidationException bila alasan kosong, putaran bukan yang terbaru atau kedaluwarsa, item tidak ada, atau bukan warning
     */
    public function overrideWarning(FiscalPeriod $period, string $runId, string $checkKey, ?User $actor, string $reason): PeriodCloseRunItem {
        if ($actor === null || ! $this->periods->userHolds($actor, 'override_close_warning')) {
            throw new AuthorizationException(__('finances/fiscalPeriod.errors.permission_required', ['permission' => 'override_close_warning']));
        }

        $note = trim($reason);
        if ($note === '' || mb_strlen($note) > self::MAX_REASON_LENGTH) {
            throw ValidationException::withMessages(['reason' => __($note === '' ? 'finances/periodClose.errors.override_reason_required' : 'finances/periodClose.errors.override_reason_too_long', ['max' => self::MAX_REASON_LENGTH])]);
        }

        $changed = null;
        $item    = DB::transaction(function () use ($period, $runId, $checkKey, $actor, $note, &$changed): PeriodCloseRunItem {
            // Urutan kunci sama dengan `runChecks()` dan transisi periode: baris periode lebih dulu, baru baris putaran.
            // Periode yang sudah hard close mengunci hasilnya: buka kembali dan periksa ulang sebelum mengubahnya.
            $currentStatus = FiscalPeriod::query()->whereKey($period->getKey())->lockForUpdate()->value('status');
            if ($currentStatus === FiscalPeriod::STATUS_HARD_CLOSED) {
                throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.period_hard_closed')]);
            }

            /** @var PeriodCloseRun|null $run */
            $run = PeriodCloseRun::query()->where('fiscal_period_id', $period->getKey())->whereKey($runId)->lockForUpdate()->first();
            if ($run === null) {
                throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.run_not_found')]);
            }

            $latest = $this->latestRun($period);
            if ($latest === null || $latest->getKey() !== $run->getKey() || $this->isStale($run)) {
                throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.run_outdated')]);
            }

            /** @var PeriodCloseRunItem|null $item */
            $item = $run->items()->where('check_key', $checkKey)->lockForUpdate()->first();
            if ($item === null) {
                throw ValidationException::withMessages(['check_key' => __('finances/periodClose.errors.item_not_found')]);
            }
            if ($item->severity !== CheckSeverity::Warning->value || $item->status !== PeriodCloseRun::STATUS_WARN) {
                throw ValidationException::withMessages(['check_key' => __('finances/periodClose.errors.not_overridable')]);
            }
            if ($item->overridden) {
                return $item;
            }

            $item->forceFill(['overridden' => true, 'override_reason' => $note, 'overridden_by_id' => $actor->getKey()])->save();
            $run->forceFill(['status' => $this->summarize($run->items()->get())])->save();
            $changed = $run;

            return $item;
        });

        if ($changed !== null) {
            event(new AuditableModelSaved($period, self::ACTION_OVERRIDE, [], [
                'run_id'    => $changed->getKey(),
                'check_key' => $checkKey,
                'reason'    => $note,
                'actor_id'  => $actor->getKey(),
            ]));
        }

        return $item;
    }

    /**
     * @param  Collection<int, PeriodCloseRunItem>  $items
     */
    private function summarize(Collection $items): string {
        if ($items->contains(fn (PeriodCloseRunItem $item): bool => $item->severity === CheckSeverity::Blocking->value && $item->status !== PeriodCloseRun::STATUS_PASS)) {
            return PeriodCloseRun::STATUS_FAIL;
        }

        if ($items->contains(fn (PeriodCloseRunItem $item): bool => $item->status === PeriodCloseRun::STATUS_WARN && ! $item->overridden)) {
            return PeriodCloseRun::STATUS_WARN;
        }

        return PeriodCloseRun::STATUS_PASS;
    }

    /**
     * Satu check, dinormalkan ke arah aman: blocking hanya `pass`/`fail`, warning hanya `pass`/`warn`.
     */
    private function execute(PeriodCloseCheck $check, FiscalPeriod $period): CheckResult {
        $blocking = $check->severity() === CheckSeverity::Blocking;

        try {
            $result = $check->run($period);
        } catch (Throwable $e) {
            report($e);

            return $blocking
                ? CheckResult::fail(__('finances/periodClose.errors.check_crashed'))
                : CheckResult::warn(__('finances/periodClose.errors.check_crashed'));
        }

        return match (true) {
            $blocking && $result->status === PeriodCloseRun::STATUS_WARN   => $result->withStatus(PeriodCloseRun::STATUS_FAIL),
            ! $blocking && $result->status === PeriodCloseRun::STATUS_FAIL => $result->withStatus(PeriodCloseRun::STATUS_WARN),
            default                                                        => $result,
        };
    }
}
