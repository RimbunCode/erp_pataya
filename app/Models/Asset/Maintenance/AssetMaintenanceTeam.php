<?php

namespace App\Models\Asset\Maintenance;

use App\Exceptions\Core\BusinessRuleException;
use App\Models\Core\Branch;
use App\Models\Model;
use App\Models\Scopes\DataTableScope;
use App\Models\User\User;
use App\Services\Asset\Maintenance\AssetMaintenanceTeamService;
use App\Services\Core\Lookup\LookupGuard;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetMaintenanceTeam extends Model {
    use DataTable, HasFactory, HasUlids, SoftDeletes;

    protected static $service    = AssetMaintenanceTeamService::class;
    public string $formComponent = 'Asset/MaintenanceTeams/Form';
    public string $translateKey  = 'asset.maintenance.team';
    protected $guarded           = ['id'];

    protected static function booted(): void {
        static::addGlobalScope('lookup_branch', static function (Builder $query): void {
            if (LookupGuard::isActive()) {
                DataTableScope::constrainToActiveBranch($query);
            }
        });
        // Tanpa scope cabang: tim yang dipakai jadwal cabang lain juga tidak boleh hilang (AST-14).
        static::deleting(function (self $team): void {
            if (AssetMaintenance::withoutGlobalScope('branch')->where('maintenance_team_id', $team->getKey())->exists()) {
                throw new BusinessRuleException(__('asset/maintenance.team_in_use'));
            }
        });
    }

    /**
     * Daftar, pilihan, dan rincian tim mengikuti cabang aktif (keputusan pemilik produk 2 Januari 2027). Tanpa global scope
     * `HasBranch`, supaya jadwal perawatan tetap menampilkan nama timnya; endpoint lookup disaring di `booted()`.
     */
    public static function getBranchColumn(): string {
        return 'branch_id';
    }

    /** Tim tanpa cabang berlaku untuk semua cabang. */
    public static function branchFilterIncludesUnassigned(): bool {
        return true;
    }

    public static function templateLink() {
        return ':team_name';
    }

    protected array $configColumns = [
        'team_name' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'manager' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 1,
        ],
        'branch' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 2,
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'members.user',
            'manager',
            'branch',
        ];
    }

    public function members(): HasMany {
        return $this->hasMany(MaintenanceTeamMember::class, 'maintenance_team_id');
    }

    public function manager(): BelongsTo {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function branch(): BelongsTo {
        return $this->belongsTo(Branch::class);
    }
}
