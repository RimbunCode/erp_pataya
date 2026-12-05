<?php

namespace App\Http\Controllers\Report\Concerns;

use App\Models\Finances\GeneralLedger;
use App\Services\Report\Finance\FinanceReportFilter;
use App\Services\Report\ReportAccess;
use App\Services\Report\ReportFilterStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Izin dan filter halaman laporan buku besar (Finance Fase 5, Requirement 11.2). Modul sumbernya `GeneralLedger`, sama
 * dengan penjaga lookup `LedgerLineRow` dan entri `ReportCatalog`; cabang diperiksa saat filter dibuat.
 */
trait ResolvesFinanceReport {
    protected function authorizeLedgerReport(Request $request): void {
        abort_unless(ReportAccess::canRead($request, GeneralLedger::class), 403);
    }

    /**
     * Nilai filter yang tidak sah dibuang dari sesi sebelum ditolak, supaya halaman tidak terus gagal pada kunjungan
     * berikutnya.
     *
     * @template TFilter of FinanceReportFilter
     *
     * @param  list<string>  $keys
     * @param  Closure(array<string, string|null>): TFilter  $make
     * @return array{0: array<string, string|null>, 1: TFilter}
     */
    protected function resolveFinanceFilter(Request $request, ReportFilterStore $store, string $report, array $keys, Closure $make): array {
        $values = $store->resolve($request, $report, $keys);

        try {
            return [$values, $make($values)];
        } catch (ValidationException $e) {
            $store->forget($request, $report);

            throw $e;
        }
    }
}
