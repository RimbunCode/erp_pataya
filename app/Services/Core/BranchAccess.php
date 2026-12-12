<?php

namespace App\Services\Core;

use App\Models\Core\Branch;
use App\Models\User\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Cabang yang boleh dipakai pengguna sebagai cabang aktif dan cabang bawaan (keputusan pemilik produk 5 Desember 2026,
 * SEC-5, SEC-8, SEC-9, SEC-11).
 *
 * "Milik pengguna" berarti terdaftar di pivot `user_branch`; `default_branch_id` bukan bukti kepemilikan karena nilainya
 * bisa berasal dari data lama atau pernah diubah pengguna lewat profilnya. "Cabang perusahaan" berarti bukan alamat
 * pelanggan/pemasok dan belum dihapus. "Pengguna cabang utama" berarti terafiliasi ke cabang PERUSAHAAN `is_main_branch`.
 */
final class BranchAccess {
    /** Kunci sesi: cabang aktif yang diisi cadangan otomatis, bukan pilihan pengguna maupun cabang bawaannya. */
    public const FALLBACK_SESSION_KEY = 'fallbackBranch';

    public static function isMainBranchUser(User $user): bool {
        return BranchScopeCache::userIsMainBranch(
            $user->getKey(),
            fn () => self::companyBranches($user->branches()->getQuery())->where('branches.is_main_branch', true)->exists(),
        );
    }

    public static function owns(User $user, mixed $branchId): bool {
        return \is_string($branchId) && \in_array($branchId, self::pivotBranchIds($user), true);
    }

    /**
     * Cabang di sesi sah dipakai membatasi baris dokumen (daftar dan rincian per cabang, SEC-10): milik pengguna (pivot)
     * dan tidak nonaktif. Satu aturan untuk `DataTableScope::constrainToActiveBranch` dan global scope `HasBranch`, supaya
     * daftar dan rincian tidak bisa berbeda. Nilai kosong, bukan milik pengguna, atau nonaktif tidak sah (gagal-tertutup).
     * Pengguna cabang utama tidak dinilai di sini; pemanggil melewatkannya lebih dulu.
     */
    public static function usableActive(User $user, mixed $branchId): bool {
        if (! self::owns($user, $branchId)) {
            return false;
        }

        return BranchScopeCache::branchEnabled($branchId, fn (): bool => self::isEnabled($branchId));
    }

    /**
     * Penjaga rincian dan aksi per dokumen ber-`HasBranch` di luar finance (SEC-10; keputusan pemilik produk 12 Desember
     * 2026): aturannya sama dengan listing. Pengguna cabang utama tidak dibatasi; pengguna lain hanya boleh membuka
     * dokumen yang cabangnya sama dengan cabang aktif di sesi, dan hanya bila cabang itu sah (`usableActive`). Cabang
     * dokumen dibaca langsung dari tabel, bukan dari model hasil route-binding (nilai sesi saat binding bisa basi), dan
     * dokumen yang dilarang dijawab 404 seperti dokumen yang tidak ada. Dokumen tanpa cabang tidak dapat dibuka pengguna
     * berbatas (sama dengan listing). Tanpa pengguna login (queue, perintah server) tidak ada pembatasan.
     *
     * @param  class-string<Model>  $class
     */
    public static function assertDocumentAccessible(?User $user, string $class, mixed $id): void {
        if ($user === null || self::isMainBranchUser($user)) {
            return;
        }

        $current = session('currentBranch');
        if (! self::usableActive($user, $current) || ! \is_scalar($id)) {
            abort(404);
        }

        $table  = (new $class)->getTable();
        $exists = DB::table($table)->where('id', (string) $id)->where($table . '.' . $class::getBranchColumn(), $current)->exists();
        if (! $exists) {
            abort(404);
        }
    }

