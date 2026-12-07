<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Report\Concerns\ResolvesFinanceReport;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\FinanceFilterFields;
use App\Services\Report\Finance\LedgerFilter;
use App\Services\Report\Finance\StatementNode;
use App\Services\Report\Finance\TrialBalanceFilter;
use App\Services\Report\Finance\TrialBalanceReport;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Neraca Saldo (Finance Fase 5, Task 4.1-4.3, Requirement 2.1-2.3, 2.7, 9, dan 11).
 */
class TrialBalanceReportController extends Controller {
    use ResolvesFinanceReport;

    /** Izin dicek manual pada modul sumber (GeneralLedger), bukan pada model view laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, LedgerLineRow::class);
    }

    public function index(Request $request, ReportFilterStore $filterStore, TrialBalanceReport $report, FinanceFilterFields $fields): Response {
        $this->authorizeLedgerReport($request);

        [$values, $filter] = $this->resolveFinanceFilter($request, $filterStore, TrialBalanceReport::KEY, TrialBalanceFilter::REQUEST_KEYS, TrialBalanceFilter::fromValues(...));

        $result    = $report->build($filter, PermissionChecker::forUser($request));
        $statement = $result['statement'];
        $kpi       = [];
        foreach ($statement->totals as $key => $value) {
            $kpi[] = ['key' => $key, 'label' => __("report.finance.trial_balance.kpi.{$key}"), 'value' => $value, 'type' => 'amount'];
        }

        return Inertia::render('Report/TrialBalance', [
            'report'       => ['key' => TrialBalanceReport::KEY, 'name' => __('report.finance.trial_balance.title')],
            'breadcrumbs'  => [['name' => __('report.group')], ['name' => __('report.finance.trial_balance.title')]],
            'filters'      => $filter->toSummary(),
            'filterValues' => $values,
            'filterFields' => $fields->trialBalance(),
            // Parameter tautan ke Buku Besar: rentang, cabang, dan opsi legacy yang sama; penyaring lain dikosongkan.
            'ledgerQuery' => array_replace(array_fill_keys(LedgerFilter::KEYS, ''), array_map('strval', array_intersect_key($values, array_flip(TrialBalanceFilter::KEYS)))),
            'kpi'         => $kpi,
            'rows'        => array_map(fn (StatementNode $node) => [
                'id'          => $node->accountId,
                'parentId'    => $node->parentId,
                'level'       => $node->level,
                'number'      => $node->code,
                'name'        => $node->label,
                'balanceType' => $node->balanceType,
                'hasChildren' => $node->isTotal(),
                'own'         => $node->ownAmounts,
                ...$node->amounts,
            ], $statement->nodes()),
            'totals' => $statement->totals,
            // Kolom jurnal penutup tahun buku (D-4) tampil bila rentang memuatnya.
            'hasClosingEntries' => $statement->hasClosingEntries(),
            'checks'            => $result['checks'],
            'notices'           => $result['notices'],
        ]);
    }
}
