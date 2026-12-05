<?php

namespace App\Services\Core\Lookup;

use App\Services\Core\SchemaColumnCache;
use Illuminate\Database\Eloquent\Model;

/**
 * Daftar-izin nama kolom dari request atau konfigurasi buatan pengguna: hanya kolom tabel milik model yang tidak
 * `$hidden` (password, token). Nama lain tidak pernah sampai ke SQL.
 */
final class LookupColumns {
    /** @return list<string> */
    public static function of(string $model): array {
        if (! \is_subclass_of($model, Model::class)) {
            return [];
        }
        $instance = new $model;

        return \array_values(\array_diff(SchemaColumnCache::columns($instance->getTable()), $instance->getHidden()));
    }

    /**
     * `kolom` atau `tabel.kolom` milik model, dikembalikan apa adanya; selain itu null.
     */
    public static function match(string $model, mixed $name): ?string {
        if (! \is_string($name)) {
            return null;
        }
        $columns = self::of($model);
        if (\in_array($name, $columns, true)) {
            return $name;
        }
        $prefix = $columns === [] ? null : (new $model)->getTable() . '.';

        return $prefix !== null && \str_starts_with($name, $prefix) && \in_array(\substr($name, \strlen($prefix)), $columns, true) ? $name : null;
    }

    /**
     * @return list<string> nama yang lolos `match()`
     */
    public static function filter(string $model, mixed $names): array {
        return \array_values(\array_filter((array) $names, fn ($name) => self::match($model, $name) !== null));
    }
}
