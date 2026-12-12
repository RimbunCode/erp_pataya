<?php

namespace App\Services\Core\Lookup;

use App\Models\Scopes\DataTableScope;
use App\Services\Core\BranchAccess;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Batas cabang untuk model anak (baris faktur, jadwal pembayaran) pada endpoint lookup umum: baris anak hanya keluar
 * bila dokumen induknya juga boleh dilihat pengguna. Aturannya diambil dari induk, bukan disalin: induk disaring dengan
 * aturan cabang listing (`DataTableScope::constrainToActiveBranch`, yang sudah memuat `FinanceBranchAccess`) ditambah
 * global scope induk sendiri.
 *
 * Pengguna cabang utama dan proses tanpa pengguna login tidak dibatasi (sama dengan `FinanceBranchAccess`), sehingga
 * tidak ada subquery tambahan bagi mereka. Induk yang dihapus lunak tetap dihitung: nilai relasi tersimpan harus tetap
 * terbaca, dan yang dibatasi hanya cabangnya.
 */
final class LookupParentScope {
    /** Apakah pengguna ini dibatasi cabang (null pada `allowedBranchIds()` berarti semua cabang). */
    public static function isRestricted(): bool {
        return app(FinanceBranchAccess::class)->allowedBranchIds() !== null;
    }

    /**
     * Saring query induk (di dalam `whereHas`) menurut aturan cabang listing.
     *
     * @param  Builder<Model>  $parent
     */
    public static function constrainParent(Builder $parent): void {
        $parent->withoutGlobalScope(SoftDeletingScope::class);
        DataTableScope::constrainToActiveBranch($parent);
    }

    /**
     * Baris anak hanya yang induknya (relasi `$relation`) lolos aturan cabang.
     *
     * @param  Builder<Model>  $query
     */
    public static function whereParentVisible(Builder $query, string $relation): void {
        if (! self::isRestricted()) {
            return;
        }

        // Induk tanpa kolom cabang (mis. skema yang belum memuatnya) tidak punya batas cabang untuk diturunkan ke baris anak.
        $parentModel = $query->getModel()->{$relation}()->getRelated();
        if (! BranchAccess::isDocumentGuarded($parentModel::class)) {
            return;
        }

        $query->whereHas($relation, fn (Builder $parent) => self::constrainParent($parent));
    }
}
