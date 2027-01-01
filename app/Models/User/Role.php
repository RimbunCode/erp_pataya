<?php

namespace App\Models\User;

use App\Enums\FormStatus;
use App\Models\Model;
use App\Traits\DataTable;
use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Role extends Model {
    use DataTable, HasUlids, SoftDeletes;

    public string $formComponent = 'Users/Roles/Form';
    protected $guarded           = ['id'];
    protected $casts             = [
        'is_disabled' => 'boolean',
    ];
    protected array $configColumns = [
        'name' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'description' => [
            'show'  => true,
            'order' => 1,
        ],
        'is_disabled' => [
            'show'  => true,
            'order' => 2,
        ],
    ];
    public $translateKey = 'user.role';

    public const SYSTEM_MANAGER = 'System Manager';

    protected static function booted(): void {
        // Peran bawaan System Manager tidak bisa dihapus, dinonaktifkan, atau diganti namanya (W9A-4).
        static::updating(function (Role $role): void {
            if ($role->getOriginal('name') !== self::SYSTEM_MANAGER) {
                return;
            }
            $field = $role->isDirty('name') ? 'name' : ($role->isDirty('is_disabled') && $role->is_disabled ? 'is_disabled' : null);
            if ($field !== null) {
                throw ValidationException::withMessages([$field => __('user/role.errors.system_manager_protected')]);
            }
        });
        static::deleting(function (Role $role): void {
            if ($role->getOriginal('name') === self::SYSTEM_MANAGER) {
                throw ValidationException::withMessages(['delete' => __('user/role.errors.system_manager_protected')]);
            }
        });
        // Rujukan milik pengguna yang sudah dihapus ikut dilepas, jadi memulihkan pengguna itu tidak menunjuk peran yang hilang.
        static::deleted(function (Role $role): void {
            DB::table('user_role')->where('role_id', $role->id)
                ->whereIn('user_id', DB::table('users')->whereNotNull('deleted_at')->select('id'))
                ->delete();
        });
    }

    /**
     * Jalankan `$change` (perubahan peran, status, atau penghapusan pengguna) dalam satu transaksi dan batalkan bila
     * sesudahnya tidak ada lagi System Manager aktif. Baris peran dikunci lebih dulu, jadi dua permintaan bersamaan
     * diperiksa bergantian.
     */
    public static function keepingActiveSystemManager(Closure $change, string $errorKey): mixed {
        return DB::transaction(function () use ($change, $errorKey): mixed {
            $roleId = static::query()->where('name', self::SYSTEM_MANAGER)->lockForUpdate()->value('id');
            $had    = $roleId !== null && self::hasActiveMember($roleId);
            $result = $change();
            if ($had && ! self::hasActiveMember($roleId)) {
                throw ValidationException::withMessages([$errorKey => __('user/role.errors.last_system_manager')]);
            }

            return $result;
        });
    }

    private static function hasActiveMember(string $roleId): bool {
        $inactive = [FormStatus::INACTIVE->value, FormStatus::INVITED->value, FormStatus::PRE_REGISTERED->value];

        return DB::table('user_role')->join('users', 'users.id', '=', 'user_role.user_id')
            ->where('user_role.role_id', $roleId)
            ->whereNull('users.deleted_at')
            ->where(fn ($query) => $query->whereNull('users.status')->orWhereNotIn('users.status', $inactive))
            ->lockForUpdate()
            ->exists();
    }

    public static function templateLink() {
        return ':name';
    }

    protected static function loadRelationsOnShow() {
        return ['rules', 'rules.permission'];
    }

    public function users() {
        return $this->belongsToMany(User::class, 'user_role', 'role_id', 'user_id');
    }

    public function rules() {
        return $this->hasMany(RolePermission::class)->orderBy('name')->orderBy('level');
    }
}
