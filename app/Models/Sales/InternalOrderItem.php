<?php

namespace App\Models\Sales;

use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Warehouse;
use App\Models\Model;
use App\Traits\ScopesLookupToParentBranch;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InternalOrderItem extends Model {
    use HasUlids, SoftDeletes;

    use ScopesLookupToParentBranch;

    public static $parentRelation = 'internalOrder';

    /**
     * Sengaja memakai namespace lang dokumen induk (tanpa sufiks .item): model
     * baris item tidak punya berkas lang sendiri, kolomnya didefinisikan di
     * array columns milik induk. Jangan diubah balik ke .item, label kolom akan
     * tercetak sebagai kunci mentah.
     */
    public string $translateKey = 'sales.internalOrder';

    protected $guarded = ['id'];
    protected $casts   = [
        'quantity'             => 'float',
        'conversion_factor'    => 'float',
        'delivered_quantity'   => 'float',
        'undelivered_quantity' => 'float',
    ];
    protected array $configColumns = [
        'item' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 0,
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
        'sourceWarehouse' => [
            'type'     => 'relation',
            'show'     => true,
            'order'    => 3,
            'linkable' => true,
        ],
        'description' => [
            'show'     => false,
            'order'    => 4,
            'linkable' => true,
        ],
        'delivered_quantity' => [
            'type'  => 'numeric',
            'show'  => false,
            'order' => 5,
        ],
        'undelivered_quantity' => [
            'type'     => 'numeric',
            'show'     => false,
            'order'    => 6,
            'linkable' => true,
        ],
        'conversion_factor' => [
            'hidden'   => true,
            'linkable' => true,
        ],
        'internalOrder' => [
            'ignore' => true,
        ],
        'internal_order_id' => [
            'ignore' => true,
        ],
    ];

    public static function templateLink() {
        return ':item';
    }

    public function internalOrder() {
        return $this->belongsTo(InternalOrder::class);
    }

    public function unit() {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id');
    }

    public function sourceWarehouse() {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function item() {
        return $this->belongsTo(ItemVariant::class, 'item_id');
    }

    /**
     * Requirement 1, spec asset-service-internal-order: sumber generik
     * non-Item (AssetService/AssetServiceConsumedItem) — nullable, default
     * null (perilaku ItemVariant biasa TIDAK berubah).
     */
    public function referenceable(): MorphTo {
        return $this->morphTo();
    }
}
