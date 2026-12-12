<?php

namespace App\Traits;

use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\Lookup\LookupParentScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Baris anak dokumen ber-cabang di luar finance (baris pesanan, penerimaan, dst.) pada endpoint lookup umum (SEC-10,
 * keputusan pemilik produk 12 Desember 2026): barisnya hanya keluar bila dokumen induknya (`$parentRelation`) lolos
 * batas cabang yang sama dengan listing (`LookupParentScope`). Hanya aktif di endpoint lookup (`LookupGuard`), supaya
 * proses tulis dan relasi biasa tidak ikut tersaring. Izin `select` tidak diubah (tidak seperti `GuardsInvoiceChildLookup`).
 */
trait ScopesLookupToParentBranch {
    public static function bootScopesLookupToParentBranch(): void {
        static::addGlobalScope('lookup_parent_branch', static function (Builder $query): void {
            if (LookupGuard::isActive()) {
                LookupParentScope::whereParentVisible($query, static::$parentRelation);
            }
        });
    }
}
