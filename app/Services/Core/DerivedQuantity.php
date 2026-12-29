<?php

namespace App\Services\Core;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Satu jalan untuk menulis kolom kuantitas pemenuhan (`received`/`billed`/`delivered`/`returned_quantity`), sumber kolom
 * generated `unreceived`/`undelivered`/`unbilled`. Hasil konversi satuan (12 x 1/12) dibulatkan 6 desimal dan dirapatkan
 * ke 0 atau `quantity` baris bila selisihnya di bawah 0,0001, toleransi yang sama dengan status dokumen.
 */
final class DerivedQuantity {
    public static function add(Model $row, string $column, float $delta): void {
        DB::transaction(function () use ($row, $column, $delta): void {
            $locked = $row->newQueryWithoutScopes()->whereKey($row->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $limit = $locked->getAttribute('quantity');
            $value = self::normalize((float) $locked->getAttribute($column) + $delta, $limit === null ? null : (float) $limit);
            $locked->update([$column => $value]);
            $row->setAttribute($column, $value);
            $row->syncOriginalAttribute($column);
        });
    }

    public static function normalize(float $value, ?float $limit = null): float {
        $value = max(0.0, round($value, 6));
        foreach ([0.0, $limit] as $target) {
            if ($target !== null && abs($value - $target) < 0.0001) {
                return $target;
            }
        }

        return $value;
    }
}
