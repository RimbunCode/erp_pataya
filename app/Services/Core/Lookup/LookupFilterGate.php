<?php

namespace App\Services\Core\Lookup;

use App\Enums\Permission;
use App\Services\Core\PermissionChecker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Kolom yang boleh dipakai menyaring, mengurutkan, atau mencari di endpoint lookup umum. Jumlah baris yang cocok
 * mengungkap isi kolom walau kolomnya tidak ikut dikirim, jadi aturannya mengikuti aturan kolom lookup:
 *
 * - `visibleFor` yang gagal selalu ditolak;
 * - dengan izin `select` atas modelnya (bukan "hanya milik sendiri"), kolom lain boleh: isinya sudah terlihat di halaman model itu;
 * - tanpa izin itu hanya kolom yang boleh dikirim (`linkable`, `templateLink`) dan kolom penyaring form: relasi, id, jenis
 *   (`*_type`), tanggal, ya/tidak, status, dan pilihan. Angka dan teks bebas ditolak.
 */
final class LookupFilterGate {
    private const FILTER_TYPES = ['relation', 'relations', 'boolean', 'date', 'datetime', 'formStatus', 'formStatuses', 'enum'];

    /**
     * @param  class-string  $model  model pemilik kolom
     * @param  array<string, mixed>  $column  entri `getColumns()`
     */
    public static function allows(string $model, array $column, ?PermissionChecker $permissions = null): bool {
        $permissions ??= PermissionChecker::forUser(request());
        if (! empty($column['visibleFor']) && ! $permissions->satisfies((array) $column['visibleFor'])) {
            return false;
        }

        $name = (string) ($column['name'] ?? '');

        return ($column['linkable'] ?? false) === true
            || isset($column['valueTrans'])
            || \in_array($column['type'] ?? null, self::FILTER_TYPES, true)
            || $name === 'id' || Str::endsWith($name, ['_id', '_type']) || Str::startsWith($name, 'is_')
            || (\is_subclass_of($model, Model::class) && $name === (new $model)->getKeyName())
            || self::isDisplayed($model, $name)
            || ($permissions->can($model, Permission::Select) && ! $permissions->isOnlyCreator($model, Permission::Select));
    }

    /** Versi nama kolom (`kolom` atau `tabel.kolom` milik model) yang sudah lolos `LookupColumns::match()`. */
    public static function allowsName(string $model, string $name): bool {
        $name = Str::afterLast($name, '.');
        if (! \method_exists($model, 'getColumns')) {
            return $name === (new $model)->getKeyName();
        }
        foreach ($model::getColumns(1, true) as $column) {
            if (($column['name'] ?? null) === $name) {
                return self::allows($model, $column);
            }
        }

        return $name === (new $model)->getKeyName();
    }

    private static function isDisplayed(string $model, string $name): bool {
        return \method_exists($model, 'templateLink')
            && \preg_match('/[:{]' . \preg_quote($name, '/') . '\b/', (string) $model::templateLink()) === 1;
    }
}
