<?php

namespace App\Models\Asset\Maintenance;

use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Model;
use App\Services\Asset\Maintenance\AssetMaintenanceService;
use App\Traits\DataTable;
use App\Traits\HasBranch;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class AssetMaintenance extends Model {
    use DataTable, HasBranch, HasFactory, HasUlids, SoftDeletes;

    protected static $service    = AssetMaintenanceService::class;
    public string $formComponent = 'Asset/Maintenances/Show';
    public string $translateKey  = 'asset.maintenance';
    protected $guarded           = ['id'];

    /** `branch_id` selalu salinan cabang asetnya (Aturan Cabang), bukan nilai dari klien. */
    protected static function booted(): void {
        static::saving(function (self $maintenance) {
            $maintenance->branch_id = static::branchIdOfAsset($maintenance->asset_id);
        });
        static::deleting(fn (self $maintenance) => AssetService::assertNoOpenServices($maintenance->tasks()->pluck('id')));
    }

    public static function branchIdOfAsset(?string $assetId): ?string {
        return DB::table('assets')->where('id', $assetId)->value('branch_id');
    }

    public static function templateLink() {
        return ':asset';
    }

    protected array $configColumns = [
        'asset' => [
            'type'   => 'relation',
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'maintenanceTeam' => [
            'type'      => 'relation',
            'show'      => true,
            'order'     => 1,
            'groupable' => true,
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'asset',
            'maintenanceTeam',
            'tasks.assignTo',
            'tasks.services',
        ];
    }

    public function asset(): BelongsTo {
        // Cabang dijaga pada maintenance-nya (cabang yang sama dengan asetnya).
        return $this->belongsTo(Asset::class)->withoutGlobalScope('branch');
    }

    public function maintenanceTeam(): BelongsTo {
        // Nama tim tetap tampil walau timnya milik cabang lain.
        return $this->belongsTo(AssetMaintenanceTeam::class)->withoutGlobalScope('lookup_branch');
    }

    public function tasks(): HasMany {
        return $this->hasMany(AssetMaintenanceTask::class);
    }
}
