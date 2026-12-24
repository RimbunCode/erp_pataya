<?php

namespace App\Http\Controllers\Finances;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\FiscalEnforcementRequest;
use App\Http\Requests\Finances\FiscalPeriodStatusRequest;
use App\Http\Requests\Finances\FiscalYearGenerateRequest;
use App\Http\Requests\Finances\TaxLockRequest;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\TaxLockChange;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\TaxPeriodLockService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Halaman pengaturan Periode Fiskal (Finance Fase 1, Requirement 11.4-11.5, 14.1): daftar tahun/periode, generate
 * tahun kalender, soft close dan buka kembali periode (izin `close_period`/`reopen_period`; Finance Fase 6, Task 3),
 * dan toggle penegakan periode (izin `write` pada `FinanceSetting`, ditambah `close_period` bila nilainya berubah). Hard close belum punya rute: ia menunggu
 * kerangka pemeriksaan pra-penutupan dan halaman Tutup Periode (Task 4-5). Tidak ada atribut periode yang diterima
 * dari request.
 */
class FiscalPeriodController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, FiscalPeriod::class);
    }

    protected function enforcePermission(string $method) {
        return match ($method) {
            'generate'          => 'create',
            'close'             => 'close_period',
            'open'              => 'reopen_period',
            'updateEnforcement' => 'select',
            'updateTaxLock'     => 'lock_tax_period',
            default             => parent::enforcePermission($method),
        };
    }

    public function index(Request $request, SettingsService $settings, FiscalPeriodService $periods, TaxPeriodLockService $taxLock): Response {
        $this->setBreadcrumbs();

        $years = FiscalYear::query()
            ->with('periods')
            ->orderByDesc('start_date')
            ->get()
            ->map(fn (FiscalYear $year) => [
                'id'         => $year->id,
                'name'       => $year->name,
                'start_date' => $year->start_date->toDateString(),
                'end_date'   => $year->end_date->toDateString(),
                'status'     => $year->status,
                'periods'    => $year->periods->map(fn (FiscalPeriod $period) => [
                    'id'         => $period->id,
                    'name'       => $period->name,
                    'start_date' => $period->start_date->toDateString(),
                    'end_date'   => $period->end_date->toDateString(),
                    'status'     => $period->status,
                    'closed_at'  => $period->closed_at,
                ])->all(),
            ])
            ->all();

        return Inertia::render('Finances/FiscalPeriods/Index', [
            'fiscalYears'         => $years,
            'enforceFiscalPeriod' => (bool) $settings->getForRead(FinanceSetting::class)->enforce_fiscal_period,
            'uncoveredCount'      => $periods->uncoveredTransactionCount(),
            'canGenerate'         => $this->hasPermission('create'),
            'canClose'            => $this->hasPermission('close_period'),
            'canReopen'           => $this->hasPermission('reopen_period'),
            'canEnforce'          => FinanceSetting::hasPermission('write') && $this->hasPermission('close_period'),
            'defaultYear'         => (int) now($periods->companyTimezone())->format('Y'),
            'taxLockDate'         => $taxLock->lockDate(),
            'canLockTax'          => $this->hasPermission('lock_tax_period'),
            'taxLockHistory'      => TaxLockChange::query()->with('changedBy:id,name')->latest('created_at')->latest('id')->limit(10)->get()->map(fn (TaxLockChange $change) => [
                'id'         => $change->id,
                'old_date'   => $change->old_date?->toDateString(),
                'new_date'   => $change->new_date?->toDateString(),
                'reason'     => $change->reason,
                'user'       => $change->changedBy?->name,
                'created_at' => $change->created_at,
            ])->all(),
        ]);
    }

    /**
     * Periode fiskal tidak punya halaman detail; tautan relasi pada daftar Jurnal (`fiscalPeriods.show`) membawa
     * pengguna ke halaman pengaturan periode.
     */
    public function show(FiscalPeriod $fiscalPeriod): RedirectResponse {
        return redirect()->route('fiscalPeriods.index');
    }

    public function generate(FiscalYearGenerateRequest $request, FiscalPeriodService $periods): RedirectResponse {
        $before = FiscalPeriod::query()->count();
        $year   = $periods->generateYear((int) $request->validated('year'));
        // `generateYear()` idempoten; tanpa periode baru tidak ada yang berubah, jadi jangan dilaporkan berhasil (T-MASTER-5).
        if (FiscalPeriod::query()->count() === $before) {
            throw ValidationException::withMessages(['year' => __('finances/fiscalPeriod.generate.already_exists', ['year' => $year->name])]);
        }

        return back()->with('success', __('finances/fiscalPeriod.generate.success', ['year' => $year->name]));
    }

    public function close(FiscalPeriodStatusRequest $request, FiscalPeriod $fiscalPeriod, FiscalPeriodService $periods): RedirectResponse {
        $periods->softClose($fiscalPeriod, $request->user(), $request->validated('reason'));

        return back()->with('success', __('finances/fiscalPeriod.close.success', ['period' => $fiscalPeriod->name]));
    }

    public function open(FiscalPeriodStatusRequest $request, FiscalPeriod $fiscalPeriod, FiscalPeriodService $periods): RedirectResponse {
        $periods->reopen($fiscalPeriod, $request->user(), $request->validated('reason'));

        return back()->with('success', __('finances/fiscalPeriod.open.success', ['period' => $fiscalPeriod->name]));
    }

    /**
     * Mengubah nilai penegakan memerlukan izin `write` pada setting dan `close_period` dari peran (keputusan 6 Desember
     * 2026); menyimpan nilai yang sama tidak memerlukan `close_period`.
     */
    public function updateEnforcement(FiscalEnforcementRequest $request, SettingsService $settings, FiscalPeriodService $periods): RedirectResponse {
        abort_unless(FinanceSetting::hasPermission('write'), 403);

        $enforce = $request->boolean('enforce_fiscal_period');
        if ($enforce !== (bool) $settings->getForRead(FinanceSetting::class)->enforce_fiscal_period) {
            $periods->assertMayChangeClosingControl($request->user());
        }

        $settings->update(FinanceSetting::class, ['enforce_fiscal_period' => $enforce]);

        return back()->with('success', __('finances/fiscalPeriod.enforcement.saved'));
    }

    /**
     * Mengubah tanggal kunci masa pajak PPN (Requirement 11.4): izin `lock_tax_period` (sesi di sini, peran di database
     * di service), alasan wajib saat mundur atau melepas, riwayat tercatat.
     */
    public function updateTaxLock(TaxLockRequest $request, TaxPeriodLockService $taxLock): RedirectResponse {
        $change = $taxLock->change($request->validated('tax_lock_date'), $request->validated('reason'), $request->user());

        return back()->with('success', __($change === null ? 'finances/taxLock.unchanged' : 'finances/taxLock.saved'));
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
