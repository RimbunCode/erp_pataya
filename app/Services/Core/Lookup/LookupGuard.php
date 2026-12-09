<?php

namespace App\Services\Core\Lookup;

use App\Models\Scopes\DataTableScope;
use App\Services\Core\PermissionChecker;
use App\Services\Report\ReportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Penjaga endpoint lookup umum (`ModelController` dan `dashboard.quickList`) untuk model yang memakai
 * `App\Traits\GuardsGenericLookup`.
 *
 * Penolakan 403 hanya memeriksa model yang diminta langsung. Model terjaga juga bisa tercapai lewat relasi (`with`,
 * `select`, filter relasi), jadi global scope model memanggil `constrain()`: tanpa izin tidak ada baris yang keluar,
 * dengan izin baris dibatasi cabang aktif. Di luar endpoint lookup scope ini tidak berbuat apa-apa, supaya proses tulis
 * (posting, pembatalan dokumen) tidak ikut tersaring.
 */
final class LookupGuard {
    private const ATTRIBUTE = 'genericLookup';

    public static function activate(Request $request): void {
        $request->attributes->set(self::ATTRIBUTE, true);
        // Form Request adalah salinan: scope model membaca request milik container.
        request()->attributes->set(self::ATTRIBUTE, true);
    }

    /** Apakah request ini sedang menjalankan endpoint lookup umum (setelah `activate()`). */
    public static function isActive(): bool {
        return request()->attributes->get(self::ATTRIBUTE) === true;
    }

    /**
     * @param  class-string  $model  model yang memakai `GuardsGenericLookup` atau punya `lookupRequiresSelectPermission()`
     */
    public static function allows(Request $request, string $model): bool {
        $permissionModel = \method_exists($model, 'lookupPermissionModel') ? $model::lookupPermissionModel() : $model;

        if (\method_exists($model, 'lookupRejectsOnlyCreator') && $model::lookupRejectsOnlyCreator()) {
            return ReportAccess::canRead($request, $permissionModel);
        }

        return PermissionChecker::forUser($request)->canAction($permissionModel, 'select');
    }

    public static function constrain(Builder $query): void {
        $request = request();
        if ($request->attributes->get(self::ATTRIBUTE) !== true) {
            return;
        }

        if (! self::allows($request, $query->getModel()::class)) {
            $query->whereRaw('1 = 0');

            return;
        }

        DataTableScope::constrainToActiveBranch($query);
    }
}
