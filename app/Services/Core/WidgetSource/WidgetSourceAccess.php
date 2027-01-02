<?php

namespace App\Services\Core\WidgetSource;

use App\Enums\Permission;
use App\Models\Core\Chart;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\DashboardWidget;
use App\Models\User\Permission as PermissionModel;
use App\Services\Core\BranchAccess;
use App\Services\Core\ColumnVisibility;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Desk\DeskResolverService;
use App\Services\Core\Lookup\FinancialData;
use App\Services\Core\Lookup\LookupColumns;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Core\SchemaColumnCache;
use App\Services\Report\ReportAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Pemeriksaan model sumber untuk Number Card dan Chart (SEC-18).
 *
 * Model sumber hanya boleh model aplikasi yang terdaftar di tabel `permissions`; nama kelas selalu diturunkan dari
 * baris izin itu, bukan dipercaya dari request. Nilai kartu/chart hanya dihitung bagi pengguna yang boleh membaca
 * model sumbernya, termasuk kartu yang dibagikan. Model terbatas (buku besar, baris laporan, data keuangan) memakai
 * aturan yang sama dengan endpoint lookup (`LookupGuard`, `ReportAccess`).
 */
final class WidgetSourceAccess {
    /**
     * Nama kelas kanonik bila `$class` model Eloquent konkret yang bisa dipakai sebagai sumber; selain itu null.
     *
     * @return class-string<Model>|null
     */
    public static function canonical(mixed $class): ?string {
        if (! \is_string($class) || $class === '' || ! \is_subclass_of($class, Model::class) || ! \method_exists($class, 'getColumns')) {
            return null;
        }
        $reflection = new \ReflectionClass($class);

        return $reflection->isAbstract() || ! $reflection->isInstantiable() ? null : $reflection->getName();
    }

    /**
     * Kelas sumber dari baris izin `permissions`; null bila baris tidak ada atau bukan model sumber yang sah.
     *
     * @return class-string<Model>|null
     */
    public static function fromPermissionRow(mixed $permissionId): ?string {
        if (! \is_string($permissionId) || $permissionId === '') {
            return null;
        }

        return self::canonical(PermissionModel::query()->whereKey($permissionId)->value('model'));
    }

    /**
     * Model buku besar, baris laporan, data keuangan, dan model terjaga: wajib izin baca penuh (bukan hanya
     * `only_creator`; lihat `canRead`).
     *
     * @param  class-string<Model>  $class  nama kanonik
     */
    public static function isRestricted(string $class): bool {
        return FinancialData::contains($class) || self::isGuarded($class);
    }

    /**
     * Izin baca atas model sumber (nama kanonik) untuk pengguna request ini.
     *
     * @param  class-string<Model>  $class
     */
    public static function canRead(Request $request, string $class): bool {
        if (! self::isRestricted($class)) {
            return PermissionChecker::forUser($request)->can($class, Permission::Select);
        }

        // Model terbatas tidak punya pembatasan data buatan pengguna: izin `only_creator` ditolak eksplisit di sini
        // (bukan hanya bergantung pada aturan lookup), supaya model terjaga baru tidak menghitung seluruh baris.
        if (self::grantsOnlyCreator($request, $class)) {
            return false;
        }

        if (self::isGuarded($class) && ! LookupGuard::allows($request, $class)) {
            return false;
        }

        if (FinancialData::contains($class)) {
            $permissionModel = \method_exists($class, 'lookupPermissionModel') ? $class::lookupPermissionModel() : $class;

            return ReportAccess::canRead($request, $permissionModel);
        }

        return true;
    }

    /**
     * Izin `only_creator` pada model biasa: angka hanya dihitung dari data buatan pengguna itu (`created_by_id`, pola
     * `DashboardController::quickList`). Mengembalikan id pengguna bila angka dibatasi, null bila tidak. Model terbatas
     * tidak lewat sini (izin `only_creator` ditolak oleh `canRead`).
     *
     * @param  class-string<Model>  $class
     */
    public static function creatorScope(Request $request, string $class): ?string {
        $user = $request->user();
        if ($user === null || self::isRestricted($class) || ! PermissionChecker::forUser($request)->isOnlyCreator($class, Permission::Select)) {
            return null;
        }

        return (string) $user->getKey();
    }

    /**
     * Boleh dipakai sebagai sumber angka: izin baca, dan bila izinnya `only_creator` model harus punya kolom pembuat
     * (tanpa kolom itu angkanya tidak bisa dibatasi, jadi ditolak).
     *
     * @param  class-string<Model>  $class
     */
    public static function canUse(Request $request, string $class): bool {
        if (! self::canRead($request, $class)) {
            return false;
        }

        return self::creatorScope($request, $class) === null
            || \in_array('created_by_id', SchemaColumnCache::columns((new $class)->getTable()), true);
    }

    /**
     * Izin baca penuh (bukan `only_creator`): syarat untuk model yang dijangkau lewat relasi (filter, label), karena
     * jangkauan itu tidak bisa dibatasi pada data buatan pengguna.
     *
     * @param  class-string<Model>  $class
     */
    public static function canReadFully(Request $request, string $class): bool {
        return self::canRead($request, $class) && self::creatorScope($request, $class) === null;
    }

    /**
     * Kartu atau chart bermodel sumber boleh dihitung bagi pengguna yang melihatnya: punya izin atas entitasnya, dibagikan
     * kepadanya, atau terpasang di desk yang terlihat (GAPA-2). Izin baca model sumber diperiksa terpisah (`canUse`).
     */
    public static function isVisible(Request $request, NumberCard|Chart $widget): bool {
        return PermissionChecker::forUser($request)->can($widget::class, Permission::Select)
            || self::isSharedOrOnDesk($request, $widget);
    }

