<?php

namespace App\Services\Core\Lookup;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

/**
 * Pemeriksaan parameter `joins` pada route `model`. `joins` memakai nama tabel mentah sehingga melewati izin dan scope
 * model, jadi berlaku daftar-izin:
 *
 * - tabel harus milik model yang berelasi (dideklarasikan, ke salah satu arah) dengan model yang diminta;
 * - tabel data keuangan dan tabel kredensial selalu ditolak (403);
 * - kondisi hanya boleh memakai `tabel.kolom` yang tidak `$hidden` milik model yang diminta atau yang di-join;
 * - alias tabel dan `columns` tidak diterima: kolom tabel yang di-join tidak pernah ikut di-SELECT.
 */
final class LookupJoinGate {
    private const TYPES             = ['inner', 'left', 'right', 'cross'];
    private const OPERATORS         = ['=', '!=', '<>', '<', '<=', '>', '>='];
    private const CREDENTIAL_TABLES = ['users', 'user_providers'];
    private const TABLE             = '/^([A-Za-z0-9_]+)(\s+as\s+[A-Za-z0-9_]+)?$/iD';

    /**
     * @param  class-string<Model>  $model  model yang diminta
     */
    public static function validate(string $model, mixed $joins): void {
        self::require(\is_array($joins));
        $forbidden = [...self::CREDENTIAL_TABLES, ...FinancialData::tables()];
        $models    = [(new $model)->getTable() => $model];

        foreach ($joins as $table => $join) {
            self::require(\preg_match(self::TABLE, (string) $table, $matches) === 1);
            abort_if(\in_array(\strtolower($matches[1]), $forbidden, true), 403);
            self::require(! isset($matches[2]));
            $related = self::relatedModel($model, (string) $table);
            self::require($related !== null);
            $models[$table] = $related;
        }

        foreach ($joins as $join) {
            self::require(\is_array($join) && \array_diff(\array_keys($join), ['on', 'type']) === []);
            self::require(\is_array($join['on'] ?? null) && $join['on'] !== []);
            self::require(\in_array(\strtolower(self::text($join['type'] ?? 'inner')), self::TYPES, true));

            $on = $join['on'];
            if (\array_is_list($on)) {
                self::require(\count($on) === 3 && \in_array($on[1], self::OPERATORS, true));
                self::column($models, $on[0]);
                self::column($models, $on[2]);
            } else {
                self::conditions($models, $on);
            }
        }
    }

    /**
     * Model pemilik `$table` yang berelasi dengan `$model`: relasi dideklarasikan pada `$model`, atau relasi
     * dideklarasikan pada model pemilik tabel yang menunjuk balik ke `$model`.
     *
     * @return class-string<Model>|null
     */
    private static function relatedModel(string $model, string $table): ?string {
        foreach (LookupRelations::declared($model) as $relation) {
            if ($relation['related'] !== null && (new $relation['related'])->getTable() === $table) {
                return $relation['related'];
            }
        }

        foreach (File::allFiles(app_path('Models')) as $file) {
            $candidate = 'App\\Models\\' . \str_replace(['/', '\\'], '\\', \substr($file->getRelativePathname(), 0, -4));
            if (! \is_subclass_of($candidate, Model::class) || (new \ReflectionClass($candidate))->isAbstract() || (new $candidate)->getTable() !== $table) {
                continue;
            }
            foreach (LookupRelations::declared($candidate) as $relation) {
                if ($relation['related'] === $model) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Bentuk objek: `{"or"|"and": {...}}` atau `{"tabel.kolom"|"raw(tabel.kolom)": nilai|{operator: nilai}}`.
     *
     * @param  array<string, class-string<Model>>  $models  tabel => model
     */
    private static function conditions(array $models, mixed $conditions): void {
        self::require(\is_array($conditions));
        foreach ($conditions as $key => $value) {
            $key = self::withoutIndex((string) $key);
            if ($key === 'or' || $key === 'and') {
                self::conditions($models, $value);

                continue;
            }
            self::column($models, \preg_replace('/^raw\((.+)\)$/D', '$1', $key));
            if (\is_array($value)) {
                self::operators($models, $value);
            }
        }
    }

    /** @param  array<string, class-string<Model>>  $models */
    private static function operators(array $models, array $operators): void {
        foreach ($operators as $operator => $value) {
            $operator = self::withoutIndex((string) $operator);
            if (\in_array($operator, ['or', 'and', 'column'], true) && \is_array($value)) {
                self::operators($models, $value);
            } elseif ($operator === 'column') {
                self::column($models, $value);
            }
        }
    }

    /** @param  array<string, class-string<Model>>  $models */
    private static function column(array $models, mixed $column): void {
        $parts = \explode('.', self::text($column));
        self::require(\count($parts) === 2 && isset($models[$parts[0]]) && \in_array($parts[1], LookupColumns::of($models[$parts[0]]), true));
    }

    private static function withoutIndex(string $key): string {
        return \preg_match('/^([^\[\]]+)/', $key, $matches) === 1 ? $matches[1] : '';
    }

    private static function text(mixed $value): string {
        return \is_string($value) ? $value : '';
    }

    private static function require(bool $valid): void {
        abort_unless($valid, 422, 'Invalid joins parameter.');
    }
}
