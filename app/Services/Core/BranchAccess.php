<?php

namespace App\Services\Core;

use App\Models\Core\Branch;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cabang yang boleh dipakai pengguna sebagai cabang aktif dan cabang bawaan (keputusan pemilik produk 5 Desember 2026,
 * SEC-5, SEC-8, SEC-9, SEC-11).
 *
 * "Milik pengguna" berarti terdaftar di pivot `user_branch`; `default_branch_id` bukan bukti kepemilikan karena nilainya
 * bisa berasal dari data lama atau pernah diubah pengguna lewat profilnya. "Cabang perusahaan" berarti bukan alamat
 * pelanggan/pemasok dan belum dihapus. "Pengguna cabang utama" berarti terafiliasi ke cabang PERUSAHAAN `is_main_branch`.
 */
final class BranchAccess {
    public static function isMainBranchUser(User $user): bool {
        return BranchScopeCache::userIsMainBranch(
            $user->getKey(),
            fn () => self::companyBranches($user->branches()->getQuery())->where('branches.is_main_branch', true)->exists(),
        );
    }

    public static function owns(User $user, mixed $branchId): bool {
        return \is_string($branchId) && \in_array($branchId, self::pivotBranchIds($user), true);
    }

    /** Cabang sendiri; pengguna cabang utama juga boleh ke semua cabang perusahaan (bukan alamat pelanggan/pemasok). */
    public static function canSwitchTo(User $user, string $branchId): bool {
        return self::owns($user, $branchId) || (self::isMainBranchUser($user) && self::isCompanyBranch($branchId));
    }

    /**
     * Cabang aktif yang dipakai saat login (`$current` null) dan di tiap request (SEC-9). `$current` dipertahankan bila
     * boleh dipakai. Selain itu dipilih otomatis dari cabang perusahaan yang tidak nonaktif: cabang bawaan bila ada di
     * pivot (pengguna cabang utama: juga bila di luar pivot), kalau tidak yang pertama di pivot menurut nama.
     *
     * Pengguna tanpa cabang perusahaan di pivot tetap memakai `$current` atau cabang bawaannya seperti sebelumnya: nilai
     * kosong membuat `HasBranch` tidak memfilter sama sekali (tugas lanjutan SEC-10), sedangkan listing sudah
     * gagal-tertutup bagi mereka.
     */
    public static function resolveActiveBranch(User $user, ?string $current = null): ?string {
        $default = $user->default_branch_id;

        if (self::pivotBranchIds($user) === []) {
            return $current ?? $default;
        }

        if ($current !== null && self::canSwitchTo($user, $current)) {
            return $current;
        }

        if ($default !== null && self::isMainBranchUser($user) && self::enabledCompanyBranches(Branch::query())->whereKey($default)->exists()) {
            return $default;
        }

        $ownIds = self::enabledCompanyBranches($user->branches()->getQuery())
            ->orderBy('branches.name')
            ->orderBy('branches.id')
            ->pluck('branches.id')
            ->all();

        if ($ownIds === []) {
            return $current ?? $default;
        }

        return \in_array($default, $ownIds, true) ? $default : $ownIds[0];
    }

    /**
     * Boleh dijadikan cabang bawaan bagi pengguna dengan afiliasi tersebut (SEC-8).
     *
     * @param  list<string>  $affiliatedIds
     */
    public static function canBeDefault(array $affiliatedIds, string $branchId): bool {
        if (\in_array($branchId, $affiliatedIds, true)) {
            return true;
        }

        return self::companyBranches(Branch::query())->whereKey($affiliatedIds)->where('branches.is_main_branch', true)->exists()
            && self::isCompanyBranch($branchId);
    }

    /** @return list<string> */
    private static function pivotBranchIds(User $user): array {
        return BranchScopeCache::userBranchIds(
            $user->getKey(),
            fn () => $user->branches()->withoutGlobalScope('country')->pluck('branches.id')->all(),
        );
    }

    public static function isCompanyBranch(string $branchId): bool {
        return self::companyBranches(Branch::query())->whereKey($branchId)->exists();
    }

    /**
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private static function enabledCompanyBranches(Builder $query): Builder {
        return self::companyBranches($query)->where('branches.is_disabled', false);
    }

    /**
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private static function companyBranches(Builder $query): Builder {
        return $query->withoutGlobalScope('country')
            ->whereNull('branches.branchable_type')
            ->whereNull('branches.branchable_id');
    }
}
