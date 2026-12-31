<?php

namespace App\Models\Inventory;

use App\Enums\FormStatus;
use App\Enums\Permission;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\AdditionalCost;
use App\Models\Model;
use App\Services\Core\ColumnVisibility;
use App\Services\Core\PermissionChecker;
use App\Services\Inventory\StockEntryService;
use App\Traits\DataTable;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockEntry extends Model {
    use DataTable, HasUlids, SoftDeletes, Submitable;

    public static string $service = StockEntryService::class;
    public string $formComponent  = 'Inventory/StockEntries/Form';
    protected $guarded            = ['id'];
    protected $casts              = [
        'date'                 => 'datetime',
        'received_date'        => 'datetime',
        'using_transit'        => 'boolean',
        'total_outgoing_value' => 'float',
        'total_incoming_value' => 'float',
    ];
    public string $keyBreadcrumb               = 'code';
    protected static string $defaultFormatCode = '@[branch_code]/StockEntry-@[iiii]/@[yy]';

    public function codeRelations() {
        return [
            'branch_code:branch.code',
            'branch_name:branch.name',
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    // EXAMPLE appendStatus
    /**
     * @return FormStatus[]
     */
    // protected function appendStatus(): array {
    //   return [FormStatus::OVERDUE];
    // }
    public string $translateKey    = 'inventory.stockEntry';
    protected array $configColumns = [
        'code' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
        'date' => [
            'show'  => true,
            'order' => 1,
        ],
        'type' => [
            'show'       => true,
            'order'      => 2,
            'valueTrans' => 'inventory.stockEntry.types',
            'groupable'  => true,
        ],
        'status' => [
            'show'  => true,
            'order' => 3,
        ],
        'total_incoming_value' => [
            'type'       => 'currency',
            'visibleFor' => StockEntryItem::RATE_VISIBILITY,
        ],
        'total_outgoing_value' => [
            'type'       => 'currency',
            'visibleFor' => StockEntryItem::RATE_VISIBILITY,
        ],
        'items',
        'additionalCosts' => [
            'visibleFor' => StockEntryItem::RATE_VISIBILITY,
        ],
        'differenceAccount',
        'referenceable',
    ];

    protected static function loadRelationsOnShow() {
        return [
            'items',
            'items.item',
            'items.unit',
            'items.sourceWarehouse',
            'items.targetWarehouse',
            'referenceable',
            'additionalCosts',
            'differenceAccount',
        ];
    }

    /**
     * Tujuan transfer boleh di cabang lain: yang tersaring scope cabang dimuat ulang, hanya identitas gudangnya. Cabang cuma
     * dipakai untuk `title` dan tidak ikut dikirim. Tujuan yang sudah termuat atau memang tidak diminta tidak disentuh.
     */
    public function reloadTargetWarehouses(): void {
        if (! $this->relationLoaded('items')) {
            return;
        }

        $hidden = $this->items->filter(fn (StockEntryItem $item) => $item->relationLoaded('targetWarehouse')
            && $item->targetWarehouse === null && $item->target_warehouse_id !== null);
        $hidden->load(['targetWarehouse' => fn ($query) => $query->withoutGlobalScope('branch')
            ->select(['id', 'code', 'name', 'branch_id'])
            ->with(['branch' => fn ($branch) => $branch->withoutGlobalScope('country')->select(['id', 'code'])])]);
        $hidden->each(fn (StockEntryItem $item) => $item->targetWarehouse?->makeHidden('branch'));
    }

    /**
     * PDF tersimpan memuat harga pokok, jadi hanya terbuka bagi yang boleh melihatnya (`PdfAttachmentService::visibleTo`).
     *
     * @return list<array{0: class-string, 1: list<Permission>}>
     */
    public static function generatedPdfVisibility(): array {
        return StockEntryItem::RATE_VISIBILITY;
    }

    /** Buang harga pokok dari dokumen yang akan dikirim, kecuali pengguna boleh melihatnya (`RATE_VISIBILITY`). */
    public function hideRatesUnlessVisibleTo(PermissionChecker $permissions): void {
        if ($permissions->satisfies(StockEntryItem::RATE_VISIBILITY)) {
            return;
        }
        // Menelusuri semua relasi yang dimuat, termasuk salinan dokumen ini lewat `items.stockEntry`.
        ColumnVisibility::redact($this, $permissions);
    }

    public function branch() {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function differenceAccount() {
        return $this->belongsTo(Account::class, 'difference_account_id');
    }

    public function items() {
        return $this->hasMany(StockEntryItem::class)->orderBy('stock_entry_items.position')->orderBy('stock_entry_items.id');
    }

    public function additionalCosts() {
        return $this->morphMany(AdditionalCost::class, 'referenceable');
    }

    public function referenceable() {
        return $this->morphTo('referenceable', 'referenceable_type', 'referenceable_id');
    }
}
