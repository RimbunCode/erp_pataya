<?php

namespace App\Traits;

use App\Services\Core\Lookup\LookupParentScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Baris anak dokumen finance (mis. baris faktur) pada endpoint lookup umum: izin `select` mengikuti dokumen induk
 * (`$parentRelation`), dan barisnya hanya keluar bila induknya lolos batas cabang (`LookupParentScope`). Lihat
 * `GuardsGenericLookup` dan `LookupGuard`.
 *
 * Model pemakai wajib mendeklarasikan `public static $parentRelation` (nama relasi `belongsTo` ke induk).
 *
 * @mixin Model
 */
trait GuardsInvoiceChildLookup {
    use GuardsGenericLookup;

    /**
     * Tanpa entri izin sendiri, jadi mengikuti izin `select` dokumen induk.
     *
     * @return class-string
     */
    public static function lookupPermissionModel(): string {
        return (new static)->{static::$parentRelation}()->getRelated()::class;
    }

    /**
     * Baris anak tidak bisa dibatasi pada pembuat dokumen induknya, jadi izin `select` induk yang hanya mencakup data
     * buatan sendiri tidak cukup (10 Desember 2026, disetujui pemilik produk).
     */
    public static function lookupRejectsOnlyCreator(): bool {
        return true;
    }

    /**
     * Dipanggil `LookupGuard::constrain()` sesudah izin lolos.
     *
     * @param  Builder<Model>  $query
     */
    public static function constrainLookupParent(Builder $query): void {
        LookupParentScope::whereParentVisible($query, static::$parentRelation);
    }
}
