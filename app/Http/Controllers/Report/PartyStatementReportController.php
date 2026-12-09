<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Http\Controllers\Report\Concerns\ResolvesPartyReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\FinanceBranchScope;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\Finance\PartyDirectory;
use App\Services\Report\Finance\PartySearch;
use App\Services\Report\Finance\PartySide;
use App\Services\Report\Finance\PartyStatementFilter;
use App\Services\Report\Finance\PartyStatementReport;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Buku besar pelanggan dan pemasok (Finance Fase 5, Task 7.2, Requirement 7.5-7.6, 9, dan 11). Jenis pihak berasal dari
 * rute; dari request hanya dibaca kunci filter dan nomor halaman.
 */
class PartyStatementReportController extends Controller {
    use ResolvesFinanceReport, ResolvesPartyReport;

    /** Izin dicek manual pada modul sumber (Sales/Purchase Invoice), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function customer(Request $request, ReportFilterStore $filterStore, PartyStatementReport $report, FinanceFilterFields $fields): Response {
        return $this->statement(PartySide::Receivable, $request, $filterStore, $report, $fields);
    }

    public function supplier(Request $request, ReportFilterStore $filterStore, PartyStatementReport $report, FinanceFilterFields $fields): Response {
        return $this->statement(PartySide::Payable, $request, $filterStore, $report, $fields);
    }

    public function customerParties(Request $request, PartySearch $search, FinanceBranchScope $branches): JsonResponse {
        return $this->searchParties(PartySide::Receivable, $request, $search, $branches);
    }

    public function supplierParties(Request $request, PartySearch $search, FinanceBranchScope $branches): JsonResponse {
        return $this->searchParties(PartySide::Payable, $request, $search, $branches);
    }

    /**
     * Pencarian pihak untuk isian filter (U-5-37). Izin laporan, izin `select` modul pihak, dan batas cabang sama dengan
     * halamannya; semua penolakan berupa 403 yang seragam.
     */
    private function searchParties(PartySide $side, Request $request, PartySearch $search, FinanceBranchScope $branches): JsonResponse {
        $this->authorizePartyReport($request, $side);
        $permissions = PermissionChecker::forUser($request);
        abort_unless(app(PartyDirectory::class)->canName($side, $permissions), 403);

        $input = $request->validate([
            'q'         => ['nullable', 'string', 'max:' . PartySearch::MAX_KEYWORD_LENGTH],
            'branch_id' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $search->search(
            $side,
            $input['q'] ?? null,
            $branches->resolve(($input['branch_id'] ?? '') === '' ? null : $input['branch_id']),
            $permissions,
        );

        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }

    private function statement(PartySide $side, Request $request, ReportFilterStore $filterStore, PartyStatementReport $report, FinanceFilterFields $fields): Response {
        $this->authorizePartyReport($request, $side);

        $permissions = PermissionChecker::forUser($request);

        [$values, $filter] = $this->resolveFinanceFilter(
            $request,
            $filterStore,
            $side->statementKey(),
            PartyStatementFilter::KEYS,
            fn (array $values) => PartyStatementFilter::fromValues($values, $side, $permissions),
        );

        // Dibatasi agar offset tidak melampaui bilangan bulat.
        $page = $request->query('page');
        $page = min(max(1, \is_string($page) ? (int) $page : 1), 1_000_000);
        $name = __("report.finance.{$side->statementKey()}.title");

        return Inertia::render('Report/PartyStatement', [
            'report'       => ['key' => $side->statementKey(), 'name' => $name],
            'side'         => $side->value,
            'breadcrumbs'  => [['name' => __('report.group')], ['name' => $name]],
            'filters'      => $filter->toSummary(),
            'filterValues' => $values,
            'filterFields' => $fields->partyStatement($filter, $permissions),
            ...$report->page($filter, $page, $permissions),
        ]);
    }
}
