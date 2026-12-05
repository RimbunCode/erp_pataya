<?php

namespace App\Services\Core\Lookup;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Daftar-izin nama relasi dari request. Nama yang boleh sampai ke `with()`, `load()`, atau dipanggil di model hanya
 * relasi yang dideklarasikan: entri relasi pada metadata `getColumns()` (berasal dari `configColumns`) dan daftar
 * developer di `developerRelationPaths()` (`loadRelationsOnShow()`, `$with`, `$parentRelation`, relasi submitable).
 * Tidak ada method yang dipanggil untuk mencari tahu apakah sebuah nama dari request itu relasi.
 */
final class LookupRelations {
    private const PATH = '/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)*$/D';

    /**
     * @return array<string, array{method: string, related: class-string|null}> nama method dan nama snake => relasi;
     *                                                                          `related` null untuk morph
     */
    public static function declared(string $model): array {
        if (! \is_subclass_of($model, Model::class)) {
            return [];
        }

        $relations = [];
        foreach (\method_exists($model, 'getColumns') ? $model::getColumns(1, true) : [] as $column) {
            if (! isset($column['nameOfFunction'])) {
                continue;
            }
            $isMorph = ($column['typeRelation'] ?? null) === 'morph';
            $entry   = ['method' => $column['nameOfFunction'], 'related' => $isMorph ? null : ($column['related'] ?? null)];

            $relations[$column['name']]           = $entry;
            $relations[$column['nameOfFunction']] = $entry;
        }

        // Relasi yang dideklarasikan developer di luar `configColumns`: kelas anaknya tak diketahui, jadi tanpa turunan.
        foreach (self::developerPaths($model) as $name) {
            if (! \str_contains($name, '.')) {
                $relations[$name] ??= ['method' => $name, 'related' => null];
            }
        }

        return $relations;
    }

    /** @return list<string> daftar buatan developer: `developerRelationPaths()` dan eager load bawaan `$with` */
    private static function developerPaths(string $model): array {
        if (! \is_subclass_of($model, Model::class)) {
            return [];
        }

        return \array_values(\array_unique([
            ...(\method_exists($model, 'developerRelationPaths') ? $model::developerRelationPaths() : []),
            ...\array_filter((new \ReflectionClass($model))->getDefaultProperties()['with'] ?? [], 'is_string'),
        ]));
    }

    /**
     * Resolusi satu path (`items.item`). Morph hanya boleh di segmen terakhir karena kelas anaknya tidak diketahui.
     *
     * @return array{path: string, related: class-string|null}|null null bila ada segmen yang tidak dideklarasikan
     */
    public static function resolve(string $model, mixed $path): ?array {
        if (! \is_string($path) || \preg_match(self::PATH, $path) !== 1) {
            return null;
        }
        // Path bertitik yang ditulis developer apa adanya (mis. di `loadRelationsOnShow()`).
        if (\str_contains($path, '.') && \in_array($path, self::developerPaths($model), true)) {
            return ['path' => $path, 'related' => null];
        }

        $methods = [];
        $current = $model;
        foreach (\explode('.', $path) as $segment) {
            $relation = $current === null ? null : (self::declared($current)[$segment] ?? null);
            if ($relation === null) {
                return null;
            }
            $methods[] = $relation['method'];
            $current   = $relation['related'];
        }

        return ['path' => \implode('.', $methods), 'related' => $current];
    }

    /**
     * Saring parameter `with` dari request menjadi daftar path relasi yang dideklarasikan. Nama lain dibuang tanpa
     * pernah dipanggil; nilai pada bentuk asosiatif (Eloquent menjalankannya sebagai callable) tidak pernah diteruskan.
     *
     * @return list<string>
     */
    public static function sanitize(string $model, mixed $with): array {
        $paths = [];
        foreach (self::flatten((array) $with) as $path) {
            $resolved = self::resolve($model, $path);
            if ($resolved !== null) {
                $paths[] = $resolved['path'];
            }
        }

        return \array_values(\array_unique($paths));
    }

    /**
     * Ganti `with` pada request dengan hasil saringan, supaya semua pemakai sesudahnya (`with`, `load`,
     * `getRelationKeys`) hanya melihat relasi yang dideklarasikan. `*` (semua relasi) dipertahankan.
     */
    public static function sanitizeRequest(Request $request, string $model): void {
        if (! $request->has('with')) {
            return;
        }
        $with  = (array) $request->input('with');
        $clean = \in_array('*', $with, true) ? ['*'] : self::sanitize($model, $with);

        $request->offsetUnset('with');
        $request->query->remove('with');
        if ($clean !== []) {
            $request->merge(['with' => $clean]);
        }
    }

    /** True bila `$method` boleh dipanggil pada model sebagai relasi. */
    public static function isDeclared(string $model, string $method): bool {
        return isset(self::declared($model)[$method]);
    }

    /** @return list<mixed> */
    private static function flatten(array $with, string $prefix = ''): array {
        $paths = [];
        foreach ($with as $key => $value) {
            if (\is_int($key)) {
                $paths[] = \is_string($value) ? $prefix . $value : null;

                continue;
            }
            $paths[] = $prefix . $key;
            if (\is_array($value)) {
                $paths = [...$paths, ...self::flatten($value, $prefix . $key . '.')];
            }
        }

        return $paths;
    }
}
