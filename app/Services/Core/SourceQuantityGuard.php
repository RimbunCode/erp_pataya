<?php

namespace App\Services\Core;

use App\Enums\FormStatus;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\CRM\Quotation;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Jumlah Sales Order dan Internal Order tidak boleh melebihi dokumen sumbernya (Quotation, Work Order, sparepart Asset
 * Service), dihitung per barang lintas pesanan yang diajukan. Barang yang tidak ada di sumber tidak dibatasi.
 */
final class SourceQuantityGuard {
    /** Pesanan => [tabel baris, tabel header, kunci ke header]. */
    private const ORDERS = [
        SalesOrder::class    => ['sales_order_items', 'sales_orders', 'sales_order_id'],
        InternalOrder::class => ['internal_order_items', 'internal_orders', 'internal_order_id'],
    ];

    /**
     * Dipanggil di dalam transaksi ajukan atau setujui. Sumber dikunci sebelum pesanan lain dibaca.
     *
     * @return list<string> pesan per barang yang melebihi sumber
     */
    public static function errors(SalesOrder|InternalOrder $order): array {
        $errors  = [];
        $sources = self::sourcesOf($order);
        // Semua sumber dikunci sebelum pembacaan biasa pertama (snapshot MariaDB).
        foreach ($sources as [$type, $id]) {
            DB::table((new $type)->getTable())->where('id', $id)->lockForUpdate()->value('id');
        }
        foreach ($sources as [$type, $id]) {
            $required = self::sourceLines($type, $id)->groupBy('item_id');
            if ($required->isEmpty()) {
                continue;
            }
            $lines = self::orderedLines($type, $id, $order->id);
            foreach ($lines->where('order_id', $order->id)->pluck('item_id')->unique() as $itemId) {
                $source = $required->get($itemId);
                if ($source === null) {
                    continue;
                }
                // Baris tanpa satuan (Quotation) dianggap faktor 1.
                $sum       = fn (Collection $rows): float => $rows->sum(fn (object $line): float => (float) $line->quantity * ((float) $line->conversion_factor ?: 1));
                $available = $sum($source);
                $ordered   = $sum($lines->where('item_id', $itemId));
                if (round($ordered - $available, 4) > 0) {
                    $errors[] = __('core/errors.source_quantity_exceeded', [
                        'item'      => ItemVariant::query()->withoutGlobalScopes()->find($itemId)?->code ?? $itemId,
                        'remaining' => round(max(0, $available - ($ordered - $sum($lines->where('item_id', $itemId)->where('order_id', $order->id)))), 4),
                    ]);
                }
            }
        }

        return [...$errors, ...self::reusedConsumedItemErrors($order)];
    }

