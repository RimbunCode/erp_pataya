<?php

namespace App\Http\Controllers\Report\Concerns;

use App\Services\Report\Finance\PartySide;
use App\Services\Report\ReportAccess;
use Illuminate\Http\Request;

/**
 * Izin halaman laporan pihak (Finance Fase 5, Requirement 11.2): `select` pada modul sumber sisinya (Sales Invoice untuk
 * piutang, Purchase Invoice untuk utang), hanya-pembuat ditolak; cabang diperiksa saat filter dibuat.
 */
trait ResolvesPartyReport {
    protected function authorizePartyReport(Request $request, PartySide $side): void {
        abort_unless(ReportAccess::canRead($request, $side->permissionModel()), 403);
    }
}
