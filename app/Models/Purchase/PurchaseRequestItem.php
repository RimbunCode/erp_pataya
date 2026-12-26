<?php

namespace App\Models\Purchase;

use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Model;
use App\Traits\ScopesLookupToParentBranch;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseRequestItem extends Model {
    use HasUlids, SoftDeletes;

    use ScopesLookupToParentBranch;

    public static $parentRelation = 'purchaseRequest';

    /**
     * Sengaja memakai namespace lang dokumen induk (tanpa sufiks .item): model
     * baris item tidak punya berkas lang sendiri, kolomnya didefinisikan di
     * array columns milik induk. Jangan diubah balik ke .item, label kolom akan
     * tercetak sebagai kunci mentah.
     */
    public string $translateKey = 'purchase.purchaseRequest';

    protected $guarded = ['id'];

    public static function templateLink() {
        return ':item';
    }

    protected array $configColumns = [
        'item' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 0,
        ],
        // `linkable`: dibaca dialog Import Items; tanpa itu lookup membuang jumlahnya.
        'quantity' => [
            'type'     => 'numeric',
            'show'     => true,
            'order'    => 1,
            'linkable' => true,
        ],
        'unordered_quantity' => [
            'type'     => 'numeric',
            'show'     => false,
            'linkable' => true,
        ],
        'unit' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 2,
        ],
        'required_date' => [
            'type'  => 'date',
            'show'  => true,
            'order' => 3,
        ],
        'description' => [
            'show'     => false,
            'order'    => 4,
            'linkable' => true,
        ],
        'purchaseRequest' => [
            'ignore' => true,
        ],
        'purchase_request_id' => [
            'ignore' => true,
        ],
        'referenceable' => [
            'ignore' => true,
        ],
    ];
    protected $casts = [
        'required_date'       => 'datetime',
        'quantity'            => 'float',
        'ordered_quantity'    => 'float',
        'unordered_quantity'  => 'float',
        'received_quantity'   => 'float',
        'unreceived_quantity' => 'float',
        'conversion_factor'   => 'float',
    ];

    public function purchaseRequest() {
        return $this->belongsTo(PurchaseRequest::class);
    }

    public function referenceable() {
        return $this->morphTo();
    }

    public function item(): mixed {
        return $this->belongsTo(ItemVariant::class, 'item_variant_id', 'id')
            ->with(['defaultUom']);
    }

    public function unit() {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id', 'id');
    }
}
