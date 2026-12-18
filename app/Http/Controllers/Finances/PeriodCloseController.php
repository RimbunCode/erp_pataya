<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\FiscalPeriodStatusRequest;
use App\Http\Requests\Finances\PeriodCloseHardCloseRequest;
use App\Http\Requests\Finances\PeriodCloseOverrideRequest;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\PeriodCloseDetailScope;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Halaman Tutup Periode (Finance Fase 6, Requirement 3, Task 5): daftar periode, putaran pemeriksaan pra-penutupan beserta
 * hasilnya, aksi soft close, hard close, buka kembali, dan override warning, serta riwayat transisi. Izin mengikuti
 * `FiscalPeriod`: `select` (halaman), `close_period` (jalankan pemeriksaan, soft close, hard close), `hard_close_period`
 * (hard close, bersama `close_period`), `reopen_period`, dan `override_close_warning`. Setiap aksi diperiksa lagi di
 * server dari peran di database oleh service-nya; tombol di halaman hanya kemudahan.
 *
 * Tidak ada atribut periode, putaran, atau item yang diterima dari request selain id yang diverifikasi server dan alasan
 * (maksimal 1000 karakter). Hasil pemeriksaan hanya memuat hitungan dan id contoh; tautannya berupa nama rute yang
 * dibuka dengan izin dan batas cabang halaman tujuan.
 */
class PeriodCloseController extends Controller {
    private const TRANSITION_LIMIT = 50;

    /** Tambahan umur kunci pemeriksaan di atas `run_lock_seconds`. */
    private const LOCK_MARGIN_SECONDS = 60;

    /**
     * Tautan cadangan untuk check yang tidak menyertakan tautan sendiri (nama rute yang ada saat ini). Perbaikan
     * `balance_projection` adalah perintah pembangunan ulang saldo (tidak ada halaman); revaluasi dan pembalikannya
     * dikerjakan di halaman Revaluasi Kurs (Task 6.6).
     *
     * @var array<string, list<string>>
     */
    private const FALLBACK_LINKS = [
        'depreciation_posted'          => ['assets.index'],
        'fx_revaluation_posted'        => ['fxRevaluations.index'],
        'revaluation_reversal_pending' => ['fxRevaluations.index'],
    ];

    public function __construct(Request $request) {
        parent::__construct($request, FiscalPeriod::class);
    }

    protected function enforcePermission(string $method) {
        return match ($method) {
            'runChecks', 'softClose', 'hardClose' => 'close_period',
            'reopen'                              => 'reopen_period',
            'overrideWarning'                     => 'override_close_warning',
            default                               => parent::enforcePermission($method),
        };
    }

    public function index(Request $request, SettingsService $settings, FiscalPeriodService $periods, PeriodCloseService $closing): Response {
        // Judul halaman sendiri (bukan judul model Periode Fiskal).
        Inertia::share(['breadcrumbs' => [['name' => 'finances.periodClose.title']]]);

        $years = FiscalYear::query()->with('periods')->orderByDesc('start_date')->get();

        $list = $years->map(fn (FiscalYear $year) => [
            'id'      => $year->id,
            'name'    => $year->name,
            'periods' => $year->periods->map(fn (FiscalPeriod $period) => [
                'id'         => $period->id,
                'name'       => $period->name,
                'start_date' => $period->start_date->toDateString(),
                'end_date'   => $period->end_date->toDateString(),
                'status'     => $period->status,
            ])->all(),
        ])->all();

        $selected = $this->resolveSelected($request->query('period'), $years);

        return Inertia::render('Finances/PeriodClose/Index', [
            'fiscalYears'         => $list,
            'selected'            => $selected === null ? null : $this->selectedPayload($selected, $periods, $closing),
            'enforceFiscalPeriod' => (bool) $settings->getForRead(FinanceSetting::class)->enforce_fiscal_period,
            'canRunChecks'        => $this->hasPermission('close_period'),
            'canSoftClose'        => $this->hasPermission('close_period'),
            'canHardClose'        => $this->hasPermission('close_period') && $this->hasPermission('hard_close_period'),
            'canReopen'           => $this->hasPermission('reopen_period'),
            'canOverride'         => $this->hasPermission('override_close_warning'),
            'maxReasonLength'     => 1000,
        ]);
    }

