<?php

namespace App\Models\Core;

use App\Casts\FormStatusCast;
use App\Casts\Json;
use App\Enums\FormStatus;
use App\Models\Model;
use App\Models\User\User;
use App\Notifications\ApprovalPendingNotification;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\Notification\NotifyUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ApprovalInstance extends Model {
    use HasUlids, SoftDeletes;

    protected $guarded = ['id'];
    protected $casts   = [
        'status'  => FormStatusCast::class,
        'options' => Json::class,
    ];
    // protected $appends = ['signed_url'];

    // protected function getSignedUrlAttribute() {
    //     return URL::signedRoute('approvalInstances.show', [
    //         'approvalInstance' => $this->id,
    //     ]);
    // }

    protected $with                = ['steps', 'document'];
    public string $translateKey    = 'core.approvalInstance';
    protected array $configColumns = [
        'document' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
    ];

    /** Di endpoint lookup umum, kartu, dan grafik: hanya instance yang dokumennya terlihat menurut aturan daftar cabang. */
    protected static function booted(): void {
        static::addGlobalScope('lookup_parent_branch', static function (Builder $query): void {
            if (LookupGuard::isActive()) {
                app(CommandBranchScope::class)->constrainMorphed($query, 'document_type', 'document_id');
            }
        });
    }

    public static function templateLink() {
        return ':document';
    }

    public function approvalScheme() {
        return $this->belongsTo(ApprovalScheme::class);
    }

    public function document() {
        // withTrashed unconditional -- document historis-read-only, sama alasan
        // approver()/actedBy() di ApprovalInstanceStep. Beda dari approver()
        // (constrain() eksplisit ke User/Role), document() morphTo ke SEMUA
        // model Submitable (~13 model, open set, terus bertambah) -- constrain()
        // per-type tidak scalable di sini. MorphTo::withTrashed() native aman
        // dipanggil unconditional: no-op kalau target type kebetulan bukan
        // SoftDeletes (cek query()->hasMacro('withTrashed') internal Laravel).
        return $this->morphTo('document', 'document_type', 'document_id')->withTrashed();
    }

    public function steps() {
        return $this->hasMany(ApprovalInstanceStep::class, 'approval_instance_id');
    }

    public function currentStep() {
        return $this->hasOne(ApprovalInstanceStep::class, 'approval_instance_id')->where('sequence', $this->current_sequence);
    }

    /**
     * Kunci baris instance approval dokumen (lalu step-nya) di transaksi yang sedang berjalan. Dipanggil jalur cancel
     * SEBELUM mengunci/mengubah dokumen, supaya urutan kunci sama dengan ApprovalInstanceController::approve()
     * (instance -> step -> dokumen, Q-P2-42). Tanpa ini, cancel (dokumen -> instance via CancelPendingApprovalSteps)
     * dan approve (instance -> dokumen lewat onApproved) bisa saling menunggu (deadlock). No-op bila dokumen tak punya
     * instance. Harus dipanggil di dalam transaksi.
     */
    public static function lockForDocument(Model $document): void {
        $instanceIds = DB::table('approval_instances')
            ->where('document_type', $document::class)
            ->where('document_id', $document->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($instanceIds->isNotEmpty()) {
            DB::table('approval_instance_steps')->whereIn('approval_instance_id', $instanceIds)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    public static function makeInstance(Model $data, array $options = [], string $triggerOn = 'submit') {
        DB::beginTransaction();
        $model  = \get_class($data);
        $scheme = ApprovalScheme::where('model', $model)
            ->where('trigger_on', $triggerOn)
            ->where('is_active', true)
            ->first();

        if (! $scheme) {
            DB::rollBack();

            return null;
        }
        $schemeSteps = $scheme->steps()->with('approvers')->get();
        $instance    = static::firstOrCreate([
            'approval_scheme_id' => $scheme->id,
            'document_type'      => $model,
            'document_id'        => $data->id,
            'trigger_on'         => $triggerOn,
        ], [
            'options' => $options,
            'status'  => $schemeSteps->count() > 0 ? FormStatus::PENDING : FormStatus::APPROVED,
        ]);

        if ($instance->wasRecentlyCreated) {
            $instanceSteps = [];
            foreach ($schemeSteps as $step) {
                $instanceStep = $instance->steps()->create([
                    'sequence'          => $step->sequence,
                    'approver_type'     => $step->approver_type,
                    'approverable_type' => $step->approverable_type,
                    'approverable_id'   => $step->approverable_id,
                    'is_advanced'       => $step->is_advanced,
                    'status'            => $step->sequence > 0 ? FormStatus::WAITING : FormStatus::PENDING,
                ]);

                if ($step->is_advanced) {
                    foreach ($step->approvers as $approver) {
                        $instanceStep->approvers()->create([
                            'approver_type'     => $approver->approver_type,
                            'approverable_type' => $approver->approverable_type,
                            'approverable_id'   => $approver->approverable_id,
                            'status'            => FormStatus::PENDING,
                        ]);
                    }
                    $instanceStep->load('approvers');
                }

                $instanceSteps[] = $instanceStep;
            }

            static::runAutoApprovePass($instance, collect($instanceSteps));
        }
        DB::commit();

        if ($instance->wasRecentlyCreated) {
            // Step pending pertama, bukan selalu sequence 0: pada auto-approve partial step awal
            // sudah SKIPPED/APPROVED dan yang menunggu keputusan adalah step berikutnya.
            $pendingStep = $instance->steps()
                ->where('status', FormStatus::PENDING->value)
                ->orderBy('sequence')
                ->first();
            if ($pendingStep) {
                $candidates = $pendingStep->resolveCandidateUsers();
                if ($candidates->isNotEmpty()) {
                    app(NotifyUser::class)->send($candidates, new ApprovalPendingNotification($pendingStep));
                }
            }
        }

        return $instance;
    }

    /**
     * Pemohon = pengguna yang sedang mengajukan, bukan pembuat dokumen: isi draft bisa diubah orang lain sebelum diajukan.
     * Null (job, perintah terjadwal) = tidak ada persetujuan otomatis atas nama siapa pun.
     */
    private static function requesterId(): ?string {
        $id = Auth::id();

        return $id === null ? null : (string) $id;
    }

    /**
     * Urutan langkah terakhir yang kandidat approvernya mencakup pemohon (`requesterId()`), langsung sebagai pengguna
     * atau lewat peran; null bila tidak ada. Dipakai bersama oleh `runAutoApprovePass()` (langkah instance) dan
     * `wouldAutoApproveOnSubmit()` (langkah skema): keduanya memiliki `is_advanced`, `approvers`, `approver_type`, dan
     * `approverable_id` yang sama.
     *
     * @param  Collection<int, ApprovalInstanceStep|ApprovalSchemeStep>  $steps
     */
    public static function requesterMatchedSequence(Collection $steps): int|string|null {
        $requesterId = static::requesterId();
        if ($requesterId === null) {
            return null;
        }
        $requesterRoleIds = User::find($requesterId)?->activeRoles()->pluck('roles.id') ?? collect();

        $matchedSeq = null;
        foreach ($steps->sortBy('sequence') as $step) {
            $candidates = $step->is_advanced
                ? $step->approvers->map(fn ($a) => (object) ['approver_type' => $a->approver_type, 'approverable_id' => $a->approverable_id])
                : collect([(object) ['approver_type' => $step->approver_type, 'approverable_id' => $step->approverable_id]]);

            foreach ($candidates as $candidate) {
                if (($candidate->approver_type === 'user' && $candidate->approverable_id === $requesterId)
                    || ($candidate->approver_type === 'role' && $requesterRoleIds->contains($candidate->approverable_id))) {
                    $matchedSeq = $step->sequence;

                    break;
                }
            }
        }

        return $matchedSeq;
    }

    /**
     * Apakah submit dokumen ini langsung ter-approve (tanpa menunggu approver lain), sehingga `onApproved` berjalan dalam
     * alur submit oleh pengirim sendiri: tanpa skema aktif, skema tanpa langkah, atau pemohon cocok dengan langkah terakhir
     * (auto-approve pemohon, `runAutoApprovePass()`).
     */
    public static function wouldAutoApproveOnSubmit(Model $data, string $triggerOn = 'submit'): bool {
        $scheme = ApprovalScheme::query()->where('model', \get_class($data))->where('trigger_on', $triggerOn)->where('is_active', true)->first();
        if ($scheme === null) {
            return true;
        }

        $steps = $scheme->steps()->with('approvers')->get();
        if ($steps->isEmpty()) {
            return true;
        }

        $matched = static::requesterMatchedSequence($steps);

        return $matched !== null && (int) $matched === (int) $steps->max('sequence');
    }

    private static function runAutoApprovePass(self $instance, Collection $steps): void {
        $requesterId = static::requesterId();
        $matchedSeq  = static::requesterMatchedSequence($steps);

        if ($requesterId === null || $matchedSeq === null) {
            return;
        }
        $requesterRoleIds = User::find($requesterId)?->activeRoles()->pluck('roles.id') ?? collect();

        foreach ($steps as $step) {
            if ($step->sequence < $matchedSeq) {
                $step->update(['status' => FormStatus::SKIPPED]);
            } elseif ($step->sequence === $matchedSeq) {
                $step->update([
                    'status'      => FormStatus::APPROVED,
                    'acted_by_id' => $requesterId,
                    'acted_at'    => now(),
                ]);
                if ($step->is_advanced) {
                    foreach ($step->approvers as $approver) {
                        $isMatch = ($approver->approver_type === 'user' && $approver->approverable_id === $requesterId)
                            || ($approver->approver_type === 'role' && $requesterRoleIds->contains($approver->approverable_id));

                        $approver->update([
                            'status'      => $isMatch ? FormStatus::APPROVED : FormStatus::SKIPPED,
                            'acted_by_id' => $isMatch ? $requesterId : null,
                            'acted_at'    => $isMatch ? now() : null,
                        ]);
                    }
                }
            }
        }

        $nextPending = $steps->where('sequence', '>', $matchedSeq)->sortBy('sequence')->first();
        if ($nextPending) {
            $nextPending->update(['status' => FormStatus::PENDING]);
            $instance->update(['current_sequence' => $nextPending->sequence, 'status' => FormStatus::PENDING]);
        } else {
            // Sama seperti approval final normal di ApprovalInstanceController::approve():
            // current_sequence berakhir satu langkah setelah step terakhir.
            $instance->update(['current_sequence' => $matchedSeq + 1, 'status' => FormStatus::APPROVED]);
        }
    }
}
