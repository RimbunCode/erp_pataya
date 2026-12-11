<?php

namespace App\Traits;

use App\Services\Core\Lookup\LookupGuard;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Dokumen finance yang dibatasi menurut cabang milik pengguna lewat `FinanceBranchAccess` (satu titik aturan; Finance
 * Fase 4, tugas lanjutan P3, keputusan pemilik produk 5 Desember 2026), bukan hanya menurut cabang yang dipilih di sesi.
 *
 * Aturan ini DITERAPKAN EKSPLISIT, bukan lewat global scope yang berlaku di semua query: service pelunasan, posting, dan
 * penghitung nilai tertagih membaca dokumen ini untuk menulis dan menjumlah, sehingga global scope akan menggeser hasilnya
 * tanpa tanda. Titik penerapannya:
 *
 * - daftar dan lookup generik (`DataTableScope::constrainToActiveBranch`, `ModelController`, dan scope di bawah);
 * - panel relasi dokumen (`RelationPanelService`);
 * - rincian dan aksi per dokumen (`Controller::guardFinanceBranch`, dengan 404 yang seragam);
 * - aksi service (`FinanceBranchAccess::assertCanActOn`).
 *
 * @mixin Model
 */
trait LimitsFinanceBranch {
    public static function bootLimitsFinanceBranch(): void {
        // Query lookup generik (POST /model by id, select-data, quickList) tidak lewat `dataTable()`; scope ini menutupnya
        // dan hanya aktif di endpoint itu, supaya proses tulis tidak ikut tersaring.
        static::addGlobalScope('finance_branch_lookup', static function (Builder $query): void {
            if (LookupGuard::isActive()) {
                static::constrainFinanceBranch($query);
            }
        });
    }

    /** Penanda yang dibaca penjaga rincian di `Controller` dan titik penerapan lain. */
    public static function financeBranchLimited(): bool {
        return true;
    }

    /**
     * Menyaring query ke cabang yang boleh diakses pengguna (tanpa pembatasan bagi pengguna cabang utama dan proses
     * tanpa pengguna login). Dokumen tanpa cabang hanya terlihat bila tidak ada pembatasan.
     *
     * @param  Builder<Model>  $query
     */
    public static function constrainFinanceBranch(Builder $query): void {
        $column = $query->getModel()->getTable() . '.' . static::getBranchColumn();
        // Opt-in kotak "Faktur" form Payment Entry (`LookupGuard::authorizeAcrossBranches`): cabang yang dapat dijangkau.
        if (LookupGuard::acrossBranchesFor($query->getModel()::class)) {
            app(FinanceBranchAccess::class)->scopeReachable($query, $column);
            if (LookupGuard::acrossBranchesOnlyCreator($query->getModel()::class)) {
                $query->where($query->getModel()->getTable() . '.created_by_id', Auth::id());
            }

            return;
        }

        app(FinanceBranchAccess::class)->scope($query, $column);
    }
}