    /**
     * Menjalankan putaran pemeriksaan. `PeriodCloseService::runChecks()` tidak memeriksa izin pemanggil, jadi izin
     * `close_period` diperiksa di sini dari database, dan dipanggil di luar transaksi lain (kunci baris periode di
     * dalamnya singkat). Kunci per periode mencegah dua putaran berat berjalan bersamaan, dan jeda minimum
     * (`finance.closing.run_cooldown_seconds`) mencegah putaran berulang beruntun; rute juga dibatasi throttle per pengguna.
     */
    public function runChecks(Request $request, FiscalPeriod $fiscalPeriod, PeriodCloseService $closing, FiscalPeriodService $periods): RedirectResponse {
        $user = $request->user();
        abort_unless($user !== null && $periods->userHolds($user, 'close_period'), 403);

        // Umur kunci = batas waktu putaran ditambah margin: waktu tunggu database tidak dihitung batas PHP di Linux, dan
        // kunci tidak boleh habis selagi putaran yang sah masih berjalan. Timeout web server atau proxy di luar kendali PHP.
        $lockSeconds = max(60, (int) config('finance.closing.run_lock_seconds', 300));
        $lock        = Cache::lock('finance:period-close-checks:' . $fiscalPeriod->getKey(), $lockSeconds + self::LOCK_MARGIN_SECONDS);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.run_in_progress')]);
        }

        $previousLimit = 0;
        $raisedLimit   = false;

        try {
            // Status dibaca ulang sesudah kunci diambil: instance dari rute dapat sudah basi (dibuat hard close oleh operator lain).
            if (FiscalPeriod::query()->whereKey($fiscalPeriod->getKey())->value('status') === FiscalPeriod::STATUS_HARD_CLOSED) {
                throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.run_hard_closed')]);
            }

            $cooldown = (int) config('finance.closing.run_cooldown_seconds', 10);
            $latest   = $closing->latestRun($fiscalPeriod);
            $last     = $latest?->finished_at ?? $latest?->started_at;
            if ($cooldown > 0 && $last !== null && $last->gt(now()->subSeconds($cooldown))) {
                throw ValidationException::withMessages(['run' => __('finances/periodClose.errors.run_too_soon', ['seconds' => $cooldown])]);
            }

            // Putaran berat tidak boleh terpotong batas waktu PHP web (proses mati meninggalkan putaran tanpa `finished_at`).
            // Batas hanya dinaikkan bila ada dan lebih kecil (0 = tanpa batas, tidak disentuh) dan dipulihkan di `finally`,
            // supaya worker yang dipakai ulang (CLI, antrean, tes) tidak mewarisi batas baru.
            $previousLimit = (int) ini_get('max_execution_time');
            if ($previousLimit > 0 && $previousLimit < $lockSeconds && function_exists('set_time_limit')) {
                @set_time_limit($lockSeconds);
                $raisedLimit = true;
            }

            $run = $closing->runChecks($fiscalPeriod, $user);
        } finally {
            if ($raisedLimit) {
                @set_time_limit($previousLimit);
            }
            $lock->release();
        }

