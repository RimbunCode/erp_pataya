<?php

namespace App\Services\Core\Lookup;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Report\ReportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Penjaga endpoint lookup umum (`ModelController` dan `dashboard.quickList`) untuk model yang memakai
 * `App\Traits\GuardsGenericLookup`.
 *
 * Penolakan 403 hanya memeriksa model yang diminta langsung. Model terjaga juga bisa tercapai lewat relasi (`with`,
 * `select`, filter relasi), jadi global scope model memanggil `constrain()`: tanpa izin tidak ada baris yang keluar,
 * dengan izin baris dibatasi cabang aktif. Model anak dokumen finance (baris faktur, jadwal pembayaran) memakai izin dan
 * cabang dokumen induknya (`constrainLookupParent()`, lihat `LookupParentScope`). Di luar endpoint lookup scope ini tidak berbuat apa-apa, supaya proses tulis
 * (posting, pembatalan dokumen) tidak ikut tersaring.
 */
final class LookupGuard {
    private const ATTRIBUTE = 'genericLookup';

    /** Atribut request: kelas faktur yang boleh dicari lintas cabang yang dapat dijangkau (kotak "Faktur" form Payment Entry). */
    private const ACROSS_BRANCHES = 'acrossBranchesLookup';

    /** Faktur yang mendukung opt-in `includeGlobalBranch` lintas cabang yang dapat dijangkau. */
    private const ACROSS_BRANCHES_MODELS = [SalesInvoice::class, PurchaseInvoice::class];

    public static function activate(Request $request): void {
        $request->attributes->set(self::ATTRIBUTE, true);
        // Form Request adalah salinan: scope model membaca request milik container.
        request()->attributes->set(self::ATTRIBUTE, true);
        // Setiap lookup memulai dari keadaan bersih: opt-in lintas cabang hanya sah setelah `authorizeAcrossBranches()`.
        $request->attributes->set(self::ACROSS_BRANCHES, null);
        request()->attributes->set(self::ACROSS_BRANCHES, null);
    }

    /**
     * Opt-in form Payment Entry (keputusan pemilik produk 11 Desember 2026): lookup Sales Invoice atau Purchase Invoice yang
     * meminta `includeGlobalBranch` mencari di semua cabang yang dapat dijangkau pengguna (`FinanceBranchAccess`), bukan
     * hanya cabang aktif, sama dengan daftar alokasi dan jalur simpan. Hanya untuk model yang diminta langsung dan dua
     * jenis faktur itu; model lain mengabaikannya. Faktur adalah model terjaga (`GuardsGenericLookup`): tanpa izin `select`
     * permintaan sudah dijawab 403 sebelum opt-in dinilai, dan bila izinnya "hanya milik sendiri" hasilnya hanya dokumen
     * buatan pengguna (`constrain()`). Pemeriksaan izin di sini cadangan berlapis: tanpa izin opt-in tidak berlaku. Himpunan
     * cabangnya tidak pernah melampaui cabang milik pengguna (atau semua cabang bagi pengguna cabang utama).
     */
    public static function authorizeAcrossBranches(Request $request, string $model): void {
        $allowed = $request->boolean('includeGlobalBranch') && \in_array($model, self::ACROSS_BRANCHES_MODELS, true)
            && $request->input('model') === $model && $request->user() !== null;
        $value = $allowed && FinancePermission::onlyCreator($model, 'select') !== null ? $model : null;
        $request->attributes->set(self::ACROSS_BRANCHES, $value);
        request()->attributes->set(self::ACROSS_BRANCHES, $value);
    }

    /** Apakah query faktur ini memakai aturan "dapat menjangkau" (opt-in sah pada request lookup ini yang aktif). */
    public static function acrossBranchesFor(string $model): bool {
        return self::isActive() && request()->attributes->get(self::ACROSS_BRANCHES) === $model;
    }

    /** Apakah request ini sedang menjalankan endpoint lookup umum (setelah `activate()`). */
    public static function isActive(): bool {
        return request()->attributes->get(self::ATTRIBUTE) === true;
    }

    /**
     * @param  class-string  $model  model yang memakai `GuardsGenericLookup` atau punya `lookupRequiresSelectPermission()`
     */
    public static function allows(Request $request, string $model): bool {
        // Model anak berinduk beragam (mis. jadwal pembayaran): cukup izin `select` atas salah satu jenis induknya (izin
        // hanya-pembuat tidak dihitung bila modelnya menolaknya); baris per jenis disaring oleh `constrainLookupParent()`.
        if (\method_exists($model, 'lookupPermissionModels')) {
            $checker            = PermissionChecker::forUser($request);
            $rejectsOnlyCreator = \method_exists($model, 'lookupRejectsOnlyCreator') && $model::lookupRejectsOnlyCreator();
            foreach ($model::lookupPermissionModels() as $parent) {
                if ($rejectsOnlyCreator ? ReportAccess::allows($checker, $parent) : $checker->canAction($parent, 'select')) {
                    return true;
                }
            }

            return false;
        }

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

        $model = $query->getModel();
        // Dokumen finance yang izinnya "hanya milik sendiri": hanya dokumen buatan pengguna (pemilih faktur, butir E(3)).
        if (\method_exists($model, 'lookupHonorsOnlyCreator') && $model::lookupHonorsOnlyCreator()
            && FinancePermission::onlyCreator($model::lookupPermissionModel(), 'select') === true) {
            $query->where($model->getTable() . '.created_by_id', Auth::id());
        }

        // Model anak: baris hanya keluar bila dokumen induknya juga boleh dilihat (izin per jenis induk dan cabang).
        if (\method_exists($model, 'constrainLookupParent')) {
            $model::constrainLookupParent($query);
        }
    }
}
