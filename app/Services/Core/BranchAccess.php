<?php

namespace App\Services\Core;

use App\Models\Core\Branch;
use App\Models\User\User;

/**
 * Cabang yang boleh dipakai pengguna sebagai cabang aktif (keputusan pemilik produk 5 Desember 2026, SEC-5).
 *
 * "Milik pengguna" berarti terdaftar di pivot `user_branch`; `default_branch_id` bukan bukti kepemilikan karena bisa
 * diubah pengguna lewat profilnya. "Pengguna cabang utama" berarti terafiliasi ke cabang `is_main_branch`.
 */
final class BranchAccess {
    public static function isMainBranchUser(User $user): bool {
        return BranchScopeCache::userIsMainBranch(
            $user->getKey(),
            fn () => $user->branches()->where('is_main_branch', true)->exists(),
        );
    }

    public static function owns(User $user, mixed $branchId): bool {
        return \is_string($branchId) && \in_array($branchId, BranchScopeCache::userBranchIds(
            $user->getKey(),
            fn () => $user->branches()->withoutGlobalScope('country')->pluck('branches.id')->all(),
        ), true);
    }

    /** Cabang sendiri; pengguna cabang utama juga boleh ke semua cabang perusahaan (bukan alamat pelanggan/pemasok). */
    public static function canSwitchTo(User $user, string $branchId): bool {
        if (self::owns($user, $branchId)) {
            return true;
        }

        return self::isMainBranchUser($user) && Branch::query()
            ->withoutGlobalScope('country')
            ->whereNull('branchable_type')
            ->whereNull('branchable_id')
            ->whereKey($branchId)
            ->exists();
    }
}
