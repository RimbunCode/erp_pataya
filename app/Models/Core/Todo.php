<?php

namespace App\Models\Core;

use App\Enums\Permission;
use App\Enums\TodoType;
use App\Models\Model;
use App\Models\User\Assignable;
use App\Models\User\User;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Todo extends Model {
    use DataTable, HasFactory, HasUlids, SoftDeletes;

    protected $guarded = ['id'];
    protected $casts   = [
        'date'               => 'date',
        'due_date'           => 'datetime',
        'type'               => TodoType::class,
        'reminder_lead_days' => 'array',
    ];
    public static string $alias                = 'ToDo';
    public string $formComponent               = 'Core/Todos/Form';
    public string $translateKey                = 'core.todo';
    public string $keyBreadcrumb               = 'code';
    public bool $canDelete                     = true;
    public bool $skipAttachmentOnCreate        = true;
    protected static string $defaultFormatCode = 'TODO/@[yy]-@[mm]/@[iiii]';
    protected static $generateCodeSeries       = true;
    protected static bool $ignorePermission    = true;

    /** Di endpoint lookup umum, batas baris ToDo sama dengan daftarnya: cabang dokumen rujukan, dan tanpa izin `select` hanya tugas sendiri. */
    protected static function booted(): void {
        // Notifikasi tentang ToDo yang sudah dihapus hanya membuka halaman 404.
        static::deleted(static function (Todo $todo): void {
            DatabaseNotification::query()->where('data->documentType', self::class)->where('data->documentId', $todo->id)->delete();
            // Menghapus ToDo melepas penugasan pada dokumennya, dari panel dokumen maupun halaman ToDo.
            if ($todo->reference_type !== null && $todo->reference_id !== null) {
                Log::recordRemoval($todo->reference_type, $todo->reference_id, ':user removed the assignment of', ':user melepas penugasan', (string) ($todo->allocatedTo?->name ?? $todo->code));
            }
        });

        static::addGlobalScope('lookup_visibility', static function (Builder $query): void {
            if (! LookupGuard::isActive()) {
                return;
            }
            app(CommandBranchScope::class)->constrainMorphed($query, 'reference_type', 'reference_id');
            $user = request()->user();
            if ($user !== null && ! PermissionChecker::forUser(request())->can(self::class, Permission::Select)) {
                $query->assignedToMe($user);
            }
        });
    }

    public static function templateLink() {
        return ':code';
    }

    protected array $configColumns = [
        'code' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
        'description' => [
            'type'  => 'html',
            'show'  => true,
            'order' => 1,
        ],
        'reference' => [
            'show'  => true,
            'order' => 2,
        ],
        'type' => [
            'valueTrans' => 'core.todo.type.options',
            'show'       => true,
            'order'      => 3,
            'groupable'  => true,
        ],
        'allocatedTo' => [
            'show'               => true,
            'order'              => 4,
            'disabledNavigation' => true,
            'groupable'          => true,
        ],
        'priority' => [
            'valueTrans' => 'core.todo.priority.options',
            'options'    => ['low', 'medium', 'high'],
            'show'       => true,
            'order'      => 5,
            'groupable'  => true,
        ],
        'status' => [
            'show'  => true,
            'order' => 6,
        ],
        'date' => [
            'type'  => 'date',
            'show'  => true,
            'order' => 7,
        ],
        'assignedBy' => [
            'show'      => true,
            'order'     => 8,
            'groupable' => true,
        ],
        'allocated_to_type' => [
            'ignore' => true,
        ],
    ];

    protected static function loadRelationsOnShow(): array {
        return ['reference', 'allocatedTo', 'assignedBy'];
    }

    /**
     * Dokumen rujukan hanya keluar sebagai identitas (spec `todo-feature` 4.8): di rincian, daftar, lookup, dan log.
     * Isi dokumennya mengikuti izin dokumen itu sendiri.
     */
    public function relationsToArray(): array {
        $data      = parent::relationsToArray();
        $reference = $this->relationLoaded('reference') ? $this->getRelation('reference') : null;

        if ($reference !== null && \array_key_exists('reference', $data)) {
            $data['reference'] = self::referenceIdentity($data['reference'], $reference->getKeyName());
        }

        return $data;
    }

    /**
     * Hanya yang dipakai sel tautan frontend: kunci, `route`, `thisModel`, `created_by_id` (izin "hanya milik sendiri"),
     * `templateLink`, dan nilai yang disebut `templateLink`.
     *
     * @param  array<string, mixed>  $full  dokumen rujukan yang sudah diserialisasi
     * @return array<string, mixed>
     */
    private static function referenceIdentity(array $full, string $keyName): array {
        $identity = Arr::only($full, [$keyName, 'route', 'thisModel', 'created_by_id', 'templateLink']);
        \preg_match_all('/:(\w+(?:\.\w+)*)/', (string) ($full['templateLink'] ?? ''), $tokens);

        foreach ($tokens[1] as $token) {
            $value = $full;
            $path  = [];
            // `templateLink` menulis nama relasi (`assetService`), JSON-nya snake_case (sama dengan `getValueObject`).
            foreach (\explode('.', $token) as $segment) {
                $path[] = $key = isset($value[$segment]) ? $segment : Str::snake($segment);
                $value  = $value[$key] ?? null;
            }
            if (\is_scalar($value)) {
                data_set($identity, \implode('.', $path), $value);
            }
        }

        return $identity;
    }

    public function reference(): MorphTo {
        return $this->morphTo('reference', 'reference_type', 'reference_id');
    }

    public function allocatedTo(): BelongsTo {
        return $this->belongsTo(Assignable::class, 'allocated_to_id');
    }

    public function assignedBy(): BelongsTo {
        return $this->belongsTo(User::class, 'assigned_by_id');
    }

    public function reminders(): HasMany {
        return $this->hasMany(TodoReminder::class);
    }

    public function allocatedUsers(): Collection {
        if ($this->allocated_to_type === 'role') {
            return User::whereHas('activeRoles', fn ($q) => $q->where('roles.id', $this->allocated_to_id))->get();
        }

        $user = User::find($this->allocated_to_id);

        return $user ? collect([$user]) : collect();
    }

    public function scopeAssignedToMe($query, User $user) {
        $roleIds = $user->activeRoles()->pluck('roles.id');

        return $query->where(function ($q) use ($user, $roleIds) {
            $q->where(['allocated_to_type' => 'user', 'allocated_to_id' => $user->id])
                ->orWhere(function ($q2) use ($roleIds) {
                    $q2->where('allocated_to_type', 'role')->whereIn('allocated_to_id', $roleIds);
                });
        });
    }

    public function scopeAssignedByMe($query, string $userId) {
        return $query->where('assigned_by_id', $userId);
    }

    /** ToDo yang masih relevan untuk sweep: dated dan masih open. */
    public function scopeDueForReminder($query) {
        return $query->whereNotNull('due_date')->where('status', 'open');
    }

    /**
     * Lead days efektif: set milik user, selalu menyertakan H-1, urut menurun.
     *
     * @return array<int, int>
     */
    public function effectiveLeadDays(): array {
        $days   = array_map('intval', $this->reminder_lead_days ?? []);
        $days   = array_filter($days, fn (int $d) => $d > 0);
        $days[] = 1;
        $days   = array_values(array_unique($days));
        rsort($days);

        return $days;
    }
}
