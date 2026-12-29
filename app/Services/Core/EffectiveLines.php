<?php

namespace App\Services\Core;

use App\Enums\FormStatus;
use App\Models\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Baris dokumen turunan yang berlaku, untuk sinkron baris pesanan. */
class EffectiveLines {
    /** Status dokumen yang sudah disetujui. Daftar sah, supaya draft dan `need_approval` tidak ikut terhitung. */
    private const IN_EFFECT = [
        FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID, FormStatus::OVERDUE,
        FormStatus::RECEIVED, FormStatus::DELIVERED, FormStatus::RETURNED,
    ];

    /**
     * Baris milik dokumen yang berlaku (sudah disetujui, tidak batal), bukan retur, dengan `quantity`
     * (hanya di memori) bersih dari retur yang berlaku. `return_row_ids` memuat baris retur yang mengurangi.
     *
     * @param  string  $parent  nama relasi header, mis. `purchaseInvoice`
     */
    public static function of(Builder $query, string $parent): Collection {
        $rows = $query->with($parent)->get()
            ->filter(fn (Model $row): bool => self::inEffect($row->$parent) && $row->$parent->return_against_id === null);

        $returns = $query->getModel()->newQuery()
            ->whereIn('return_against_item_id', $rows->modelKeys())
            ->with($parent)
            ->get()
            ->filter(fn (Model $row): bool => self::inEffect($row->$parent))
            ->groupBy('return_against_item_id');

        return $rows->each(function (Model $row) use ($returns): void {
            $returned = $returns->get($row->getKey(), new Collection);
            $quantity = (float) $row->quantity - $returned->sum(
                fn (Model $line): float => (float) $line->quantity * (float) ($line->conversion_factor ?: 1) / (float) ($row->conversion_factor ?: 1),
            );
            $row->quantity = round($quantity, 6);
            $row->setAttribute('return_row_ids', $returned->modelKeys());
        })->filter(fn (Model $row): bool => (float) $row->quantity > 0);
    }

    private static function inEffect(?Model $document): bool {
        return $document !== null && collect((array) $document->status)->contains(
            fn ($status): bool => \in_array($status instanceof FormStatus ? $status : FormStatus::tryFrom((string) $status), self::IN_EFFECT, true),
        );
    }
}
