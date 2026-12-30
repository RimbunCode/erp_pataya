<?php

namespace App\Models\Asset;

use App\Enums\AssetMovementPurpose;
use App\Models\Core\Branch;
use App\Models\Model;
use App\Services\Asset\AssetMovementService;
use App\Traits\DataTable;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetMovement extends Model {
    use DataTable, HasFactory, HasUlids, SoftDeletes, Submitable;

    public static string $service = AssetMovementService::class;
    public string $formComponent  = 'Asset/Movements/Form';
    public string $translateKey   = 'asset.movement';
    protected $guarded            = ['id'];
    protected $casts              = [
        'purpose'          => AssetMovementPurpose::class,
        'transaction_date' => 'date',
    ];

    public static function templateLink() {
        return ':code';
    }

    protected array $configColumns = [
        'code' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'purpose' => [
            'show'       => true,
            'order'      => 1,
            'valueTrans' => 'asset.movement.purpose',
            'groupable'  => true,
        ],
        'transaction_date' => [
            'show'  => true,
            'order' => 2,
        ],
        'status' => [
            'show'       => true,
            'order'      => 3,
            'valueTrans' => 'status',
        ],
        // Relasi hasMany hanya ikut daftar kolom (dan karenanya tercetak di print
        // template) bila terdaftar di sini. Tersembunyi dari tabel.
        'items' => [
            'hidden' => true,
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'items.asset',
            'items.sourceLocation',
            'items.targetLocation',
            'items.fromCustodian',
            'items.toCustodian',
            'branch',
        ];
    }

    public function items(): HasMany {
        return $this->hasMany(AssetMovementItem::class);
    }

    public function branch(): BelongsTo {
        return $this->belongsTo(Branch::class);
    }
}