        return back()->with('success', __('finances/periodClose.run.success', ['status' => __("finances/periodClose.status.{$run->status}")]));
    }

    public function softClose(FiscalPeriodStatusRequest $request, FiscalPeriod $fiscalPeriod, FiscalPeriodService $periods): RedirectResponse {
        $periods->softClose($fiscalPeriod, $request->user(), $request->validated('reason'));

        return back()->with('success', __('finances/fiscalPeriod.close.success', ['period' => $fiscalPeriod->name]));
    }

    public function hardClose(PeriodCloseHardCloseRequest $request, FiscalPeriod $fiscalPeriod, FiscalPeriodService $periods): RedirectResponse {
        $periods->hardClose($fiscalPeriod, $request->user(), $request->validated('reason'));

        return back()->with('success', __('finances/periodClose.hard_close.success', ['period' => $fiscalPeriod->name]));
    }

    public function reopen(FiscalPeriodStatusRequest $request, FiscalPeriod $fiscalPeriod, FiscalPeriodService $periods): RedirectResponse {
        $periods->reopen($fiscalPeriod, $request->user(), $request->validated('reason'));

        return back()->with('success', __('finances/fiscalPeriod.open.success', ['period' => $fiscalPeriod->name]));
    }

    public function overrideWarning(PeriodCloseOverrideRequest $request, FiscalPeriod $fiscalPeriod, PeriodCloseService $closing): RedirectResponse {
        $data = $request->validated();

        $closing->overrideWarning($fiscalPeriod, $data['run_id'], $data['check_key'], $request->user(), $data['reason']);

        return back()->with('success', __('finances/periodClose.override.success'));
    }

    /**
     * Periode yang dipilih lewat `?period=`; id yang tidak ada atau bukan teks diabaikan. Tanpa pilihan: periode terbuka
     * paling awal (yang berikutnya ditutup), atau periode terakhir bila tidak ada yang terbuka.
     *
     * @param  Collection<int, FiscalYear>  $years
     */
    private function resolveSelected(mixed $requested, $years): ?FiscalPeriod {
        $all = $years->flatMap(fn (FiscalYear $year) => $year->periods);

        if (\is_string($requested) && $requested !== '') {
            $found = $all->firstWhere('id', $requested);
            if ($found !== null) {
                return $found;
            }
        }

        $sorted = $all->sortBy(fn (FiscalPeriod $period) => $period->start_date->toDateString())->values();

        return $sorted->first(fn (FiscalPeriod $period) => $period->isOpen()) ?? $sorted->last();
    }

    /**
     * @return array<string, mixed>
     */
    private function selectedPayload(FiscalPeriod $period, FiscalPeriodService $periods, PeriodCloseService $closing): array {
        $run = $closing->latestRun($period);
        // Kedaluwarsa dihitung sekali per muat halaman, dipakai gerbang dan data putaran.
        $stale = $run === null ? null : $closing->isStale($run);

        // Gerbang (alasan penolakan dan nama periode sebelumnya) hanya dihitung dan dikirim bagi pengguna yang dapat
        // melakukan aksinya; yang lain tidak menerima alasan (keputusan 7 Desember 2026: tidak dibocorkan).
        $gate = match (true) {
            $period->isOpen() && $this->hasPermission('close_period')                                                    => ['kind' => 'soft', ...$periods->closeGate($period, forSoftClose: true, stale: $stale)],
            $period->isSoftClosed() && $this->hasPermission('close_period') && $this->hasPermission('hard_close_period') => ['kind' => 'hard', ...$periods->closeGate($period, forSoftClose: false, stale: $stale)],
            default                                                                                                      => null,
        };

        // Urutan penutupan (D-23): periode sebelumnya yang masih terbuka menahan tombol Tutup; server tetap menolak bila dipaksa.
        $previous = $gate === null ? null : $periods->previousOpenPeriod($period);
        if ($previous !== null) {
            $gate = [...$gate, 'run_id' => null, 'problem' => 'previous_period_open'];
        }

        return [
            'id'             => $period->id,
            'name'           => $period->name,
            'start_date'     => $period->start_date->toDateString(),
            'end_date'       => $period->end_date->toDateString(),
            'status'         => $period->status,
            'soft_closed_at' => $period->soft_closed_at?->toIso8601String(),
            'hard_closed_at' => $period->hard_closed_at?->toIso8601String(),
            'reopened_at'    => $period->reopened_at?->toIso8601String(),
            'reopen_reason'  => $period->reopen_reason,
            'gate'           => $gate === null ? null : ['kind' => $gate['kind'], 'ready' => $gate['problem'] === null, 'problem' => $gate['problem'], 'previous' => $previous?->name],
            'run'            => $run === null ? null : $this->runPayload($run, $closing, (bool) $stale),
            'transitions'    => $this->transitionsPayload($period),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runPayload(PeriodCloseRun $run, PeriodCloseService $closing, bool $stale): array {
        $run->loadMissing('triggeredBy:id,name');
        $items = $closing->orderedItems($run);
        $items->load('overriddenBy:id,name');

        return [
            'id'           => $run->id,
            'status'       => $run->status,
            'started_at'   => $run->started_at?->toIso8601String(),
            'finished_at'  => $run->finished_at?->toIso8601String(),
            'stale'        => $stale,
            'triggered_by' => $run->triggeredBy?->name,
            'items'        => $items->map(fn (PeriodCloseRunItem $item) => $this->itemPayload($item))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemPayload(PeriodCloseRunItem $item): array {
        $item->loadMissing('overriddenBy:id,name');

        $details = (array) $item->details;
        $links   = (array) ($details['links'] ?? []);
        unset($details['links']);

        if ($links === [] && $item->status !== PeriodCloseRun::STATUS_PASS) {
            $links = array_map(fn (string $route): array => ['route' => $route], self::FALLBACK_LINKS[$item->check_key] ?? []);
        }

        $nameKey = "finances/periodClose.checks.{$item->check_key}.name";
        $name    = __($nameKey);

        return [
            'check_key'       => $item->check_key,
            'name'            => $name === $nameKey ? $item->check_key : $name,
            'severity'        => $item->severity,
            'status'          => $item->status,
            'message'         => $item->message,
            'overridden'      => (bool) $item->overridden,
            'override_reason' => $item->override_reason,
            'overridden_by'   => $item->overriddenBy?->name,
            'details'         => $this->safeDetails(app(PeriodCloseDetailScope::class)->filter($item->check_key, $details)),
            'links'           => $this->resolveLinks($links),
            'hint'            => $item->status === PeriodCloseRun::STATUS_PASS ? null : $this->hint($item->check_key),
        ];
    }

    /**
     * Petunjuk perbaikan untuk check yang perbaikannya bukan halaman (mis. perintah pembangunan ulang saldo).
     */
    private function hint(string $checkKey): ?string {
        $key  = "finances/periodClose.hints.{$checkKey}";
        $hint = __($key);

        return $hint === $key ? null : $hint;
    }

    /**
     * Detail hanya berupa hitungan dan id contoh: nilai skalar, atau daftar dan peta satu tingkat yang berisi skalar.
     * Selain itu dibuang, sehingga bentuk yang tidak terduga tidak sampai ke halaman.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function safeDetails(array $details): array {
        $safe = [];

        foreach ($details as $key => $value) {
            if (\is_scalar($value) || $value === null) {
                $safe[(string) $key] = $value;
            } elseif (\is_array($value)) {
                $flat = array_filter($value, fn ($entry) => \is_scalar($entry) || $entry === null);
                if (\count($flat) === \count($value)) {
                    $safe[(string) $key] = $value;
                }
            }
        }

        return $safe;
    }

    /**
     * Nama rute menjadi URL relatif. Rute yang tidak ada atau butuh parameter dilewati. Pembukaannya tunduk pada izin dan
     * batas cabang halaman tujuan.
     *
     * @param  list<mixed>  $links
     * @return list<array{label: string, url: string}>
     */
    private function resolveLinks(array $links): array {
        $resolved = [];

        foreach ($links as $link) {
            $name  = \is_array($link) ? ($link['route'] ?? null) : null;
            $query = \is_array($link) && \is_array($link['query'] ?? null) ? array_filter($link['query'], 'is_string') : [];
            if (! \is_string($name) || ! Route::has($name)) {
                continue;
            }

            try {
                $url = route($name, $query, false);
            } catch (Throwable) {
                continue;
            }

            $labelKey   = 'finances/periodClose.links.' . str_replace(['.', '-'], '_', $name);
            $label      = __($labelKey);
            $resolved[] = ['label' => $label === $labelKey ? __('finances/periodClose.links.default') : $label, 'url' => $url];
        }

        return $resolved;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function transitionsPayload(FiscalPeriod $period): array {
        return FiscalPeriodTransition::query()
            ->where('fiscal_period_id', $period->getKey())
            ->with('user:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::TRANSITION_LIMIT)
            ->get()
            ->map(fn (FiscalPeriodTransition $transition) => [
                'id'         => $transition->id,
                'from'       => $transition->from_status,
                'to'         => $transition->to_status,
                'user'       => $transition->user?->name,
                'reason'     => $transition->reason,
                'created_at' => $transition->created_at?->toIso8601String(),
            ])
            ->all();
    }

    private function hasPermission(string $action): bool {
        try {
            FiscalPeriod::_checkPermission($action);
        } catch (HttpException) {
            return false;
        }

        return true;
    }
}