    /**
     * Cabang sendiri; pengguna cabang utama juga boleh ke semua cabang perusahaan (bukan alamat pelanggan/pemasok).
     * Cabang nonaktif tidak bisa dipilih siapa pun (keputusan pemilik produk 8 Desember 2026, SEC-19).
     */
    public static function canSwitchTo(User $user, string $branchId): bool {
        if (self::owns($user, $branchId)) {
            return self::isEnabled($branchId);
        }

        return self::isMainBranchUser($user) && self::enabledCompanyBranches(Branch::query())->whereKey($branchId)->exists();
    }

    /**
     * Cabang milik pengguna (pivot) yang masih ada dan tidak nonaktif: himpunan cabang yang lolos `canSwitchTo` lewat
     * kepemilikan, tanpa pengguna cabang utama (yang dapat ke semua cabang perusahaan).
     *
     * @return list<string>
     */
    public static function ownedEnabledBranchIds(User $user): array {
        $owned = self::pivotBranchIds($user);
        if ($owned === []) {
            return [];
        }

        return array_values(array_map('strval', Branch::query()->withoutGlobalScope('country')->whereIn('branches.id', $owned)->where('branches.is_disabled', false)->pluck('branches.id')->all()));
    }

    /** Cabang ada (belum dihapus) dan tidak nonaktif. */
    public static function isEnabled(string $branchId): bool {
        return Branch::query()->withoutGlobalScope('country')->whereKey($branchId)->where('branches.is_disabled', false)->exists();
    }

    /**
     * Cabang aktif yang dipakai saat login (`$current` null) dan di tiap request (SEC-9). `$current` dipertahankan bila
     * boleh dipakai (cabang yang dinonaktifkan sesudah dipilih tidak lagi boleh, SEC-19). Selain itu dipilih otomatis dari cabang perusahaan yang tidak nonaktif: cabang bawaan bila ada di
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
     * Pasang cabang aktif sesi lewat `resolveActiveBranch()` (login: `$current` null; tiap request: isi sesi). Bila yang
     * terpasang cadangan otomatis (bukan cabang bawaan miliknya), ditandai supaya aturan finance berbatas cabang tidak
     * menganggapnya pilihan pengguna (lihat `chosenBranch()`).
     */
    public static function activate(Session $session, User $user, ?string $current = null): ?string {
        $branch = self::resolveActiveBranch($user, $current);
        if ($current !== null && $branch === $current) {
            return $branch;
        }

        $session->put('currentBranch', $branch);
        if ($branch === null || $branch === self::usableDefault($user)) {
            $session->forget(self::FALLBACK_SESSION_KEY);
        } else {
            $session->put(self::FALLBACK_SESSION_KEY, $branch);
        }

        return $branch;
    }

    /**
     * Cabang bawaan yang sah sebagai pilihan pengguna: cabang perusahaan yang aktif dan terdaftar di pivot pengguna
     * (SEC-16). Satu-satunya sumber aturan ini bagi `activate()`, `FinanceBranchAccess`, dan `FinanceBranchScope`; cabang
     * bawaan yang nonaktif, alamat pelanggan/pemasok, atau bukan milik pengguna tidak pernah dianggap pilihan.
     */
    public static function usableDefault(User $user): ?string {
        $default = $user->default_branch_id;
        if (! \is_string($default) || $default === '' || ! self::owns($user, $default)) {
            return null;
        }

        return self::enabledCompanyBranches(Branch::query())->whereKey($default)->exists() ? $default : null;
    }

    /**
     * Cabang yang dianggap dipilih oleh aturan finance (Finance Fase 4 U-10-7, Fase 5 U-5-2): pengguna bukan cabang
     * utama yang cabang aktifnya hanya cadangan otomatis dianggap belum memilih. Bagi pengguna cabang utama cadangan itu
     * tetap dipakai, karena mengabaikannya justru membuka semua cabang. Listing tidak memakai aturan ini (SEC-9).
     */
    public static function chosenBranch(User $user): ?string {
        $current = session('currentBranch');
        if (! \is_string($current) || $current === '') {
            return null;
        }

        return $current === session(self::FALLBACK_SESSION_KEY) && ! self::isMainBranchUser($user) ? null : $current;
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
