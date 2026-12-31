<?php

namespace App\Traits;

use App\Models\Scopes\DataTableScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Baris laporan mengikuti Aturan Cabang butir 1 (cabang aktif; cabang utama melihat semua), juga bagi pengguna cabang
 * utama yang sedang memilih cabang lain. Dipasang sebagai global scope supaya tabel, KPI, grafik, ekspor, dashboard, dan
 * lookup memakai satu aturan. View-nya wajib memuat `branch_id`.
 */
trait ScopesReportRowsByBranch {
    public static function bootScopesReportRowsByBranch(): void {
        static::addGlobalScope('report_branch', static fn (Builder $query) => DataTableScope::constrainToActiveBranch($query));
    }

    public static function getBranchColumn(): string {
        return 'branch_id';
    }
}
