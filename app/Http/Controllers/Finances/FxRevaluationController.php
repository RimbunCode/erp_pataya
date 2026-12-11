<?php

namespace App\Http\Controllers\Finances;

use App\Enums\Permission;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\InvalidJournalException;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Exceptions\Finances\UnbalancedJournalException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\FxRevaluationPostRequest;
use App\Http\Requests\Finances\FxRevaluationReverseRequest;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Closing\Exceptions\RevaluationException;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Closing\RevaluationPreview;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Report\Finance\LedgerReferenceResolver;
use App\Services\Report\Finance\PartyDirectory;
use App\Services\Report\Finance\PartySide;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Halaman Revaluasi Kurs (Finance Fase 6, Requirement 4, Task 6.6): pratinjau revaluasi unrealized FX per periode,
 * posting, riwayat, dan pembalikan manual. Izin `FxRevaluation`: `select` (halaman dan riwayat), `read` (pratinjau
 * rinci), `post` (posting dan pembalikan manual). Izin `post` diperiksa lagi dari peran di database oleh form request
 * dan `FxRevaluationService`; tombol di halaman hanya kemudahan.
 *
 * Tidak ada nilai uang, akun, atau kurs dari request: yang diterima hanya id periode atau revaluasi (diverifikasi
 * server), sidik jari pratinjau, dan alasan (maksimal 1000 karakter). Rincian per dokumen dan pihak (nama pihak, kode
 * dokumen) hanya dikirim bila pengguna tanpa batas cabang; nama pihak juga memerlukan izin `select` modul pihaknya, dan
 * kode dokumen izin `select` modul dokumennya (Sales Invoice atau Purchase Invoice); tanpa izin itu kolomnya kosong
 * (placeholder netral di halaman). Posting dan pembalikan hanya untuk pengguna tanpa batas cabang (U-6-33, disetujui
 * pemilik produk 7 Desember 2026), diperiksa di server; pengguna berbatas cabang hanya melihat ringkasan per jenis pos.
 */
class FxRevaluationController extends Controller {
    private const HISTORY_LIMIT = 50;

    public function __construct(Request $request) {
        parent::__construct($request, FxRevaluation::class);
    }

    protected function enforcePermission(string $method) {
        return match ($method) {
            'postRevaluation', 'reverse' => 'post',
            default                      => parent::enforcePermission($method),
        };
    }

    public function index(Request $request, FxRevaluationService $service, FinanceBranchAccess $branches, PartyDirectory $directory, LedgerReferenceResolver $references): Response {
        Inertia::share(['breadcrumbs' => [['name' => 'finances.fxRevaluation.title']]]);

        $years   = FiscalYear::query()->with('periods')->orderByDesc('start_date')->get();
        $canRead = $this->hasPermission('read');

        $period  = $this->resolveSelected($request->query('period'), $years);
        $preview = $canRead && $period !== null ? $this->previewPayload($service->preview($period), $branches, $directory, $references, PermissionChecker::forUser($request)) : null;

        return Inertia::render('Finances/FxRevaluations/Index', [
            'fiscalYears' => $years->map(fn (FiscalYear $year) => [
                'id'      => $year->id,
                'name'    => $year->name,
                'periods' => $year->periods->map(fn (FiscalPeriod $item) => [
                    'id'         => $item->id,
                    'name'       => $item->name,
                    'start_date' => $item->start_date->toDateString(),
                    'end_date'   => $item->end_date->toDateString(),
                    'status'     => $item->status,
                ])->all(),
            ])->all(),
            'selectedId'      => $period?->id,
            'preview'         => $preview,
            'history'         => $this->history(),
            'canPreview'      => $canRead,
            'canPost'         => $this->hasPermission('post') && $service->mayPost($request->user()),
            'maxReasonLength' => 1000,
        ]);
    }

