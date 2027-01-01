<?php

namespace App\Traits;

use App\Services\Core\HaveTransactionsSyncService;
use Illuminate\Validation\ValidationException;

/**
 * Untuk master tanpa kolom `have_transactions` (negara, mata uang): foreign key-nya mengosongkan rujukan (`nullOnDelete`) atau
 * menjawab 500, jadi penghapusan ditolak lebih dulu (QA 1 Januari 2027, Y2-2 dan Y2-3).
 */
trait RefusesDeleteWhenReferenced {
    protected static function bootRefusesDeleteWhenReferenced(): void {
        static::deleting(function (self $model): void {
            if (app(HaveTransactionsSyncService::class)->isForeignKeyReferenced($model->getTable(), (string) $model->getKey())) {
                throw ValidationException::withMessages(['delete' => __('core/errors.delete_blocked')]);
            }
        });
    }
}
