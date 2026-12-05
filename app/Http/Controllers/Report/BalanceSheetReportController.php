<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\RendersFinancialStatement;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\BalanceSheetFilter;
use App\Services\Report\Finance\BalanceSheetReport;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * Neraca (Finance Fase 5, Task 5.2-5.3, Requirement 5, 9, dan 11).
 */
class BalanceSheetReportController extends Controller {
    use RendersFinancialStatement, ResolvesFinanceReport;

    /** Izin dicek manual pada modul sumber (GeneralLedger), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function index(Request $request, ReportFilterStore $filterStore, BalanceSheetReport $report, FinanceFilterFields $fields): Response {
        $this->authorizeLedgerReport($request);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, BalanceSheetReport::KEY, BalanceSheetFilter::REQUEST_KEYS, BalanceSheetFilter::fromValues(...));

        $result = $report->build($filter, PermissionChecker::forUser($request));

        return $this->renderStatement('Report/BalanceSheet', BalanceSheetReport::KEY, $values, $filter, $fields->balanceSheet($filter), $result, ['assets', 'liabilities', 'equity', 'difference']);
    }
}
