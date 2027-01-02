<?php

namespace App\Services\Core\Connection;

use App\Enums\Permission;
use App\Models\Model;
use App\Services\Core\BranchAccess;
use App\Services\Core\PermissionChecker;
use App\Services\Core\SchemaColumnCache;
use App\Traits\ScopesLookupToParentBranch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Dokumen terhubung di sidebar selalu disebut; yang ditentukan di sini hanya apakah tautannya bisa dibuka pengguna
 * (keputusan pemilik produk 2 Januari 2027). Penjaga sebenarnya tetap di halaman dokumennya.
 */
class ConnectionAccess {
    /**
     * Id yang rinciannya bisa dibuka: izin baca (termasuk hanya-milik-sendiri) dan cabang yang boleh dipakai pengguna.
     * Cabang lain yang boleh dipakai tetap bisa dibuka lewat halaman konfirmasi pindah cabang.
     *
     * @param  class-string<Model>  $class
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function openableIds(string $class, array $ids): array {
        $user = Auth::user();
        if ($user === null) {
            return [];
        }

        $table = (new $class)->getTable();
        // Baris anak (mis. tugas perawatan) tidak punya izin dan cabang sendiri: rinciannya dijaga lewat dokumen induknya.
        if (\in_array(ScopesLookupToParentBranch::class, class_uses_recursive($class), true)) {
            $parent  = (new $class)->{$class::$parentRelation}();
            $parents = DB::table($table)->whereIn('id', $ids)->whereNull('deleted_at')->pluck($parent->getForeignKeyName(), 'id');
            $open    = $this->openableIds($parent->getRelated()::class, $parents->filter()->unique()->values()->all());

            return $parents->filter(fn (?string $id): bool => \in_array($id, $open, true))->keys()->all();
        }

        $query = DB::table($table)->whereIn('id', $ids)
            ->when(SchemaColumnCache::hasColumn($table, 'deleted_at'), fn ($rows) => $rows->whereNull('deleted_at'));
        if (! (method_exists($class, 'ignoresPermission') && $class::ignoresPermission())) {
            $permissions = PermissionChecker::forUser(request());
            if (! $permissions->can($class, Permission::Read)) {
                return [];
            }
            if ($permissions->isOnlyCreator($class, Permission::Read)) {
                if (! SchemaColumnCache::hasColumn($table, 'created_by_id')) {
                    return [];
                }
                $query->where('created_by_id', $user->getKey());
            }
        }

        if (! BranchAccess::isDocumentGuarded($class) || BranchAccess::isMainBranchUser($user)) {
            return $query->pluck('id')->all();
        }

        $withoutBranch = method_exists($class, 'branchFilterIncludesUnassigned') && $class::branchFilterIncludesUnassigned();
        $usable        = BranchAccess::ownedEnabledBranchIds($user);

        return $query->pluck($class::getBranchColumn(), 'id')
            ->filter(fn (?string $branchId): bool => $branchId === null ? $withoutBranch : \in_array($branchId, $usable, true))
            ->keys()
            ->all();
    }
}
