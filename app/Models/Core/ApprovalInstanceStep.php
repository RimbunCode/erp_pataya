<?php

namespace App\Models\Core;

use App\Casts\FormStatusCast;
use App\Casts\Json;
use App\Enums\FormStatus;
use App\Models\Model;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\Mention\MentionAudienceResolver;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class ApprovalInstanceStep extends Model {
    use DataTable, HasUlids, SoftDeletes;

    protected $guarded = ['id'];
    protected $casts   = [
        'status'      => FormStatusCast::class,
        'acted_at'    => 'datetime',
        'is_advanced' => 'boolean',
        'config'      => Json::class,
    ];
    protected $with             = ['approver', 'actedBy', 'approvers'];
    public string $translateKey = 'core.approvalInstance.steps';

    /** Di endpoint lookup umum, kartu, dan grafik: hanya langkah untuk dokumen yang terlihat menurut aturan daftar cabang. */
    protected static function booted(): void {
        static::addGlobalScope('lookup_parent_branch', static function (Builder $query): void {
            if (LookupGuard::isActive()) {
                $query->whereHas('approvalInstance', static fn (Builder $instance) => app(CommandBranchScope::class)->constrainMorphed($instance, 'document_type', 'document_id'));
            }
        });
    }

    public static function ignoresPermission(): bool {
        return true;
    }

    protected array $configColumns = [
        'approvalInstance' => [
            'show'            => true,
            'order'           => 0,
            'forceNavigation' => true,
        ],
        'status' => [
            'show'  => true,
            'order' => 1,
        ],
        'acted_at' => [
            'show'  => true,
            'order' => 2,
        ],
        'notes' => [
            'show'  => true,
            'order' => 3,
        ],
        'actedBy' => [
            'ignore' => true,
        ],
        'approver' => [
            'ignore' => true,
        ],
        'approver_type' => [
            'ignore' => true,
        ],
        'sequence' => [
            'ignore' => true,
        ],
    ];

    public function approvalInstance() {
        return $this->belongsTo(ApprovalInstance::class);
    }

    public static function templateLink() {
        return ':approvalInstance.document';
    }

    protected static function loadRelationsOnShow() {
        return [
            'approvalInstance',
            'approvalInstance.document',
            'approver',
            'actedBy',
        ];
    }

    public function approver() {
        // withTrashed unconditional (bukan kondisional row-state) -- approver
        // adalah field historis-read-only (Requirement 2.6, spec
        // soft-delete-relation-context), bukan field yang perlu reselect ulang.
        // MorphTo target cuma User/Role (fixed, bukan set terbuka spt document()
        // di ApprovalInstance -- itu TIDAK di-constrain di sini, backlog terpisah).
        return $this->morphTo('approver', 'approverable_type', 'approverable_id')
            ->constrain([
                User::class => fn ($query) => $query->withTrashed(),
                Role::class => fn ($query) => $query->withTrashed(),
            ]);
    }

    public function actedBy() {
        return $this->belongsTo(User::class, 'acted_by_id')->withTrashed();
    }

    public function approvers() {
        return $this->hasMany(ApprovalInstanceStepApprover::class, 'approval_instance_step_id');
    }

    /**
     * Kembalikan kandidat approver step ini.
     * Jika advanced: dari tabel anak approvers.
     * Jika single: dari kolom approverable_* step itu sendiri.
     *
     * @return Collection<object{approver_type: string, approverable_id: string}>
     */
    public function approverCandidates(): Collection {
        if ($this->is_advanced) {
            return $this->approvers->map(fn ($a) => (object) [
                'approver_type'   => $a->approver_type,
                'approverable_id' => $a->approverable_id,
            ]);
        }

        return collect([(object) [
            'approver_type'   => $this->approver_type,
            'approverable_id' => $this->approverable_id,
        ]]);
    }

    /**
     * Apakah $user boleh memutuskan step ini: step harus masih `pending`, dan
     * user cocok dengan salah satu kandidat (langsung atau lewat role). Pada
     * step advanced hanya approver anak yang masih `pending` yang dihitung.
     */
    public function canBeDecidedBy(?User $user): bool {
        if (! $user || $this->status?->value !== FormStatus::PENDING->value) {
            return false;
        }

        $candidates = $this->is_advanced
            ? $this->approvers->filter(fn ($a) => $a->status?->value === FormStatus::PENDING->value)
            : collect([$this]);

        return $this->matchesUser($candidates, $user);
    }

    /**
     * Apakah $user termasuk kandidat approver step ini, terlepas dari status step/anak
     * (dipakai untuk membedakan klik ulang/halaman basi dari user yang memang bukan approver).
     */
    public function isCandidate(?User $user): bool {
        return $user !== null && $this->matchesUser($this->is_advanced ? $this->approvers : collect([$this]), $user);
    }

    /** @param Collection<int, object> $candidates */
    private function matchesUser(Collection $candidates, User $user): bool {
        $roleIds = $user->activeRoles->pluck('id');

        return $candidates->contains(fn ($c) => ($c->approver_type === 'user' && $c->approverable_id === $user->id)
            || ($c->approver_type === 'role' && $roleIds->contains($c->approverable_id)));
    }

    /**
     * Resolve `approverCandidates()` jadi Collection<User> nyata — kandidat
     * `role` di-expand jadi seluruh user pemilik role tersebut. Duplikat
     * (user match langsung DAN lewat role) di-dedupe lewat unique('id').
     *
     * Dipakai untuk pemberitahuan saja (hak memutuskan ada di `canBeDecidedBy()`): akun nonaktif dan anggota peran di
     * luar cabang dokumen tidak ikut.
     *
     * @return Collection<int, User>
     */
    public function resolveCandidateUsers(): Collection {
        $userIds = collect();
        $roleIds = collect();

        foreach ($this->approverCandidates() as $candidate) {
            if ($candidate->approver_type === 'user') {
                $userIds->push($candidate->approverable_id);
            } elseif ($candidate->approver_type === 'role') {
                $roleIds->push($candidate->approverable_id);
            }
        }

        $directUsers = $userIds->isEmpty() ? collect() : User::whereIn('id', $userIds)->get();
        $roleUsers   = $roleIds->isEmpty() ? collect() : User::whereHas('activeRoles', fn ($q) => $q->whereIn('roles.id', $roleIds))->get();

        $audience = app(MentionAudienceResolver::class);
        $instance = $this->approvalInstance;

        return $audience->notificationRecipients($directUsers, $roleUsers, $audience->documentOf($instance?->document_type, $instance?->document_id));
    }
}
