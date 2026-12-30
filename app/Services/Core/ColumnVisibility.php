<?php

namespace App\Services\Core;

use App\Services\Core\Lookup\LookupRelations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Aturan `visibleFor` untuk jalur baca yang tidak lewat endpoint lookup: daftar beserta relasinya, filter, widget,
 * dan log. `getColumns()` tidak menyaring sendiri, jadi setiap jalur baca memanggil kelas ini.
 */
final class ColumnVisibility {
    /** @param  array<string,mixed>  $column  entri `getColumns()` */
    public static function allows(array $column, PermissionChecker $permissions): bool {
        return empty($column['visibleFor']) || $permissions->satisfies((array) $column['visibleFor']);
    }

    /**
     * Nama (kolom, relasi snake, dan method relasi) yang tidak boleh keluar untuk model ini.
     *
     * @return list<string>
     */
    public static function hidden(string $model, PermissionChecker $permissions): array {
        $hidden = [];
        foreach (\method_exists($model, 'getColumns') ? $model::getColumns(1, true) : [] as $column) {
            if (! self::allows($column, $permissions)) {
                \array_push($hidden, $column['name'], $column['nameOfFunction'] ?? $column['name']);
            }
        }

        return \array_values(\array_unique($hidden));
    }

    /** Sembunyikan kolom terbatas pada model beserta semua relasi yang sudah dimuat. */
    public static function redact(iterable|Model|null $models, PermissionChecker $permissions): void {
        $cache = [];
        $seen  = new \SplObjectStorage;
        $walk  = function (mixed $node) use (&$walk, &$cache, $seen, $permissions): void {
            if ($node instanceof Model) {
                if ($seen->offsetExists($node)) {
                    return;
                }
                $seen->offsetSet($node);
                $hidden = $cache[$node::class] ??= self::hidden($node::class, $permissions);
                if ($hidden !== []) {
                    $node->makeHidden($hidden);
                }
                foreach ($node->getRelations() as $related) {
                    $walk($related);
                }
            } elseif (\is_iterable($node)) {
                foreach ($node as $item) {
                    $walk($item);
                }
            }
        };
        $walk($models);
    }

    /**
     * Sama seperti `redact`, untuk snapshot array (log aktivitas): kunci kolom terbatas dibuang, relasi ditelusuri.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function redactArray(string $model, array $data, PermissionChecker $permissions): array {
        if (\array_is_list($data)) {
            return \array_map(fn ($item) => \is_array($item) ? self::redactArray($model, $item, $permissions) : $item, $data);
        }

        foreach (self::hidden($model, $permissions) as $name) {
            unset($data[$name], $data[Str::snake($name)]);
        }
        foreach (LookupRelations::declared($model) as $name => $relation) {
            foreach ([$name, Str::snake($name)] as $key) {
                if ($relation['related'] !== null && \is_array($data[$key] ?? null)) {
                    $data[$key] = self::redactArray($relation['related'], $data[$key], $permissions);
                }
            }
        }

        // Relasi morph: kelasnya ada di kunci `{nama}_type` snapshot yang sama.
        foreach ($data as $key => $value) {
            $type = \is_array($value) ? ($data[Str::snake($key) . '_type'] ?? null) : null;
            if (\is_string($type) && \is_subclass_of($type, Model::class)) {
                $data[$key] = self::redactArray($type, $value, $permissions);
            }
        }

        return $data;
    }

    /**
     * Jalur kolom (`items.basic_rate`, `items`) boleh dipakai hanya bila setiap segmennya lolos `visibleFor`.
     * Segmen yang tidak dikenal diabaikan di sini; keabsahannya diperiksa pemanggil.
     */
    public static function allowsPath(FilterColumnResolver $resolver, string $path, mixed $value, PermissionChecker $permissions): bool {
        $segments = \explode('.', $path);
        foreach (\array_keys($segments) as $i) {
            $column = $resolver->resolve(\implode('.', \array_slice($segments, 0, $i + 1)), $value);
            if ($column !== null && ! self::allows($column, $permissions)) {
                return false;
            }
        }

        return true;
    }
}
