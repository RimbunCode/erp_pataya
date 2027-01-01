<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\Report\StockBalanceRow;
use App\Services\Report\Finance\FinanceReportExport;
use App\Services\Report\ReportAccess;
use App\Services\Report\ReportCatalog;
use App\Services\Report\ReportExporter;
use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoint unduh PDF dan CSV untuk seluruh laporan (spec modul-laporan, Req 7). Izin dicek pada
 * modul sumber setiap laporan, sama seperti halaman laporannya (Req 6.2).
 */
class ReportExportController extends Controller {
    /** Izin dicek manual pada modul sumber tiap laporan. */
    protected bool $ignorePermission = true;

    public function __construct(Request $request) {
        parent::__construct($request, StockBalanceRow::class);
    }

    public function export(
        Request $request,
        string $report,
        string $format,
        ReportCatalog $catalog,
        ReportFilterStore $filterStore,
        ReportExporter $exporter,
    ): Response {
        $definition = $catalog->find($report) ?? abort(404);

        if (! in_array($format, ['pdf', 'csv'], true)) {
            abort(404);
        }

        if (! ReportAccess::canRead($request, $definition->permissionModel)) {
            abort(403);
        }

        $values = $filterStore->resolve($request, $definition->key, $definition->filterKeys);
        try {
            $filter = ($definition->makeFilter)($values);
        } catch (ValidationException $e) {
            // Sama dengan halamannya: filter yang ditolak tidak disimpan, supaya halaman tidak gagal sesudahnya.
            $filterStore->forget($request, $definition->key);

            throw $e;
        }

        if ($definition->download !== null) {
            return ($definition->download)($filter, $format, $definition);
        }

        // Ekspor mengikuti filter dan urutan tabel di layar (pola ERP lazim, 31 Desember 2026).
        $rows = $definition->rows($filter, $request);
        if ($format === 'pdf' && $rows->count() > FinanceReportExport::MAX_PDF_ROWS) {
            throw ValidationException::withMessages(['export' => __('report.finance.export.pdf_too_large', ['limit' => FinanceReportExport::MAX_PDF_ROWS])]);
        }
        $summary = $filter->toSummary();
        $saved   = $definition->tableFilter($request);
        if ($saved !== null && ! empty($saved->filter)) {
            // Angka ringkasan dihitung dari baris yang benar-benar diekspor.
            $values                                    = ($definition->recount)($rows);
            $summary[__('report.export.table_filter')] = __('report.export.table_filter_applied');
        } else {
            $values = ($definition->kpi)($filter)->values;
        }
        $kpiValues = [];
        foreach ($definition->kpiLabels as $key => $label) {
            if (array_key_exists($key, $values)) {
                $kpiValues[$label] = $values[$key];
            }
        }

        if ($format === 'csv') {
            return response($exporter->csv($definition, $summary, $kpiValues, $rows), 200, [
                'Content-Type'        => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $exporter->filename($definition, 'csv') . '"',
            ]);
        }

        return response($exporter->pdf($definition, $summary, $kpiValues, $rows), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $exporter->filename($definition, 'pdf') . '"',
        ]);
    }
}
