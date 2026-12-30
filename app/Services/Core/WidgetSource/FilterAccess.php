<?php

namespace App\Services\Core\WidgetSource;

use App\Services\Core\ColumnVisibility;
use App\Services\Core\FilterColumnResolver;
use App\Services\Core\PermissionChecker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Penyaring pohon filter Number Card dan Chart (SEC-18). Item filter yang kuncinya bukan kolom model sumber, atau yang
 * menjangkau model lain tanpa izin baca pengguna, dibuang sebelum sampai ke query. Bentuk item dan grup yang lolos
 * tidak diubah.
 */
final class FilterAccess {
    private const MAX_DEPTH = 8;
    private const MAX_NODES = 200;

    /**
     * `$request` null (proses sistem tanpa pengguna) hanya memeriksa keabsahan kolom, bukan izin baca model lain.
     *
     * Hasil: `relational` = ada item yang menjangkau model lain; `denied` = ada item yang menjangkau model terbatas
     * yang tidak boleh dibaca pengguna (pemanggil menolak, bukan menghitung tanpa item itu).
     *
     * @param  class-string<Model>  $class  nama kanonik
     * @param  array<string,mixed>  $tree
     * @return array{tree: array<string,mixed>, relational: bool, denied: bool}
     */
    public static function sanitize(string $class, array $tree, ?Request $request): array {
        $root = $tree['root'] ?? $tree;
        if (! self::isGroup($root)) {
            return ['tree' => [], 'relational' => false, 'denied' => false];
        }

        $state = new class
        {
            public int $nodes       = 0;
            public bool $relational = false;
            public bool $denied     = false;

            /** @var array<string,bool> */
            public array $visiting = [];
        };
        $resolver = new FilterColumnResolver($class::getColumns(1));

        return [
            'tree'       => ['root' => self::group($root, $resolver, $request, $state, 0)],
            'relational' => $state->relational,
            'denied'     => $state->denied,
        ];
    }

    /**
     * @param  array<string,mixed>  $group
     * @return array<string,mixed>
     */
    private static function group(array $group, FilterColumnResolver $resolver, ?Request $request, object $state, int $depth): array {
        $childKey = isset($group['c']) ? 'c' : 'children';
        $children = \is_array($group[$childKey] ?? null) ? $group[$childKey] : [];
        $kept     = [];

        foreach ($children as $id => $node) {
            if (! \is_array($node) || $depth >= self::MAX_DEPTH || ++$state->nodes > self::MAX_NODES) {
                continue;
            }
            if (self::isGroup($node)) {
                $kept[$id] = self::group($node, $resolver, $request, $state, $depth + 1);
            } elseif (self::itemAllowed($node, $resolver, $request, $state)) {
                $kept[$id] = $node;
            }
        }

        return [...$group, $childKey => $kept];
    }

    /** @param  array<string,mixed>  $item */
    private static function itemAllowed(array $item, FilterColumnResolver $resolver, ?Request $request, object $state): bool {
        $key   = $item['k'] ?? null;
        $value = $item['v'] ?? null;
        if (! \is_string($key) || $key === '' || ! \is_string($item['o'] ?? null)) {
            return false;
        }
        if (! self::pathAllowed($key, $value, $resolver, $request, $state, true)) {
            return false;
        }

        if (\is_array($value) && ($value['kind'] ?? null) === 'column') {
            $refs = $value['ref'] ?? null;
            $refs = \is_array($refs) ? $refs : ($refs !== null ? [$refs] : []);
            foreach ($refs as $ref) {
                if (! \is_string($ref) || $ref === '' || ! self::pathAllowed($ref, null, $resolver, $request, $state, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Tiap segmen jalur (relasi maupun kolom akhir) harus ter-resolve dari metadata model; tiap model relasi yang
     * dilalui harus model sumber sah yang boleh dibaca pengguna. `$strict` false (kolom `dependsOn` atribut): jalur
     * yang tidak ter-resolve diabaikan evaluator, jadi tidak ditolak.
     */
    private static function pathAllowed(string $path, mixed $value, FilterColumnResolver $resolver, ?Request $request, object $state, bool $strict): bool {
        $segments = \explode('.', $path);
        if (\count($segments) > 1) {
            $state->relational = true;
        }

        foreach (\array_keys($segments) as $i) {
            $column = $resolver->resolve(\implode('.', \array_slice($segments, 0, $i + 1)), $value);
            if ($column === null) {
                return ! $strict;
            }

            // Kolom `visibleFor` yang gagal: widget ditolak, bukan dihitung tanpa item itu.
            if ($request !== null && ! ColumnVisibility::allows($column, PermissionChecker::forUser($request))) {
                $state->denied = true;

                return false;
            }

            $type = $column['type'] ?? null;
            if (\in_array($type, ['relation', 'relations'], true)) {
                $state->relational = true;
                if (! self::relatedAllowed($column, $value, $request, $state)) {
                    return false;
                }
            } elseif ($type === 'attribute' && ! isset($state->visiting[$path])) {
                $state->visiting[$path] = true;
                $allowed                = true;
                foreach ((array) ($column['dependsOn'] ?? []) as $dependency) {
                    if (\is_string($dependency) && $dependency !== '') {
                        $snake = \implode('.', \array_map(fn (string $part) => Str::snake($part), \explode('.', $dependency)));
                        if (! self::pathAllowed($dependency, null, $resolver, $request, $state, false) || ! self::pathAllowed($snake, null, $resolver, $request, $state, false)) {
                            $allowed = false;

                            break;
                        }
                    }
                }
                unset($state->visiting[$path]);
                if (! $allowed) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param  array<string,mixed>  $column */
    private static function relatedAllowed(array $column, mixed $value, ?Request $request, object $state): bool {
        if (($column['typeRelation'] ?? 'basic') === 'morph') {
            $types = self::morphTypes($value);

            return $types !== [] && \count(\array_filter($types, fn ($type) => self::classAllowed($type, $request, $state))) === \count($types);
        }

        return self::classAllowed($column['related'] ?? null, $request, $state);
    }

    /**
     * Kelas yang bukan model sumber sah diabaikan seperti kolom tak dikenal. Model relasi yang dijangkau wajib boleh
     * dibaca penuh pengguna (izin `select`, bukan `only_creator`, dan aturan model terbatas); selain itu `denied`.
     */
    private static function classAllowed(mixed $class, ?Request $request, object $state): bool {
        $canonical = WidgetSourceAccess::canonical($class);
        if ($canonical === null) {
            return false;
        }
        if ($request !== null && ! WidgetSourceAccess::canReadFully($request, $canonical)) {
            $state->denied = true;

            return false;
        }

        return true;
    }

    /** @return list<mixed> */
    private static function morphTypes(mixed $value): array {
        if (! \is_array($value)) {
            return [];
        }
        $pairs = isset($value['id']) ? [$value] : \array_filter($value, fn ($item) => \is_array($item) && isset($item['id']));

        return \array_values(\array_map(fn ($pair) => $pair['type'] ?? null, $pairs));
    }

    private static function isGroup(mixed $node): bool {
        return \is_array($node) && (isset($node['c']) || isset($node['children']));
    }
}
