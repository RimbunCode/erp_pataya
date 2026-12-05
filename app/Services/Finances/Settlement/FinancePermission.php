<?php

namespace App\Services\Finances\Settlement;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Pemeriksaan izin model tanpa menghentikan request (Finance Fase 4, Task 10), memakai izin sesi yang sama dengan
 * controller (`_checkPermission`), termasuk izin "hanya milik sendiri".
 */
final class FinancePermission {
    /**
     * @param  class-string<Model>  $model
     * @param  Model|null  $record  bila izinnya "hanya milik sendiri", record harus dibuat pengguna ini
     */
    public static function allows(string $model, string $action, ?Model $record = null): bool {
        $onlyCreator = self::onlyCreator($model, $action);
        if ($onlyCreator === null) {
            return false;
        }

        return ! $onlyCreator || $record === null || (string) $record->getAttribute('created_by_id') === (string) Auth::id();
    }

    /**
     * @param  class-string<Model>  $model
     * @return bool|null null = tidak punya izin; true = hanya record milik sendiri
     */
    public static function onlyCreator(string $model, string $action): ?bool {
        try {
            return $model::_checkPermission($action);
        } catch (HttpException) {
            return null;
        }
    }
}
