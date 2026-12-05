<?php

namespace App\Services\Core\Lookup;

use Illuminate\Database\Eloquent\Model;

/**
 * Pengganti `data_get()` untuk path buatan pengguna (token dan `recipient_path` templat email). Membaca nama yang tak
 * dikenal pada model membuat Eloquent memanggil method bernama sama (mis. `forceDeleteQuietly`), jadi pada setiap model
 * segmen wajib atribut, relasi yang sudah dimuat, atau relasi yang dideklarasikan. Atribut `$hidden` (password, token)
 * tidak pernah keluar.
 */
final class LookupValue {
    /**
     * @param  list<string>  $segments
     */
    public static function read(mixed $value, array $segments): mixed {
        foreach ($segments as $segment) {
            if ($value instanceof Model && ! self::readable($value, $segment)) {
                return null;
            }
            $value = data_get($value, [$segment]);
        }

        return $value;
    }

    private static function readable(Model $model, string $name): bool {
        return ! \in_array($name, $model->getHidden(), true)
            && ($model->relationLoaded($name) || $model->hasAttribute($name) || LookupRelations::isDeclared($model::class, $name));
    }
}
