<?php

namespace App\Services\Core;

use App\Enums\Permission;
use App\Exceptions\Core\NoUsableBranchException;
use App\Models\Core\Branch;
use App\Models\Helpdesk\Ticket;
use App\Models\User\Assignable;
use App\Models\User\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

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

    /**
     * Satu-satunya sumber aturan "pengguna cabang utama": terafiliasi ke cabang PERUSAHAAN `is_main_branch`. Pemanggil
     * lain (validasi, penyaring penerima, finance) memakai ini atau `isMainBranch()` / `mainBranchUserIds()`, bukan
     * menulis ulang kondisinya.
     */
    public static function isMainBranchUser(User $user): bool {
        return BranchScopeCache::userIsMainBranch(
            $user->getKey(),
            fn () => self::mainCompanyBranches($user->branches()->getQuery())->exists(),
        );
    }

    /** Cabang ini adalah cabang utama perusahaan (bukan alamat utama pelanggan/pemasok) dan belum dihapus. */
    public static function isMainBranch(string $branchId): bool {
        return self::mainCompanyBranches(Branch::query())->whereKey($branchId)->exists();
    }

    /**
     * Dari kandidat, id pengguna yang berafiliasi ke cabang utama perusahaan (aturan sama dengan `isMainBranchUser`,
     * dinilai sekaligus untuk banyak pengguna).
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public static function mainBranchUserIds(array $userIds): array {
        if ($userIds === []) {
            return [];
        }

        return User::query()
            ->whereKey($userIds)
            ->whereHas('branches', fn (Builder $branches) => self::mainCompanyBranches($branches))
            ->pluck('users.id')
            ->map(fn ($id) => (string) $id)
            ->all();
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

    /**
     * Model yang rincian dan aksinya dijaga menurut cabang dokumennya: punya kolom cabang di tabelnya.
     *
     * @param  class-string  $class
     */
    public static function isDocumentGuarded(string $class): bool {
        if (! is_subclass_of($class, Model::class) || ! method_exists($class, 'getBranchColumn')) {
            return false;
        }

        return SchemaColumnCache::hasColumn((new $class)->getTable(), $class::getBranchColumn());
    }

    /**
     * Aturan cabang untuk rincian dan aksi per dokumen, SEMUA model ber-cabang termasuk finance (keputusan pemilik produk
     * 12 Desember 2026; menggantikan "cabang aktif harus dipilih eksplisit" untuk rincian):
     *
     * - membuka rincian lewat tautan (GET/HEAD): cabang dokumen yang bukan cabang aktif tetapi boleh dipakai pengguna
     *   (`canSwitchTo`: afiliasi dan tidak nonaktif) menampilkan halaman KONFIRMASI pindah cabang (`confirmDocumentBranch`,
     *   dipicu dari konstruktor `Controller` yang dibangun lebih awal oleh `AppMiddleware`, sebelum route-model binding);
     *   tidak ada perpindahan otomatis. Penjaga ini menjawab 404 untuk cabang yang tidak boleh dipakai;
     * - aksi yang mengubah data (POST/PUT/PATCH/DELETE): tidak pernah berpindah; cabang aktif harus sama dengan cabang
     *   dokumen (pengguna memindahkannya lewat konfirmasi atau menu cabang), selain itu 404;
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
        // Sama dengan validasi hapus massal (422): daftar sebesar ini ditolak sebelum satu pun baris dibaca.
        if (\count($clean) > self::MAX_BULK_IDS) {
            throw ValidationException::withMessages(['ids' => __('validation.max.array', ['attribute' => 'ids', 'max' => self::MAX_BULK_IDS])]);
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
     * Rincian lewat tautan (GET/HEAD) atas dokumen cabang lain (keputusan pemilik produk 12 Desember 2026): pengguna tidak
     * dipindahkan tanpa disadari. Bila cabang dokumen berbeda dari cabang aktif tetapi boleh dipakai pengguna
     * (`canSwitchTo`: afiliasi, tidak nonaktif), respons berupa halaman KONFIRMASI (GET tanpa efek samping pada sesi; aman
     * untuk prefetch) yang meminta persetujuan lewat `branch.switch`. Cabang di luar jangkauan, nonaktif, atau dokumen tanpa
     * cabang tidak ditangani di sini (penjaga `Controller` menjawab 404 seragam, tanpa nama cabang). Pengguna cabang utama
     * tidak dibatasi. Dipanggil `AppMiddleware` SEBELUM route-model binding; parameter route dibaca mentah dan cabang
     * dokumen dibaca dari tabel (bukan dari input yang bisa dipalsukan).
     */
    public static function confirmDocumentBranch(Request $request, User $user, string $class, bool $onlyCreator = false): void {
        $route = $request->route();
        if ($route === null || ! $request->isMethodSafe() || ! self::isDocumentGuarded($class) || self::isMainBranchUser($user)) {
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

        self::confirmDocumentBranchById($request, $user, $class, $value, $onlyCreator);
    }

    /**
     * Rincian log aktivitas atas dokumen cabang lain: aturan konfirmasi pindah cabang yang sama dengan rincian dokumen
     * (`confirmDocumentBranch`), tetapi dokumen dan id-nya diambil dari baris log, bukan dari parameter route.
     */
    public static function confirmLoggedDocumentBranch(Request $request, User $user, ?string $class, ?string $id): void {
        if (! \is_string($class) || ! \is_string($id) || $id === '' || ! class_exists($class)) {
            return;
        }
        self::confirmDocumentBranchById($request, $user, $class, $id, false);
    }

    /**
     * Dokumen sumber pada `create/{ref}`: konfirmasi pindah cabang yang sama, hanya bagi yang boleh membaca semua dokumen
     * jenis itu (izin hanya-milik-sendiri tidak membuka keberadaan dokumen orang lain).
     */
    public static function confirmSourceDocumentBranch(Request $request, string $class, ?string $id): void {
        $permissions = PermissionChecker::forUser($request);
        if (! $permissions->can($class, Permission::Read) || $permissions->isOnlyCreator($class, Permission::Read)) {
            return;
        }
        self::confirmLoggedDocumentBranch($request, $request->user(), $class, $id);
    }

    private static function confirmDocumentBranchById(Request $request, User $user, string $class, string $value, bool $onlyCreator): void {
        if (! $request->isMethodSafe() || ! self::isDocumentGuarded($class) || self::isMainBranchUser($user)) {
            return;
        }

        $table = (new $class)->getTable();
        $query = DB::table($table)->where($table . '.id', $value);
        if (\in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->whereNull($table . '.deleted_at');
        }
        $row     = $query->first([$table . '.' . $class::getBranchColumn() . ' as doc_branch', ...(SchemaColumnCache::hasColumn($table, 'created_by_id') ? [$table . '.created_by_id as doc_creator'] : [])]);
        $doc     = $row->doc_branch ?? null;
        $current = (string) session('currentBranch');
        // Izin "hanya milik sendiri": keberadaan dokumen orang lain tidak boleh terlihat lewat halaman konfirmasi.
        if ($onlyCreator && ($row === null || (string) ($row->doc_creator ?? '') !== (string) $user->getKey())) {
            return;
        }
        if (! \is_string($doc) || $doc === $current || ! self::canSwitchTo($user, $doc)) {
            return;
        }

        $names   = Branch::query()->withoutGlobalScope('country')->whereIn('id', array_filter([$doc, $current]))->pluck('name', 'id');
        $payload = [
            'documentBranch' => ['id' => $doc, 'name' => (string) ($names[$doc] ?? '')],
            'currentBranch'  => ['id' => $current, 'name' => (string) ($names[$current] ?? '')],
            'redirect'       => self::internalRedirect($request->getRequestUri()),
        ];

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            throw new HttpResponseException(response()->json([
                'message' => self::requestLocaleMessage($request, 'branchConfirmMessage', ['target' => $payload['documentBranch']['name'], 'current' => $payload['currentBranch']['name']]),
                ...$payload,
            ], 409));
        }

        // Respons HTML penuh (bukan navigasi Inertia) berstatus 409 agar pemanggil non-browser (mis. unduhan) tidak menganggapnya berhasil.
        $response = Inertia::render('Core/BranchConfirm', $payload)->toResponse($request);
        if (! $request->header('X-Inertia')) {
            $response->setStatusCode(409);
        }

        throw new HttpResponseException($response);
    }

    /**
     * Tujuan pengalihan yang aman: hanya path internal (diawali satu `/`, tanpa skema, host, backslash, atau karakter
     * kontrol). Selain itu null (pemanggil memakai halaman awal).
     */
    public static function internalRedirect(mixed $target): ?string {
        if (! \is_string($target) || $target === '' || \strlen($target) > 2000) {
            return null;
        }
        if ($target[0] !== '/' || str_starts_with($target, '//') || str_contains($target, '\\') || preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            return null;
        }
        $parts = parse_url($target);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
            return null;
        }

        return $target;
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

    /**
     * Pengguna yang punya cabang PERUSAHAAN tetapi tidak satu pun yang masih boleh dipakai (semuanya nonaktif atau
     * terhapus). Pengguna cabang utama tidak pernah termasuk (cabang utama dilarang nonaktif); pengguna tanpa afiliasi
     * sama sekali, atau yang afiliasinya hanya alamat pelanggan/pemasok, mengikuti aturan yang sudah ada (keputusan pemilik
     * produk 13 Desember 2026, sisa SEC-19).
     */
    public static function hasNoUsableBranch(User $user): bool {
        if (self::isMainBranchUser($user)) {
            return false;
        }

        $row = DB::table('user_branch as ub')
            ->leftJoin('branches as b', 'b.id', '=', 'ub.branch_id')
            ->where('ub.user_id', $user->getKey())
            ->whereNotNull('b.id')
            ->whereNull('b.branchable_type')
            ->whereNull('b.branchable_id')
            ->selectRaw('COUNT(*) as company')
            ->selectRaw('SUM(CASE WHEN b.deleted_at IS NULL AND b.is_disabled = 0 THEN 1 ELSE 0 END) as usable')
            ->first();

        return (int) ($row->company ?? 0) > 0 && (int) ($row->usable ?? 0) === 0;
    }

    /**
     * Tolak penuh akses data ber-cabang bagi pengguna yang semua cabang perusahaannya nonaktif atau terhapus (keputusan
     * pemilik produk 13 Desember 2026, sisa SEC-19): halaman (GET) menampilkan pemberitahuan, permintaan lain dijawab 403.
     * Yang tetap terbuka: login dan keluar (di luar middleware ini), profil sendiri, notifikasi, changelog, buku panduan,
     * dan Ticket Helpdesk (dikecualikan dari aturan cabang).
     *
     * @param  bool  $dataEndpoint  true untuk route data non-halaman (lookup, command search): selalu dijawab 403 JSON, apa pun
     *                              header permintaannya, agar klien tanpa header Accept/X-Requested-With tidak menerima HTML.
     */
    public static function rejectWhenNoUsableBranch(Request $request, bool $dataEndpoint = false): void {
        $user = $request->user();
        if (! $user instanceof User || self::isExemptFromNoUsableBranchRule($request, $user) || ! self::hasNoUsableBranchOnce($request, $user)) {
            return;
        }

        if (! $dataEndpoint && $request->header('X-Inertia') && $request->isMethodSafe()) {
            throw new NoUsableBranchException(Inertia::render('Core/NoActiveBranch')->toResponse($request));
        }
        if ($dataEndpoint || ! $request->isMethodSafe() || $request->expectsJson() || $request->ajax() || $request->header('X-Inertia')) {
            throw new NoUsableBranchException(response()->json(['code' => 'no_usable_branch', 'message' => self::requestLocaleMessage($request, 'noActiveBranchMessage')], 403));
        }

        throw new NoUsableBranchException(Inertia::render('Core/NoActiveBranch')->toResponse($request)->setStatusCode(403));
    }

    /** Hasil `hasNoUsableBranch` dihitung sekali per request (satu halaman bisa memicu banyak panggilan `/model`). */
    private static function hasNoUsableBranchOnce(Request $request, User $user): bool {
        $request->attributes->has('noUsableBranch') || $request->attributes->set('noUsableBranch', self::hasNoUsableBranch($user));

        return (bool) $request->attributes->get('noUsableBranch');
    }

    private static function isExemptFromNoUsableBranchRule(Request $request, User $user): bool {
        $name = (string) $request->route()?->getName();
        if (Str::startsWith($name, ['notifications.', 'changelogs.', 'manualBook.', 'tickets.'])) {
            return true;
        }

        // Lookup data model untuk Ticket Helpdesk (lintas cabang), HANYA pada route lookup: Ticket dan penerima tugasnya.
        if (\in_array($name, ['model', 'model.datatable', 'model.selectData', 'model.columns'], true)) {
            $model = $name === 'model.columns' ? $request->route()?->parameter('model') : $request->input('model');
            if (\is_string($model) && \in_array(ltrim(str_replace('/', '\\', $model), '\\'), [Ticket::class, Assignable::class], true)) {
                return true;
            }
        }

        // Profil dan pengaturan akun sendiri.
        return Str::startsWith($name, 'users.') && (string) $request->route()?->originalParameter('user') === (string) $user->getKey();
    }

    /**
     * Tab basi: permintaan ubah data membawa cabang yang tampil saat halaman dimuat (`X-Branch-Id`); bila berbeda dengan
     * cabang aktif sesi (diganti di tab lain), permintaan ditolak 409 supaya tidak tersimpan di cabang yang tidak terlihat.
     * Tanpa header (klien non-browser) perilaku tetap memakai cabang sesi. `branch.switch` dikecualikan: tujuannya eksplisit
     * dan memperbaiki tab basi.
     */
    public static function rejectStaleBranchTab(Request $request): void {
        if ($request->isMethodSafe() || $request->route()?->getName() === 'branch.switch') {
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
        // Cabang nonaktif atau terhapus tidak boleh menjadi cabang bawaan (SEC-19).
        if (! self::isEnabled($branchId)) {
            return false;
        }

        if (\in_array($branchId, $affiliatedIds, true)) {
            return true;
        }

        return self::mainCompanyBranches(Branch::query())->whereKey($affiliatedIds)->exists()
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
    private static function mainCompanyBranches(Builder $query): Builder {
        return self::companyBranches($query)->where('branches.is_main_branch', true);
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
