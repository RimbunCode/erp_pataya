<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\RendersFinancialStatement;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\CashFlowFilter;
use App\Services\Report\Finance\CashFlowReport;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * Arus Kas (Finance Fase 5, Task 6.2, Requirement 6, 9, dan 11).
 */
class CashFlowReportController extends Controller {
    use RendersFinancialStatement, ResolvesFinanceReport;

    /** Izin dicek manual pada modul sumber (GeneralLedger), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function index(Request $request, ReportFilterStore $filterStore, CashFlowReport $report, FinanceFilterFields $fields): Response {
        $this->authorizeLedgerReport($request);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, CashFlowReport::KEY, CashFlowFilter::REQUEST_KEYS, CashFlowFilter::fromValues(...));

        $result = $report->build($filter, PermissionChecker::forUser($request), CashFlowReport::BANNER_ACCOUNT_LIMIT);
        $kpi    = ['operating', 'investing', 'financing', 'fx_effect', 'unclassified', 'cash_change', 'cash_opening', 'cash_closing'];

        // Pengaruh kurs terhadap kas hanya menjadi KPI bila ada (IAS 7 par. 28).
        if ($result['statement']->total('fx_effect')?->isZero()) {
            $kpi = array_values(array_diff($kpi, ['fx_effect']));
        }

        // "Belum terklasifikasi" hanya menjadi KPI bila memang ada selisih.
        if ($result['statement']->total('unclassified')?->isZero()) {
            $kpi = array_values(array_diff($kpi, ['unclassified']));
        }

        return $this->renderStatement('Report/CashFlow', CashFlowReport::KEY, $values, $filter, $fields->cashFlow($filter), $result, $kpi);
    }
}
