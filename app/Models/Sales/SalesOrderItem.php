<?php

namespace App\Models\Sales;

use App\Enums\Permission;
use App\Models\Asset\Asset;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Warehouse;
use App\Models\Model;
use App\Traits\ExposesInvoiceItemTaxes;
use App\Traits\ScopesLookupToParentBranch;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesOrderItem extends Model {
    use ExposesInvoiceItemTaxes, HasUlids, SoftDeletes;

    use ScopesLookupToParentBranch;

    /** Izin lihat kolom harga jual: pembuat SalesOrder atau SalesInvoice. */
    private const PRICE_VISIBILITY = [
        [SalesOrder::class, [Permission::Write, Permission::Create]],
        [SalesInvoice::class, [Permission::Write, Permission::Create]],
    ];

    public static $parentRelation = 'salesOrder';

    /**
     * Sengaja memakai namespace lang dokumen induk (tanpa sufiks .item): model
     * baris item tidak punya berkas lang sendiri, kolomnya didefinisikan di
     * array columns milik induk. Jangan diubah balik ke .item, label kolom akan
     * tercetak sebagai kunci mentah.
     */
    public string $translateKey = 'sales.salesOrder';

    protected $guarded = [
        'id',
        'remaining_quantity',
    ];
    protected $appends = ['tax_names', 'tax_rates'];
    protected $casts   = [
        'quantity'                   => 'float',
        'delivered_quantity'         => 'float',
        'undelivered_quantity'       => 'float',
        'billed_quantity'            => 'float',
        'unbilled_quantity'          => 'float',
        'conversion_factor'          => 'float',
        'tax_rate'                   => 'float',
        'exchange_rate'              => 'float',
        'price'                      => 'float',
        'price_base_currency'        => 'float',
        'basic_amount'               => 'float',
        'discount_amount'            => 'float',
        'tax_amount'                 => 'float',
        'amount'                     => 'float',
        'basic_amount_base_currency' => 'float',
        'tax_amount_base_currency'   => 'float',
        'amount_base_currency'       => 'float',
    ];

    /**
     * basic_amount adalah generated column KOTOR (quantity * price) sejak migration
     * add_discount_amount_to_sales_order_items_table -- net_amount (setelah diskon
     * dokumen) dipakai untuk label "Jumlah Dasar"/"Basic Amount" yang historisnya
     * merujuk nilai net, konsisten dengan PurchaseOrderItem.
     */
    public function getNetAmountAttribute(): float {
        return $this->basic_amount - $this->discount_amount;
    }

    protected array $configColumns = [
        'item' => [
            'show'  => true,
            'order' => 0,
        ],
        'asset' => [
            'type' => 'relation',
            'show' => false,
        ],
        'asset_id' => [
            'hidden'   => true,
            'linkable' => true,
        ],
        'quantity' => [
            'type'     => 'numeric',
            'show'     => true,
            'order'    => 1,
            'linkable' => true,
        ],
        'unit' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 2,
        ],
        'price' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 3,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'basic_amount' => [
            'type'       => 'currency',
            'show'       => false,
            'order'      => 4,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'net_amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 4,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
            'dependsOn'  => ['basic_amount', 'discount_amount'],
        ],
        'tax_names' => [
            'show'      => false,
            'dependsOn' => ['taxes'],
        ],
        'tax_rates' => [
            'show'      => false,
            'dependsOn' => ['taxes'],
        ],
        'taxes' => [
            'type' => 'relation',
            'show' => false,
        ],
        'taxLines' => [
            'ignore' => true,
        ],
        'tax' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 5,
        ],
        'tax_rate' => [
            'type'     => 'numeric',
            'show'     => false,
            'order'    => 6,
            'linkable' => true,
        ],
        'tax_amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 7,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 8,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'description' => [
            'show'     => false,
            'order'    => 9,
            'linkable' => true,
        ],
        'sourceWarehouse' => [
            'type'     => 'relation',
            'show'     => false,
            'order'    => 10,
            'linkable' => true,
        ],
        'delivered_quantity' => [
            'type'  => 'numeric',
            'show'  => false,
            'order' => 11,
        ],
        'undelivered_quantity' => [
            'type'     => 'numeric',
            'show'     => false,
            'order'    => 12,
            'linkable' => true,
        ],
        'billed_quantity' => [
            'type'  => 'numeric',
            'show'  => false,
            'order' => 13,
        ],
        'unbilled_quantity' => [
            'type'     => 'numeric',
            'show'     => false,
            'order'    => 14,
            'linkable' => true,
        ],
        'conversion_factor' => [
            'hidden'   => true,
            'linkable' => true,
        ],
        'currency_code' => [
            'hidden' => true,
        ],
        'base_currency_code' => [
            'hidden' => true,
        ],
        'exchange_rate' => [
            'hidden' => true,
        ],
        'price_base_currency' => [
            'hidden' => true,
        ],
        'basic_amount_base_currency' => [
            'hidden' => true,
        ],
        'tax_amount_base_currency' => [
            'hidden' => true,
        ],
        'amount_base_currency' => [
            'hidden' => true,
        ],
        'salesOrder' => [
            'ignore' => true,
        ],
        'sales_order_id' => [
            'hidden' => true,
        ],
    ];

    public static function templateLink() {
        return ':asset_id ? :asset | :item';
    }

    public function salesOrder() {
        return $this->belongsTo(SalesOrder::class);
    }

    public function parentItem() {
        return $this->belongsTo(self::class, 'parent_item_id');
    }

    public function childItems() {
        return $this->hasMany(self::class, 'parent_item_id');
    }

    public function unit() {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id', 'id');
    }

    public function tax() {
        return $this->belongsTo(Tax::class);
    }

    /**
     * Baris pajak item (pajak majemuk), berurut `position`; `position` 0 = Pajak Utama. Satu-satunya sumber tulis:
     * `InvoiceItemTaxCalculator` (lewat `OrderTaxApplier`).
     */
    public function taxLines(): HasMany {
        return $this->hasMany(SalesOrderItemTax::class)->orderBy('position');
    }

    /**
     * Semua pajak item berurut `position`, dengan kolom hitung pivot. `tax()` tetap menunjuk Pajak Utama.
     */
    public function taxes(): BelongsToMany {
        return $this->belongsToMany(Tax::class, 'sales_order_item_taxes', 'sales_order_item_id', 'tax_id')
            ->withPivot(['tax_rule_version_id', 'position', 'tax_rate', 'dpp_factor', 'base_amount', 'dpp_amount', 'tax_amount', 'withholding_amount'])
            ->withTrashed()
            ->orderByPivot('position');
    }

    public function sourceWarehouse() {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function item() {
        return $this->belongsTo(ItemVariant::class, 'item_id');
    }

    public function asset(): BelongsTo {
        return $this->belongsTo(Asset::class);
    }

    public function deliveryNoteItems() {
        return $this->morphMany(DeliveryNoteItem::class, 'referenceable', 'referenceable_type', 'referenceable_id');
    }

    /**
     * Requirement 4, spec asset-service-billing: sumber generik non-Item (mis.
     * AssetService/AssetServiceConsumedItem) — nullable, default null (perilaku
     * ItemVariant biasa TIDAK berubah).
     */
    public function referenceable(): MorphTo {
        return $this->morphTo();
    }
}
