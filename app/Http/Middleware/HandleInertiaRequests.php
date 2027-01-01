<?php

namespace App\Http\Middleware;

use App\Models\Core\Changelog;
use App\Models\Core\Country;
use App\Models\User\User;
use App\Services\Core\LocaleNumberFormat;
use App\Services\Core\Setting\LegacyPreferenceMap;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware {
    private const SESSION_PREFERENCES_KEY         = 'preferences';
    private const SESSION_PREFERENCES_VERSION_KEY = 'preferences_version';
    private const SESSION_USER_ROLE_IDS_KEY       = 'shared_user_role_ids';
    private const SESSION_USER_ROLE_VERSION_KEY   = 'shared_user_role_ids_version';

    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array {
        // Butuh `crypto.subtle` (HTTPS atau localhost); di HTTP biasa klien Inertia akan gagal berpindah halaman (T-AUTH-6).
        Inertia::encryptHistory($request->isSecure() || \in_array($request->getHost(), ['localhost', '127.0.0.1'], true));

        $isDebug    = config('app.debug');
        $flashKeys  = $request->session()->has('_flash') ? $request->session()->get('_flash')['old'] : [];
        $user       = $request->user();
        $sharedUser = null;

        // Prefetch seluruh chunk hanya untuk pengguna yang sudah masuk agar halaman login tidak mengunduh bundel aplikasi (REP-10).
        if ($user) {
            Vite::prefetch(concurrency: 3);
        } else {
            Vite::usePrefetchStrategy(null);
        }

        if ($user) {
            $roleIds = $this->resolveSharedUserRoleIds($request, $user);
            $user->setAttribute('id_roles', $roleIds);
            $user->syncOriginalAttribute('id_roles');
            $sharedUser = $user->toArray();
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $sharedUser,
            ],
            // Closure: dibaca saat halaman dirender, sesudah `LanguageMiddleware` menetapkan bahasa tamu.
            'lang' => fn () => $request->cookie('lang') ?? 'en',
            // Batas unggah efektif: PHP (upload_max_filesize, post_max_size) dan aturan 10 MB di `File::uploadFile`.
            'uploadMaxBytes' => min(UploadedFile::getMaxFilesize(), 10240 * 1024),
            // Cabang yang tampil saat halaman dimuat: klien mengirimnya kembali (`X-Branch-Id`) pada permintaan ubah data.
            'activeBranchId' => fn () => $request->user() ? $request->session()->get('currentBranch') : null,
            // Daftar rute hanya untuk SSR pada muat penuh; klien memakai `@routes`.
            'ziggy' => fn () => [
                ...($request->header('X-Inertia') ? [] : (new Ziggy)->toArray()),
                'location' => $request->url(),
                'query'    => \count($request->query()) > 0 ? $request->query() : null,
            ],
            'flash' => \array_filter(
                $request->session()->all(),
                fn ($key) => \in_array($key, $flashKeys),
                \ARRAY_FILTER_USE_KEY,
            ),
            ...($isDebug ? ['debug' => $isDebug] : []),
            'preferences'             => fn () => $this->localizedPreferences($request),
            'unread_changelogs_count' => fn () => $user
                ? Changelog::whereDoesntHave('reads', fn ($q) => $q->where('user_id', $user->id))->count()
                : 0,
            'unread_notifications_count' => fn () => $user ? $user->unreadNotifications()->count() : 0,
        ];
    }

    /**
     * Preferensi bersama dengan pemisah angka menurut bahasa pengguna (T-LANG-14). Bahasa dibaca per permintaan, di luar
     * cache session.
     *
     * @return array<string, mixed>
     */
    private function localizedPreferences(Request $request): array {
        $preferences = $this->resolveSharedPreferences($request);
        if (\is_string($preferences['default_number_format'] ?? null)) {
            $preferences['default_number_format'] = LocaleNumberFormat::pattern($preferences['default_number_format'], $request->cookie('lang') ?? 'en');
        }

        return $preferences;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveSharedPreferences(Request $request): array {
        // One snapshot per request: the version and the payload both come
        // from it (previously snapshot() ran twice, doubling the queries).
        $snapshot      = LegacyPreferenceMap::snapshot();
        $latestVersion = (string) ($snapshot['updated_at'] ?? '0');
        $cachedVersion = $request->session()->get(self::SESSION_PREFERENCES_VERSION_KEY);
        $cachedPayload = $request->session()->get(self::SESSION_PREFERENCES_KEY);

        $cachedValues = \is_array($cachedPayload)
            ? array_diff_key($cachedPayload, array_flip(['country_name', 'updated_at']))
            : null;
        if ($cachedVersion === $latestVersion && $cachedValues === $snapshot['values']) {
            return $cachedPayload;
        }

        $payload = $this->buildPreferencesPayload($snapshot);

        $request->session()->put(self::SESSION_PREFERENCES_KEY, $payload);
        $request->session()->put(self::SESSION_PREFERENCES_VERSION_KEY, $latestVersion);

        return $payload;
    }

    /**
     * @return string[]
     */
    private function resolveSharedUserRoleIds(Request $request, User $user): array {
        $latestVersion = $this->resolveUserRoleVersion($user);
        $cachedVersion = $request->session()->get(self::SESSION_USER_ROLE_VERSION_KEY);
        $cachedRoleIds = $request->session()->get(self::SESSION_USER_ROLE_IDS_KEY);

        if (\is_array($cachedRoleIds) && $cachedVersion === $latestVersion) {
            return $cachedRoleIds;
        }

        // Peran nonaktif atau terhapus lunak tidak ikut: persetujuan dan desk hanya mengenali peran yang aktif (sama dengan
        // penyusunan izin di AppMiddleware).
        $roleIds = $user->idRoles()
            ->where('roles.is_disabled', false)
            ->whereNull('roles.deleted_at')
            ->pluck('roles.id')
            ->all();

        $request->session()->put(self::SESSION_USER_ROLE_IDS_KEY, $roleIds);
        $request->session()->put(self::SESSION_USER_ROLE_VERSION_KEY, $latestVersion);

        return $roleIds;
    }

    private function resolveUserRoleVersion(User $user): string {
        $version = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $user->getKey())
            ->whereNull('roles.deleted_at')
            ->selectRaw('COUNT(CASE WHEN roles.is_disabled = 0 THEN roles.id END) as role_count')
            ->selectRaw('MAX(user_role.updated_at) as max_pivot_updated_at')
            ->selectRaw('MAX(roles.updated_at) as max_role_updated_at')
            ->first();

        return implode('|', [
            (string) ($version?->role_count ?? 0),
            (string) ($version?->max_pivot_updated_at ?? '0'),
            (string) ($version?->max_role_updated_at ?? '0'),
        ]);
    }

    /**
     * @param  array{values: array<string, mixed>, updated_at: string|null}  $snapshot
     * @return array<string, mixed>
     */
    private function buildPreferencesPayload(array $snapshot): array {
        $countryId   = $snapshot['values']['country_id'] ?? null;
        $countryName = $countryId !== null
            ? Country::query()->whereKey($countryId)->value('name')
            : null;

        return [
            ...$snapshot['values'],
            'country_name' => $countryName,
            'updated_at'   => $snapshot['updated_at'],
        ];
    }
}
