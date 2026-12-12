<?php

namespace App\Services\Core;

use App\Models\Asset\Asset;
use App\Models\Core\Branch;
use App\Models\User\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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

    /** Batas jumlah id pada hapus massal yang diperiksa penjaga rincian. */
    public const MAX_BULK_IDS = 500;

    /** Header yang dikirim klien: id cabang yang tampil saat halaman dimuat. */
    public const BRANCH_HEADER = 'X-Branch-Id';

    /** Atribut request berisi pemberitahuan perpindahan cabang (dibagikan sebagai prop pada respons yang sama). */
    public const FOLLOW_NOTICE_ATTRIBUTE = 'branchFollowNotice';

    /**
     * Model yang rincian dan aksinya dijaga menurut cabang dokumennya: punya kolom cabang di tabelnya. Aset dikecualikan
     * karena cabangnya diturunkan dari lokasi aset (kolom `assets.branch_id` tidak pernah diisi).
     *
     * @param  class-string  $class
     */
    public static function isDocumentGuarded(string $class): bool {
        if (! is_subclass_of($class, Model::class) || ! method_exists($class, 'getBranchColumn') || is_a($class, Asset::class, true)) {
            return false;
        }

        return SchemaColumnCache::hasColumn((new $class)->getTable(), $class::getBranchColumn());
    }

    /**
     * Aturan cabang untuk rincian dan aksi per dokumen, SEMUA model ber-cabang termasuk finance (keputusan pemilik produk
     * 12 Desember 2026; menggantikan "cabang aktif harus dipilih eksplisit" untuk rincian):
     *
     * - membuka rincian lewat tautan (GET/HEAD): langsung diizinkan dan cabang aktif berpindah otomatis ke cabang dokumen,
     *   asal cabang itu boleh dipakai pengguna (`canSwitchTo`: afiliasi dan tidak nonaktif). Perpindahannya dilakukan
     *   `followDocumentBranch` dari konstruktor `Controller`, yang dibangun lebih awal oleh `AppMiddleware`, sebelum route-model binding;
     * - aksi yang mengubah data (POST/PUT/PATCH/DELETE): TIDAK berpindah otomatis; cabang aktif harus sama dengan cabang
     *   dokumen (halaman rincian sudah memindahkannya), selain itu 404;
     * - pengguna cabang utama dan proses tanpa pengguna login tidak dibatasi; dokumen tanpa cabang hanya boleh bagi model
     *   yang menampilkannya di daftar (`branchFilterIncludesUnassigned`).
     *
     * Cabang dokumen dibaca langsung dari tabel (bukan dari model hasil binding). Semua penolakan 404 seragam.
     *
     * @param  class-string<Model>  $class
     * @param  array<int|string, mixed>  $ids
     */
    public static function assertDocumentsAccessible(?User $user, string $class, array $ids): void {
        if ($user === null || self::isMainBranchUser($user) || ! self::isDocumentGuarded($class)) {
            return;
        }

        $clean = [];
        foreach ($ids as $id) {
            if (! \is_string($id) && ! \is_int($id)) {
                abort(404);
            }
            $clean[(string) $id] = true;
        }
        $clean = array_keys($clean);
        if ($clean === []) {
            return;
        }
        if (\count($clean) > self::MAX_BULK_IDS) {
            abort(404);
        }

        $current = session('currentBranch');
        if (! self::usableActive($user, $current)) {
            abort(404);
        }

        $table      = (new $class)->getTable();
        $column     = $table . '.' . $class::getBranchColumn();
        $unassigned = method_exists($class, 'branchFilterIncludesUnassigned') && $class::branchFilterIncludesUnassigned();
        $reach      = DB::table($table)->whereIn($table . '.id', $clean)
            ->where(fn ($query) => $unassigned ? $query->where($column, $current)->orWhereNull($column) : $query->where($column, $current))
            ->count();
        if ($reach !== \count($clean)) {
            abort(404);
        }
    }

    /**
     * Perpindahan cabang aktif otomatis saat pengguna membuka rincian lewat tautan (GET/HEAD): dipanggil `AppMiddleware`
     * SEBELUM route-model binding. Parameter route dibaca mentah dan model-nya dari tipe parameter action (bukan dari
     * input yang bisa dipalsukan); hanya cabang yang lolos `canSwitchTo` (afiliasi, tidak nonaktif) yang dipakai, sama
     * dengan `branch.switch`. Perubahan diberi tahu lewat pesan flash dan dicatat. Pengguna cabang utama tidak berpindah.
     */
    public static function followDocumentBranch(Request $request, User $user, string $class): void {
        $route = $request->route();
        if ($route === null || ! $request->isMethodSafe() || self::isMainBranchUser($user) || ! self::isDocumentGuarded($class)) {
            return;
        }

        $name = Str::camel(class_basename($class));
        if (! $route->hasParameter($name)) {
            return;
        }
        $value = $route->originalParameter($name);
        if (! \is_string($value) || $value === '') {
            return;
        }

        $table = (new $class)->getTable();
        $query = DB::table($table)->where($table . '.id', $value);
        if (\in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->whereNull($table . '.deleted_at');
        }
        $doc = $query->value($table . '.' . $class::getBranchColumn());
        if (! \is_string($doc) || $doc === (string) session('currentBranch') || ! self::canSwitchTo($user, $doc)) {
            return;
        }

        // Prefetch (hover/preload) tidak boleh mengubah sesi: dokumen baru ditampilkan setelah pengguna membukanya.
        if (self::isPrefetch($request)) {
            return;
        }

        $branchName = (string) Branch::query()->withoutGlobalScope('country')->whereKey($doc)->value('name');
        // Perpindahan hanya untuk navigasi dari aplikasi sendiri atau yang diketik/bookmark (`none`). Tautan dari situs lain
        // (`cross-site`/`same-site`) tidak memindahkan cabang: pengguna diminta pindah cabang dulu lewat menu cabang.
        if (! self::isOwnNavigation($request)) {
            abort(409, self::requestLocaleMessage($request, 'branchSwitchFirst', ['branch' => $branchName]));
        }

        $request->session()->put('currentBranch', $doc);
        $request->session()->forget(self::FALLBACK_SESSION_KEY);
        // Dikirim pada respons yang sama sebagai prop bersama (flash GET baru terbaca di request berikutnya).
        $request->attributes->set(self::FOLLOW_NOTICE_ATTRIBUTE, self::requestLocaleMessage($request, 'branchFollowed', ['branch' => $branchName]));
        Log::info('Cabang aktif berpindah otomatis ke cabang dokumen', ['user_id' => $user->getKey(), 'branch_id' => $doc, 'model' => $class]);
    }

    /**
     * Pesan memakai bahasa cookie `lang`: middleware `lang` belum berjalan saat penjaga ini dipanggil (lihat urutan di
     * `bootstrap/app.php`).
     *
     * @param  array<string, string>  $replace
     */
    private static function requestLocaleMessage(Request $request, string $key, array $replace = []): string {
        $locale = $request->cookie('lang');

        return (string) __('core/form.' . $key, $replace, \is_string($locale) && $locale !== '' ? $locale : null);
    }

    /** Request prefetch (`Purpose`/`Sec-Purpose`: prefetch) dari browser atau Inertia. */
    public static function isPrefetch(Request $request): bool {
        foreach (['Purpose', 'Sec-Purpose'] as $header) {
            if (str_contains(strtolower((string) $request->headers->get($header)), 'prefetch')) {
                return true;
            }
        }

        return false;
    }

    /** `Sec-Fetch-Site` kosong (klien lama/non-browser), `same-origin`, atau `none` (diketik, bookmark, aplikasi surel). */
    public static function isOwnNavigation(Request $request): bool {
        $site = strtolower((string) $request->headers->get('Sec-Fetch-Site', ''));

        return \in_array($site, ['', 'same-origin', 'none'], true);
    }

    /**
     * Tab basi: permintaan ubah data membawa cabang yang tampil saat halaman dimuat (`X-Branch-Id`); bila berbeda dengan
     * cabang aktif sesi (diganti di tab lain), permintaan ditolak 409 supaya tidak tersimpan di cabang yang tidak terlihat.
     * Tanpa header (klien non-browser) perilaku tetap memakai cabang sesi.
     */
    public static function rejectStaleBranchTab(Request $request): void {
        if ($request->isMethodSafe()) {
            return;
        }
        $sent = $request->headers->get(self::BRANCH_HEADER);
        if ($sent === null || $sent === '' || $sent === (string) $request->session()->get('currentBranch')) {
            return;
        }

        throw new HttpResponseException(response()->json(['message' => self::requestLocaleMessage($request, 'branchStale')], 409));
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
