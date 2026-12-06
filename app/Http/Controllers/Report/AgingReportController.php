<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Http\Controllers\Report\Concerns\ResolvesPartyReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\AgingFilter;
use App\Services\Report\Finance\AgingReport;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\Finance\PartySide;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Umur piutang dan utang (Finance Fase 5, Task 7.2, Requirement 7, 9, dan 11). Sisi laporan berasal dari rute, bukan
 * dari request; dari request hanya dibaca kunci filter dan nomor halaman.
 */
class AgingReportController extends Controller {
    use ResolvesFinanceReport, ResolvesPartyReport;

    /** Izin dicek manual pada modul sumber (Sales/Purchase Invoice), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function receivable(Request $request, ReportFilterStore $filterStore, AgingReport $report, FinanceFilterFields $fields): Response {
        return $this->aging(PartySide::Receivable, $request, $filterStore, $report, $fields);
    }

    public function payable(Request $request, ReportFilterStore $filterStore, AgingReport $report, FinanceFilterFields $fields): Response {
        return $this->aging(PartySide::Payable, $request, $filterStore, $report, $fields);
    }

    private function aging(PartySide $side, Request $request, ReportFilterStore $filterStore, AgingReport $report, FinanceFilterFields $fields): Response {
        $this->authorizePartyReport($request, $side);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, $side->agingKey(), AgingFilter::KEYS, AgingFilter::fromValues(...));

        // Dibatasi agar offset tidak melampaui bilangan bulat.
        $page = $request->query('page');
        $page = min(max(1, \is_string($page) ? (int) $page : 1), 1_000_000);
        $name = __("report.finance.{$side->agingKey()}.title");

        return Inertia::render('Report/Aging', [
            'report'       => ['key' => $side->agingKey(), 'name' => $name],
            'breadcrumbs'  => [['name' => __('report.group')], ['name' => $name]],
            'filters'      => $filter->toSummary(),
            'filterValues' => $values,
            'filterFields' => $fields->aging($filter),
            ...$report->build($filter, $side, PermissionChecker::forUser($request), $page),
        ]);
    }
}
