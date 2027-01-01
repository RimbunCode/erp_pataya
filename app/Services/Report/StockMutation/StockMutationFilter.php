<?php

namespace App\Services\Report\StockMutation;

use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Warehouse;
use App\Services\Report\ReportFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filter dasar Laporan Mutasi Stock (Req 9.2): rentang tanggal transaksi, item,
 * dan gudang. Rentang tanggal bersifat inklusif pada kedua ujungnya, dari awal hari
 * `date_from` sampai akhir hari `date_to`.
 */
final class StockMutationFilter extends ReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = ['date_from', 'date_to', 'item_variant_id', 'warehouse_id'];

    public function __construct(
        private ?string $dateFrom = null,
        private ?string $dateTo = null,
        private ?string $itemVariantId = null,
        private ?string $warehouseId = null,
    ) {}

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self(
            dateFrom: $values['date_from'] ?? null,
            dateTo: $values['date_to'] ?? null,
            itemVariantId: $values['item_variant_id'] ?? null,
            warehouseId: $values['warehouse_id'] ?? null,
        );
    }

    public function applyTo(Builder $query): Builder {
        return $this->whereDayRange($query, $this->dateFrom, $this->dateTo)
            ->when($this->itemVariantId, fn (Builder $q, string $value) => $q->where('item_variant_id', $value))
            ->when($this->warehouseId, fn (Builder $q, string $value) => $q->where('warehouse_id', $value));
    }

    public function toSummary(): array {
        $summary = [];

        if ($this->dateFrom !== null) {
            $summary[__('report.filter.date_from')] = $this->dateFrom;
        }
        if ($this->dateTo !== null) {
            $summary[__('report.filter.date_to')] = $this->dateTo;
        }
        if ($this->itemVariantId !== null) {
            $summary[__('report.filter.item')] = (string) (ItemVariant::query()->whereKey($this->itemVariantId)->value('code') ?? $this->itemVariantId);
        }
        if ($this->warehouseId !== null) {
            $summary[__('report.filter.warehouse')] = (string) (Warehouse::query()->whereKey($this->warehouseId)->value('name') ?? $this->warehouseId);
        }

        return $summary;
    }
}