    public static function isSharedOrOnDesk(Request $request, NumberCard|Chart $widget): bool {
        return $widget->isSharedWith($request->user(), $request->user()->activeRoles()->pluck('roles.id')->all())
            || self::onVisibleDesk($request, $widget instanceof Chart ? 'chart_id' : 'number_card_id', $widget->id);
    }

    /** Kartu atau chart terpasang di dashboard salah satu desk yang terlihat oleh pengguna. */
    private static function onVisibleDesk(Request $request, string $column, string $id): bool {
        $dashboards = app(DeskResolverService::class)->visibleDesksFor($request->user(), PermissionChecker::forUser($request))
            ->pluck('dashboard_id')->filter();

        return DashboardWidget::query()->whereIn('dashboard_id', $dashboards)->where($column, $id)->exists();
    }

    /**
     * Batasi query pada data yang boleh dihitung bagi pemirsa: data buatan `$creatorId` (hasil `creatorScope`; null
     * berarti tanpa batas), dan log hanya untuk dokumen yang terlihat di cabang pemirsa (sama dengan `/logs`).
     */
    public static function constrainToViewer(Builder $query, ?string $creatorId): void {
        if ($creatorId !== null) {
            $query->where($query->getModel()->getTable() . '.created_by_id', $creatorId);
        }
        if ($query->getModel() instanceof Log) {
            app(CommandBranchScope::class)->constrainMorphed($query, 'loggable_type', 'loggable_id');
        }
    }

    /**
     * Penanda konteks pemirsa untuk kunci cache hasil. Kosong bila hasilnya sama untuk semua pengguna yang boleh
     * membaca; selain itu hasil bergantung cabang aktif (model ber-cabang) atau pengguna (model terbatas, log, filter yang
     * menjangkau model lain, atau data dibatasi pada buatan pengguna).
     *
     * @param  class-string<Model>  $class
     */
    public static function cacheScope(Request $request, string $class, bool $relationalFilters): string {
        $user = $request->user();
        if ($user === null) {
            return '';
        }

        $branch = $request->hasSession() ? (string) $request->session()->get('currentBranch') : '';

        // Log disaring menurut cabang aktif bagi semua pengguna, termasuk pengguna cabang utama yang sedang di cabang lain.
        if (self::isRestricted($class) || $relationalFilters || \is_a($class, Log::class, true) || self::creatorScope($request, $class) !== null) {
            return 'u' . $user->getKey() . '@' . $branch;
        }

        // Model anak tanpa kolom cabang yang barisnya disaring scope `lookup_*` (kartu stok, ToDo, jadwal penyusutan, ...).
        if (\array_any(\array_keys((new $class)->getGlobalScopes()), static fn (int|string $scope): bool => \str_starts_with((string) $scope, 'lookup_'))) {
            return 'u' . $user->getKey() . '@' . $branch;
        }

        if (\method_exists($class, 'getBranchColumn')) {
            if (! BranchAccess::isMainBranchUser($user)) {
                return 'b' . $branch;
            }

            // Angka mengikuti cabang aktif. Di cabang utama tidak ada penyaringan, jadi angkanya sama dengan pemanas cache.
            return $branch === '' || BranchAccess::isMainBranch($branch) ? '' : 'm' . $branch;
        }

        return '';
    }

    /**
     * Kolom yang dipakai widget (agregat, grup, sumbu tanggal) harus lolos `visibleFor`. Diperiksa sebelum cache
     * dibaca, karena kunci cache bisa sama untuk pengguna dengan izin berbeda.
     *
     * @param  class-string<Model>  $class
     * @param  array<mixed>  $fields
     */
    public static function fieldsVisible(Request $request, string $class, array $fields): bool {
        $hidden = \array_map(Str::lower(...), ColumnVisibility::hidden($class, PermissionChecker::forUser($request)));
        foreach ($fields as $field) {
            // `tabel.kolom` diterima `LookupColumns::match()`, jadi bandingkan nama kolomnya saja.
            if (\is_string($field) && \in_array(Str::lower(Str::afterLast($field, '.')), $hidden, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Kolom SQL untuk GROUP BY dari nama kolom atau nama relasi (kolom kunci asingnya); hanya kolom model yang
     * diizinkan (`LookupColumns`).
     *
     * @param  class-string<Model>  $class
     * @return array{column: string, meta: array<string,mixed>|null}|null
     */
    public static function groupByColumn(string $class, mixed $field): ?array {
        if (! \is_string($field) || $field === '') {
            return null;
        }

        $meta   = collect($class::getColumns(1))->keyBy('name')->all()[$field] ?? null;
        $column = $field;
        if (($meta['type'] ?? null) === 'relation' && ! empty($meta['nameOfFunction'])) {
            $relation = (new $class)->{$meta['nameOfFunction']}();
            $column   = \method_exists($relation, 'getForeignKeyName') ? $relation->getForeignKeyName() : $field;
        }

        return \in_array($column, LookupColumns::of($class), true) ? ['column' => $column, 'meta' => $meta] : null;
    }

    /**
     * Izin `select` atas model (atau model izin pengganti untuk model terjaga) hanya untuk data buatan sendiri.
     *
     * @param  class-string<Model>  $class
     */
    private static function grantsOnlyCreator(Request $request, string $class): bool {
        $checker         = PermissionChecker::forUser($request);
        $permissionModel = \method_exists($class, 'lookupPermissionModel') ? $class::lookupPermissionModel() : $class;

        return $checker->isOnlyCreator($class, Permission::Select) || $checker->isOnlyCreator($permissionModel, Permission::Select);
    }

    /** @param  class-string<Model>  $class */
    private static function isGuarded(string $class): bool {
        return \method_exists($class, 'lookupRequiresSelectPermission') && $class::lookupRequiresSelectPermission();
    }
}
