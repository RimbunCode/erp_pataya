<?php

namespace App\Models\Asset;

use App\Models\Core\Branch;
use App\Models\Model;
use App\Models\Sales\Customer;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMovementItem extends Model {
    use HasFactory, HasUlids;

    // `applied_state` hanya ditulis server (persetujuan dan pembatalan) dan tidak ikut tersalin saat amend.
    protected $guarded = ['id', 'applied_state'];

    // Guarded membuat LinkModel membatalkan `ignore`, jadi disembunyikan agar tidak muncul sebagai kolom.
    protected $hidden = ['applied_state'];
    protected $casts  = [
        'quantity'      => 'float',
        'applied_state' => 'array',
    ];
    protected array $configColumns = [
        'asset',
        // Terdaftar (tersembunyi) agar lokasi dan penanggung jawab ikut daftar
        // kolom dan dapat dicetak di print template Asset Movement.
        'sourceLocation' => [
            'hidden' => true,
        ],
        'targetLocation' => [
            'hidden' => true,
        ],
        'fromCustodian' => [
            'hidden' => true,
        ],
        'toCustodian' => [
            'hidden' => true,
        ],
        'applied_state' => [
            'ignore' => true,
        ],
    ];

    public static function templateLink() {
        return ':asset';
    }

    public function assetMovement(): BelongsTo {
        return $this->belongsTo(AssetMovement::class);
    }

    public function asset(): BelongsTo {
        // Sesudah perpindahan antar cabang, asetnya sudah di cabang tujuan tetapi dokumennya tetap harus menampilkannya.
        // Pemilihan aset tetap dibatasi cabang (`AssetMovementRequest`, `AssetMovementService::validateItems`).
        return $this->belongsTo(Asset::class)->withoutGlobalScope('branch');
    }

    public function sourceLocation(): BelongsTo {
        return $this->belongsTo(AssetLocation::class, 'source_location_id');
    }

    public function targetLocation(): BelongsTo {
        return $this->belongsTo(AssetLocation::class, 'target_location_id');
    }

    public function fromCustodian(): BelongsTo {
        return $this->belongsTo(User::class, 'from_custodian_id');
    }

    public function toCustodian(): BelongsTo {
        return $this->belongsTo(User::class, 'to_custodian_id');
    }

    public function customer(): BelongsTo {
        return $this->belongsTo(Customer::class);
    }

    public function customerBranch(): BelongsTo {
        return $this->belongsTo(Branch::class, 'customer_branch_id');
    }
}
