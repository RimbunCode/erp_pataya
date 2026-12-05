<?php

namespace App\Http\Controllers\Report\Concerns;

use App\Services\Report\Finance\FinanceReportFilter;
use App\Services\Report\Finance\LedgerFilter;
use App\Services\Report\Finance\StatementLine;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Props halaman Laba Rugi dan Neraca (Finance Fase 5, Task 5.3, Requirement 11.1 dan 11.3).
 */
trait RendersFinancialStatement {
    /**
     * @param  array<string, string|null>  $values  nilai filter tersimpan
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $result  keluaran `build()` laporan
     * @param  list<string>  $kpiKeys  kunci total yang menjadi KPI
     */
    protected function renderStatement(
        string $component,
        string $report,
        array $values,
        FinanceReportFilter $filter,
        array $fields,
        array $result,
        array $kpiKeys,
    ): Response {
        $statement = $result['statement'];
        $title     = __("report.finance.{$report}.title");

        $kpi = [];
        foreach ($kpiKeys as $key) {
            $value = $statement->total($key);
            if ($value !== null) {
                $kpi[] = ['key' => $key, 'label' => __("report.finance.{$report}.kpi.{$key}"), 'value' => (string) $value, 'type' => 'amount'];
            }
        }

        // Parameter tautan ke Buku Besar: rentang, cabang, dan opsi legacy laporan; penyaring lain dikosongkan.
        $ledgerQuery = array_replace(array_fill_keys(LedgerFilter::KEYS, ''), [
            'date_from'      => (string) $filter->range()->from,
            'date_to'        => (string) $filter->range()->to,
            'branch_id'      => (string) $filter->branchId(),
            'include_legacy' => $filter->includeLegacyUnbalanced() ? '' : '0',
        ]);

        return Inertia::render($component, [
            'report'       => ['key' => $report, 'name' => $title],
            'breadcrumbs'  => [['name' => __('report.group')], ['name' => $title]],
            'filters'      => $filter->toSummary(),
            'filterValues' => $values,
            'filterFields' => $fields,
            'columns'      => $result['columns'],
            'kpi'          => $kpi,
            'rows'         => array_map(fn (StatementLine $line) => $line->toArray(), $statement->lines),
            'ledgerQuery'  => $ledgerQuery,
            'checks'       => $result['checks'],
            'notices'      => $result['notices'],
        ]);
    }
}
