<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\Finance\GeneralLedgerReport;
use App\Services\Report\Finance\LedgerFilter;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Buku Besar (Finance Fase 5, Task 4.2-4.3, Requirement 2.4-2.7, 9, 11, dan 12.2). Dari request hanya dibaca kunci
 * filter dan nomor halaman; urutan, kolom, relasi, dan ukuran halaman tidak dapat diatur dari luar.
 */
class GeneralLedgerDetailReportController extends Controller {
    use ResolvesFinanceReport;

    /** Izin dicek manual pada modul sumber (GeneralLedger), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function index(Request $request, ReportFilterStore $filterStore, GeneralLedgerReport $report, FinanceFilterFields $fields): Response {
        $this->authorizeLedgerReport($request);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, GeneralLedgerReport::KEY, LedgerFilter::KEYS, LedgerFilter::fromValues(...));

        $permissions = PermissionChecker::forUser($request);
        // Dibatasi agar offset tidak melampaui bilangan bulat.
        $page   = min(max(1, (int) $request->query('page', '1')), 1_000_000);
        $result = $report->page($filter, $page, $permissions);

        return Inertia::render('Report/GeneralLedgerDetail', [
            'report'       => ['key' => GeneralLedgerReport::KEY, 'name' => __('report.finance.general_ledger.title')],
            'breadcrumbs'  => [['name' => __('report.group')], ['name' => __('report.finance.general_ledger.title')]],
            'filters'      => $filter->toSummary(),
            'filterValues' => $values,
            'filterFields' => $fields->ledger($filter, $values, $permissions),
            ...$result,
        ]);
    }
}