    public function postRevaluation(FxRevaluationPostRequest $request, FiscalPeriod $fiscalPeriod, FxRevaluationService $service): RedirectResponse {
        try {
            $service->post($fiscalPeriod, $request->user(), $request->validated('fingerprint'));
        } catch (RevaluationException|ClosedPeriodException|InvalidJournalException|UnbalancedJournalException|NoExchangeRateException|DuplicatePostingException $e) {
            throw ValidationException::withMessages(['revaluation' => $e->getMessage()]);
        }

        return back()->with('success', __('finances/fxRevaluation.messages.posted', ['period' => $fiscalPeriod->name]));
    }

    public function reverse(FxRevaluationReverseRequest $request, FxRevaluation $fxRevaluation, FxRevaluationService $service): RedirectResponse {
        try {
            $service->reverse($fxRevaluation, $request->user(), $request->validated('reason'));
        } catch (RevaluationException|ClosedPeriodException|InvalidJournalException|UnbalancedJournalException|DuplicatePostingException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('success', __('finances/fxRevaluation.messages.reversed', ['period' => $fxRevaluation->fiscalPeriod?->name ?? '']));
    }

    /**
     * Periode yang dipilih lewat `?period=`; id yang tidak ada atau bukan teks diabaikan. Tanpa pilihan: periode terbuka
     * paling awal, atau periode terakhir bila tidak ada yang terbuka.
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
    private function previewPayload(RevaluationPreview $preview, FinanceBranchAccess $branches, PartyDirectory $directory, LedgerReferenceResolver $references, PermissionChecker $permissions): array {
        $detail  = $branches->allowedBranchIds() === null;
        $pending = $preview->pending();

        $summary = [];
        foreach ($pending as $position) {
            $key                         = "{$position['kind']}|{$position['currency']}";
            $summary[$key]['kind']       = $position['kind'];
            $summary[$key]['currency']   = $position['currency'];
            $summary[$key]['count']      = ($summary[$key]['count'] ?? 0) + 1;
            $summary[$key]['adjustment'] = (string) BigDecimal::of($summary[$key]['adjustment'] ?? '0')->plus($position['adjustment'])->toScale($preview->minorUnit);
        }
        ksort($summary);

        $accountIds = array_values(array_unique(array_filter([...array_column($pending, 'account_id'), ...array_column($preview->nonRevaluable, 'account_id')])));
        $accounts   = $this->accountLabels($accountIds);
        $names      = $detail ? $this->partyNames($pending, $preview->nonRevaluable, $directory, $permissions) : [];

        $label = fn (?string $id): ?string => $id === null ? null : ($accounts[$id] ?? null);
        // Kode dokumen butuh `select` modul dokumennya (piutang: Sales Invoice, utang: Purchase Invoice), selain aturan cabang.
        $documentVisible = [
            'receivable' => $references->allowed($permissions, SalesInvoice::class, Permission::Select),
            'payable'    => $references->allowed($permissions, PurchaseInvoice::class, Permission::Select),
        ];
        $document = fn (string $kind, ?string $code): ?string => ($documentVisible[$kind] ?? false) ? $code : null;

        return [
            'period'             => ['id' => $preview->period->getKey(), 'name' => $preview->period->name, 'status' => $preview->period->status],
            'as_of'              => $preview->asOf,
            'rate_type'          => $preview->rateType,
            'base_currency'      => $preview->baseCurrency,
            'reverse_on'         => $preview->reverseOn,
            'next_period'        => $preview->nextPeriodName,
            'blockers'           => $preview->blockers,
            'unmapped_roles'     => $preview->unmappedRoles,
            'missing_currencies' => $preview->missingCurrencies,
            'rate_max_age_days'  => $preview->rateMaxAgeDays,
            'rate_dates'         => (object) $preview->rateDates,
            'stale_rates'        => (object) $preview->staleRates(),
            'skipped_advances'   => $preview->skippedAdvances,
            'total_gain'         => $preview->totalGain(),
            'total_loss'         => $preview->totalLoss(),
            'count'              => \count($pending),
            'complete'           => $preview->isComplete(),
            'can_post'           => $preview->canPost(),
            'fingerprint'        => $preview->fingerprint(),
            'summary'            => array_values($summary),
            'detail_visible'     => $detail,
            'positions'          => $detail ? array_map(fn (array $position): array => [
                'key'            => $position['key'],
                'kind'           => $position['kind'],
                'account'        => $label($position['account_id']),
                'party'          => $position['party_id'] === null ? null : ($names[$position['party_type']][$position['party_id']] ?? null),
                'document'       => $document($position['kind'], $position['document_code']),
                'currency'       => $position['currency'],
                'foreign_amount' => $position['foreign_amount'],
                'carrying_base'  => $position['carrying_base'],
                'target_base'    => $position['target_base'],
                'adjustment'     => $position['adjustment'],
                'rate'           => $position['rate'],
                'rate_date'      => $position['rate_date'],
            ], $pending) : null,
            'non_revaluable' => array_map(fn (array $row): array => [
                'kind'     => $row['kind'],
                'reason'   => $row['reason'],
                'count'    => $row['count'],
                'currency' => $row['currency'],
                'account'  => $label($row['account_id']),
                'document' => $detail ? $document($row['kind'], $row['document_code']) : null,
                'party'    => $detail && $row['party_id'] !== null ? ($names[$row['party_type']][$row['party_id']] ?? null) : null,
            ], $preview->nonRevaluable),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function accountLabels(array $ids): array {
        if ($ids === []) {
            return [];
        }

        $labels = [];
        foreach (DB::table('accounts')->whereIn('id', $ids)->get(['id', 'account_number', 'account_name']) as $account) {
            $labels[(string) $account->id] = "{$account->account_number} - {$account->account_name}";
        }

        return $labels;
    }

    /**
     * Nama pihak per jenis; kosong bila pengguna tidak boleh `select` modul pihaknya.
     *
     * @param  list<array<string, string|null>>  $pending
     * @param  list<array<string, mixed>>  $nonRevaluable
     * @return array<string, array<string, string>>
     */
    private function partyNames(array $pending, array $nonRevaluable, PartyDirectory $directory, PermissionChecker $permissions): array {
        $byType = [];
        foreach ([...$pending, ...$nonRevaluable] as $row) {
            if ($row['party_id'] !== null) {
                $byType[$row['party_type']][] = (string) $row['party_id'];
            }
        }

        $names = [];
        foreach ([[Customer::class, PartySide::Receivable], [Supplier::class, PartySide::Payable]] as [$class, $side]) {
            $morph = (new $class)->getMorphClass();
            if (isset($byType[$morph])) {
                $names[$morph] = $directory->names($side, array_values(array_unique($byType[$morph])), $permissions);
            }
        }

        return $names;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function history(): array {
        return FxRevaluation::query()
            ->with(['journal:id,code', 'reversalJournal:id,code', 'createdBy:id,name', 'fiscalPeriod:id,name'])
            ->orderByDesc('as_of_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(fn (FxRevaluation $revaluation): array => [
                'id'         => $revaluation->id,
                'period'     => $revaluation->fiscalPeriod?->name,
                'as_of_date' => $revaluation->as_of_date->toDateString(),
                'status'     => $revaluation->status,
                'reverse_on' => $revaluation->reverse_on?->toDateString(),
                'total_gain' => $revaluation->total_gain,
                'total_loss' => $revaluation->total_loss,
                'journal'    => $revaluation->journal?->code,
                'reversal'   => $revaluation->reversalJournal?->code,
                'created_by' => $revaluation->createdBy?->name,
            ])
            ->all();
    }

    private function hasPermission(string $action): bool {
        try {
            FxRevaluation::_checkPermission($action);
        } catch (HttpException) {
            return false;
        }

        return true;
    }
}
