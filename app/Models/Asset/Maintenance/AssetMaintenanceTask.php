<?php

namespace App\Models\Asset\Maintenance;

use App\Models\Asset\AssetService;
use App\Models\Model;
use App\Models\User\User;
use App\Traits\ScopesLookupToParentBranch;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetMaintenanceTask extends Model {
    /** Judul grup di tab Connections; model lain memakai nama kelasnya. */
    public string $connectionTitleKey = 'asset/maintenance.task.title';

    use HasFactory, HasUlids, ScopesLookupToParentBranch, SoftDeletes;

    public static $parentRelation = 'assetMaintenance';
    protected $guarded            = ['id'];
    protected $casts              = [
        'next_due_date'        => 'date',
        'last_completion_date' => 'date',
        'certificate_required' => 'boolean',
    ];

    protected static function booted(): void {
        static::deleting(fn (self $task) => AssetService::assertNoOpenServices([$task->getKey()]));
    }

    public static function templateLink() {
        return ':task_name';
    }

    public function assetMaintenance(): BelongsTo {
        // Tanpa scope cabang: servis lama tetap bisa diproses sesudah asetnya pindah cabang; route tugas dijaga di controller.
        return $this->belongsTo(AssetMaintenance::class)->withoutGlobalScope('branch');
    }

    public function assignTo(): BelongsTo {
        return $this->belongsTo(User::class, 'assign_to_id');
    }

    public function services(): HasMany {
        return $this->hasMany(AssetService::class, 'asset_maintenance_task_id');
    }

    public function periodicityInDays(): int {
        return (int) $this->periodicity;
    }
}
