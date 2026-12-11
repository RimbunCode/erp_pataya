<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Report\Finance\FinanceConsistencyChecker;
use App\Services\Report\ReportAccess;
use App\Services\Report\ReportCatalog;
use App\Services\Report\ReportIssueReporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Endpoint tombol "Laporkan masalah ini" pada banner ketidakcocokan KPI dan pemeriksaan laporan keuangan.
 * Hanya untuk pengguna yang boleh membaca laporan yang dilaporkan (izin pada modul sumbernya, sama dengan
 * halaman laporannya).
 */
class ReportIssueController extends Controller {
    public function store(Request $request, ReportIssueReporter $reporter, ReportCatalog $catalog): RedirectResponse|JsonResponse {
        // Laporan dikenali lewat kunci `ReportCatalog` dan label filter dibatasi ke
        // himpunan yang memang dikenal aplikasi: deskripsi Ticket dibaca tim IT sebagai
        // keterangan resmi, jadi pelapor tidak boleh mengarang nama laporan atau label
        // filter di dalamnya.
        $filterLabels = array_values(__('report.filter'));

        $validated = $request->validate([
            'report'     => ['required', 'string', Rule::in(array_keys($catalog->all()))],
            'kpi_rows'   => ['required', 'integer', 'min:0'],
            'table_rows' => ['required', 'integer', 'min:0'],
            'filter'     => ['nullable', 'array:' . implode(',', $filterLabels)],
            'filter.*'   => ['string', 'max:500'],
            // Pemeriksaan konsistensi laporan keuangan yang gagal; hanya kunci yang dikenal.
            'check' => ['nullable', 'string', Rule::in(FinanceConsistencyChecker::KEYS)],
            // Dibatasi ke URL http(s) supaya skema seperti javascript: tidak pernah
            // tersimpan di deskripsi Ticket yang nanti ditampilkan sebagai tautan.
            'url' => ['required', 'string', 'max:2048', 'url', 'starts_with:http://,https://'],
        ]);

        $definition = $catalog->find($validated['report']);
        abort_unless(ReportAccess::canRead($request, $definition->permissionModel), 403);
        // Pencocokan akun kontrol pada umur piutang/utang hanya ada bagi yang boleh melihat Buku Besar (U-5-30).
        abort_if(($validated['check'] ?? null) === FinanceConsistencyChecker::AGING_CONTROL && ! ReportAccess::canRead($request, GeneralLedger::class), 403);

        // Pemeriksaan Rekap Pajak yang bersumber dari dokumen hanya ada bagi yang boleh membaca fakturnya (U-5-38).
        $check = $validated['check'] ?? null;
        abort_if($check === FinanceConsistencyChecker::TAX_BREAKDOWN
            && ! ReportAccess::canRead($request, SalesInvoice::class) && ! ReportAccess::canRead($request, PurchaseInvoice::class), 403);
        abort_if($check === FinanceConsistencyChecker::TAX_FAKTUR && ! ReportAccess::canRead($request, SalesInvoice::class), 403);
        abort_if($check === FinanceConsistencyChecker::TAX_FAKTUR_INPUT && ! ReportAccess::canRead($request, PurchaseInvoice::class), 403);

        $ticket = $reporter->report(
            reportName: $definition->title,
            filterSummary: $validated['filter'] ?? [],
            kpiRows: (int) $validated['kpi_rows'],
            tableRows: (int) $validated['table_rows'],
            url: $validated['url'],
            failedCheck: $validated['check'] ?? null,
        );

        if ($request->expectsJson()) {
            return response()->json(['ticketCode' => $ticket->code], 201);
        }

        return back()->with('reportIssueTicket', $ticket->code);
    }
}