    /**
     * Sparepart Asset Service sudah dipakai pesanan lain yang diajukan (bukan draft, ditolak, atau batal). Draft diabaikan.
     */
    public static function consumedItemInUse(string $consumedId, ?string $exceptLineId = null, ?string $exceptOrderId = null): bool {
        foreach (self::ORDERS as [$lines, $headers, $key]) {
            $query = DB::table($lines)
                ->join($headers, "{$headers}.id", '=', "{$lines}.{$key}")
                ->whereNull("{$headers}.deleted_at")
                ->whereNull("{$lines}.deleted_at")
                ->where("{$lines}.referenceable_type", AssetServiceConsumedItem::class)
                ->where("{$lines}.referenceable_id", $consumedId)
                ->when($exceptLineId !== null, fn (Builder $query) => $query->where("{$lines}.id", '!=', $exceptLineId))
                ->when($exceptOrderId !== null, fn (Builder $query) => $query->where("{$headers}.id", '!=', $exceptOrderId));
            self::whereSubmitted($query, $headers);
            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Dua draft boleh memuat sparepart yang sama, jadi aturan satu kali pakai diperiksa lagi saat ajukan dan setujui. */
    private static function reusedConsumedItemErrors(SalesOrder|InternalOrder $order): array {
        [$lines, , $key] = self::ORDERS[$order::class];
        $ids             = DB::table($lines)->where($key, $order->id)->whereNull('deleted_at')
            ->where('referenceable_type', AssetServiceConsumedItem::class)
            ->pluck('referenceable_id');
        $reused = $ids->duplicates()->isNotEmpty()
            || $ids->contains(fn (string $id): bool => self::consumedItemInUse($id, exceptOrderId: $order->id));

        return $reused ? [__('sales/salesOrder.referenceable_already_used')] : [];
    }

    public static function whereSubmitted(Builder $query, string $headers): void {
        $query->where(function (Builder $query) use ($headers): void {
            foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
                $query->whereJsonDoesntContain("{$headers}.status", $inactive->value);
            }
        });
    }

    /**
     * Baris pesanan yang memakai sumber itu: diajukan (bukan draft, ditolak, atau batal), ditambah pesanan yang sedang
     * diproses.
     *
     * @return Collection<int, object{order_id: string, item_id: string, quantity: float, conversion_factor: ?float}>
     */
    public static function orderedLines(string $type, string $id, ?string $currentOrderId = null): Collection {
        $consumedIds = $type === AssetService::class
            ? DB::table('asset_service_consumed_items')->where('asset_service_id', $id)->pluck('id')->all()
            : [];

        $workLineIds = $type === WorkOrder::class
            ? DB::table('work_order_items')->where('work_order_id', $id)->pluck('id')->all()
            : [];

        return collect(self::ORDERS)->flatMap(function (array $tables) use ($type, $id, $currentOrderId, $consumedIds, $workLineIds): Collection {
            [$lines, $headers, $key] = $tables;

            return DB::table($lines)
                ->join($headers, "{$headers}.id", '=', "{$lines}.{$key}")
                ->whereNull("{$headers}.deleted_at")
                ->whereNull("{$lines}.deleted_at")
                ->where(function (Builder $query) use ($lines, $headers, $type, $id, $consumedIds, $workLineIds): void {
                    $query->where(fn (Builder $query) => $query->where("{$headers}.referenceable_type", $type)->where("{$headers}.referenceable_id", $id));
                    if ($type === WorkOrder::class) {
                        $query->orWhere(fn (Builder $query) => $query->where("{$lines}.referenceable_type", WorkOrderItem::class)->whereIn("{$lines}.referenceable_id", $workLineIds));
                    }
                    if ($type === AssetService::class) {
                        $query->orWhere(fn (Builder $query) => $query->where("{$lines}.referenceable_type", $type)->where("{$lines}.referenceable_id", $id))
                            ->orWhere(fn (Builder $query) => $query->where("{$lines}.referenceable_type", AssetServiceConsumedItem::class)->whereIn("{$lines}.referenceable_id", $consumedIds));
                    }
                })
                ->where(function (Builder $query) use ($headers, $currentOrderId): void {
                    $query->where(fn (Builder $query) => self::whereSubmitted($query, $headers))
                        ->orWhere("{$headers}.id", $currentOrderId);
                })
                ->get(["{$headers}.id as order_id", "{$lines}.item_id", "{$lines}.quantity", "{$lines}.conversion_factor"]);
        });
    }

    /** @return list<array{0: class-string, 1: string}> */
    private static function sourcesOf(SalesOrder|InternalOrder $order): array {
        $sources = [];
        if (\in_array($order->referenceable_type, [Quotation::class, WorkOrder::class, AssetService::class], true)) {
            $sources[$order->referenceable_id] = [$order->referenceable_type, $order->referenceable_id];
        }

        // Tautan Work Order dan Asset Service yang hanya ada di baris. Semua bacaan berkunci, termasuk barisnya: bacaan
        // biasa (juga di dalam subquery) membentuk snapshot MariaDB sebelum sumber terkunci.
        [$lines, , $key] = self::ORDERS[$order::class];
        $rows            = DB::table($lines)->where($key, $order->id)->whereNull('deleted_at')
            ->whereIn('referenceable_type', [WorkOrderItem::class, AssetService::class, AssetServiceConsumedItem::class])
            ->lockForUpdate()
            ->get(['referenceable_type', 'referenceable_id']);
        $workOrderIds = DB::table('work_order_items')
            ->whereIn('id', $rows->where('referenceable_type', WorkOrderItem::class)->pluck('referenceable_id'))
            ->sharedLock()
            ->pluck('work_order_id');
        foreach ($workOrderIds as $workOrderId) {
            $sources[$workOrderId] = [WorkOrder::class, $workOrderId];
        }
        $serviceIds = $rows->where('referenceable_type', AssetService::class)->pluck('referenceable_id')
            ->merge(DB::table('asset_service_consumed_items')
                ->whereIn('id', $rows->where('referenceable_type', AssetServiceConsumedItem::class)->pluck('referenceable_id'))
                ->sharedLock()
                ->pluck('asset_service_id'));
        foreach ($serviceIds as $serviceId) {
            $sources[$serviceId] = [AssetService::class, $serviceId];
        }

        // Urutan kunci tetap, supaya dua pesanan tidak saling menunggu.
        ksort($sources);

        return array_values($sources);
    }

    /** @return Collection<int, object{item_id: string, quantity: float, conversion_factor: ?float}> */
    private static function sourceLines(string $type, string $id): Collection {
        return match ($type) {
            WorkOrder::class => DB::table('work_order_items')->where('work_order_id', $id)->whereNull('deleted_at')->whereNotNull('item_variant_id')
                ->get(['item_variant_id as item_id', 'quantity', DB::raw('coalesce(conversion_factor, 1) as conversion_factor')]),
            Quotation::class => self::linesWithUnit('quotation_items', 'quotation_id', $id),
            default          => self::linesWithUnit('asset_service_consumed_items', 'asset_service_id', $id),
        };
    }

    private static function linesWithUnit(string $table, string $key, string $id): Collection {
        return DB::table($table)
            ->leftJoin('item_units', 'item_units.id', '=', "{$table}.item_unit_id")
            ->where("{$table}.{$key}", $id)
            ->whereNull("{$table}.deleted_at")
            ->get(["{$table}.item_id", "{$table}.quantity", 'item_units.conversion_factor']);
    }
}
