<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\RendersFinancialStatement;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\Finance\IncomeStatementFilter;
use App\Services\Report\Finance\IncomeStatementReport;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * Laba Rugi (Finance Fase 5, Task 5.1 dan 5.3, Requirement 4, 9, dan 11).
 */
class IncomeStatementReportController extends Controller {
    use RendersFinancialStatement, ResolvesFinanceReport;

    /** Izin dicek manual pada modul sumber (GeneralLedger), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function index(Request $request, ReportFilterStore $filterStore, IncomeStatementReport $report, FinanceFilterFields $fields): Response {
        $this->authorizeLedgerReport($request);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, IncomeStatementReport::KEY, IncomeStatementFilter::REQUEST_KEYS, IncomeStatementFilter::fromValues(...));

        $result = $report->build($filter, PermissionChecker::forUser($request));
        $kpi    = ['revenue', 'cogs', 'gross_profit', 'expense', 'unclassified', 'net_profit'];

        // "Belum terklasifikasi" hanya menjadi KPI bila memang ada barisnya.
        if ($result['statement']->total('unclassified')?->isZero()) {
            $kpi = array_values(array_diff($kpi, ['unclassified']));
        }

        return $this->renderStatement('Report/IncomeStatement', IncomeStatementReport::KEY, $values, $filter, $fields->incomeStatement($filter), $result, $kpi);
    }
}
