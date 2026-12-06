<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\Finance\TaxSummaryFilter;
use App\Services\Report\Finance\TaxSummaryReport;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rekap Pajak per masa pajak (Finance Fase 5, Task 8.1, Requirement 8, 9, dan 11): rekap internal PPN keluaran/masukan dan
 * pajak lain dari buku besar, bukan pengganti SPT atau e-Faktur. Dari request hanya dibaca kunci filter.
 */
class TaxSummaryReportController extends Controller {
    use ResolvesFinanceReport;

    /** Izin dicek manual pada modul sumber (GeneralLedger), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function index(Request $request, ReportFilterStore $filterStore, TaxSummaryReport $report, FinanceFilterFields $fields): Response {
        $this->authorizeLedgerReport($request);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, TaxSummaryReport::KEY, TaxSummaryFilter::KEYS, TaxSummaryFilter::fromValues(...));

        $name = __('report.finance.tax_summary.title');

        return Inertia::render('Report/TaxSummary', [
            'report'       => ['key' => TaxSummaryReport::KEY, 'name' => $name],
            'breadcrumbs'  => [['name' => __('report.group')], ['name' => $name]],
            'filters'      => $filter->toSummary(),
            'filterValues' => $values,
            'filterFields' => $fields->taxSummary($filter),
            ...$report->build($filter, PermissionChecker::forUser($request)),
        ]);
    }
}
