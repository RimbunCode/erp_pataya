<?php

namespace App\Traits;

use App\Services\Core\Lookup\LookupGuard;
use Illuminate\Database\Eloquent\Builder;

/**
 * Model yang barisnya hanya boleh keluar dari endpoint lookup umum bila pengguna punya izin `select`, dan dibatasi
 * cabang aktif bila model punya `getBranchColumn()`. Lihat `LookupGuard`.
 */
trait GuardsGenericLookup {
    public static function bootGuardsGenericLookup(): void {
        static::addGlobalScope('lookup_guard', static fn (Builder $query) => LookupGuard::constrain($query));
    }

    public static function lookupRequiresSelectPermission(): bool {
        return true;
    }

    /**
     * Model yang izinnya dipakai; ditimpa oleh model tanpa entri izin sendiri.
     *
     * @return class-string
     */
    public static function lookupPermissionModel(): string {
        return static::class;
    }

    /**
     * True bila izin `select` yang hanya `only_creator` membatasi baris ke dokumen buatan pengguna (kolom `created_by_id`),
     * bukan membuka semua baris. Bawaannya false (perilaku lama); dokumen finance yang punya kolom pembuat memilihnya.
     */
    public static function lookupHonorsOnlyCreator(): bool {
        return false;
    }

    /** True bila izin yang hanya `only_creator` tidak cukup (aturan `ReportAccess`). */
    public static function lookupRejectsOnlyCreator(): bool {
        return false;
    }
}
