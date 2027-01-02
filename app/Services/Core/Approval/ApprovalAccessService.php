<?php

namespace App\Services\Core\Approval;

use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Kelayakan akses terhadap approval instance, dipakai bersama oleh
 * `ApprovalInstanceController` (boleh membuka dokumen) dan
 * `UserController::showSignature()` (boleh melihat tanda tangan approver).
 *
 * Dipisah ke service justru supaya kedua pemakai itu tidak punya salinan
 * aturan masing-masing: aturan siapa-boleh-melihat-approval-apa cukup rumit
 * (single vs advanced approver, user vs role, plus riwayat acted_by) sehingga
 * dua salinan pasti akan menyimpang.
 */
class ApprovalAccessService {
    /**
     * Apakah user terlibat pada approval instance ini, baik sebagai kandidat
     * approver (langsung maupun lewat role) atau sebagai orang yang pernah
     * bertindak di salah satu step-nya.
     */
    public function canAccessInstance(?User $user, ApprovalInstance $approvalInstance): bool {
        if (! $user) {
            return false;
        }

        $roleIds = $user->activeRoles->pluck('id');

        return $approvalInstance->steps()
            ->where(function (Builder $query) use ($user, $roleIds) {
                $this->applyInvolvementFilter($query, $user, $roleIds);
            })
            ->exists();
    }

    /**
     * Apakah `$viewer` boleh melihat tanda tangan milik `$owner` (FR7).
     *
     * Dua jalan: pemilik akun itu sendiri, atau kedua orang sama-sama
     * terlibat pada setidaknya satu approval instance -- `$owner` sebagai
     * penandatangan (`acted_by_id`), `$viewer` sebagai pihak yang berhak
     * membuka instance itu.
     */
    public function canViewSignatureOf(?User $viewer, User $owner): bool {
        if (! $viewer) {
            return false;
        }

        if ($viewer->id === $owner->id) {
            return true;
        }

        $roleIds = $viewer->activeRoles->pluck('id');

        return ApprovalInstance::query()
            ->tap(fn (Builder $query) => $this->constrainToReachableBranches($query, $viewer))
            // Instance yang memuat tanda tangan $owner.
            ->whereHas('steps', function (Builder $query) use ($owner) {
                $query->where('acted_by_id', $owner->id);
            })
            // ... DAN yang boleh dibuka oleh $viewer. Dua whereHas terpisah,
            // bukan satu: keduanya boleh dipenuhi oleh STEP YANG BERBEDA di
            // instance yang sama, yang justru kasus lazimnya (approver step 1
            // melihat tanda tangan approver step 2).
            ->whereHas('steps', function (Builder $query) use ($viewer, $roleIds) {
                $this->applyInvolvementFilter($query, $viewer, $roleIds);
            })
            ->exists();
    }

    /**
     * Pemilik tanda tangan lain yang boleh dilihat `$viewer`, sebagai subquery id (aturan `canViewSignatureOf`).
     *
     * @return Builder<ApprovalInstanceStep>
     */
    public function visibleSignerIds(User $viewer): Builder {
        $roleIds = $viewer->activeRoles->pluck('id');

        return ApprovalInstanceStep::query()->select('acted_by_id')->whereNotNull('acted_by_id')->whereIn(
            'approval_instance_id',
            ApprovalInstance::query()->select('id')
                ->tap(fn (Builder $query) => $this->constrainToReachableBranches($query, $viewer))
                ->whereHas('steps', fn (Builder $query) => $this->applyInvolvementFilter($query, $viewer, $roleIds)),
        );
    }

    /**
     * Hanya instance yang dokumennya ada di cabang yang boleh dipakai `$viewer` (aturan rincian, bukan cabang aktif):
     * keterlibatan lewat peran tidak menjangkau dokumen cabang lain. Pengguna cabang utama dan jenis dokumen tanpa cabang
     * tidak disaring.
     */
    private function constrainToReachableBranches(Builder $instances, User $viewer): void {
        if (BranchAccess::isMainBranchUser($viewer)) {
            return;
        }
        $branches = BranchAccess::ownedEnabledBranchIds($viewer);
        $types    = ApprovalInstance::query()->withoutGlobalScopes()->distinct()->pluck('document_type');

        $instances->where(function (Builder $any) use ($types, $branches): void {
            $any->whereRaw('1 = 0');
            foreach ($types as $type) {
                $any->orWhere(function (Builder $one) use ($type, $branches): void {
                    $one->where('document_type', $type);
                    if (! BranchAccess::isDocumentGuarded($type)) {
                        return;
                    }
                    $model  = new $type;
                    $column = $model->getTable() . '.' . $type::getBranchColumn();
                    $one->whereIn('document_id', $type::query()->withoutGlobalScopes()->select($model->getQualifiedKeyName())
                        ->where(fn (Builder $documents) => $documents->whereIn($column, $branches)
                            ->when(method_exists($type, 'branchFilterIncludesUnassigned') && $type::branchFilterIncludesUnassigned(), fn (Builder $query) => $query->orWhereNull($column))));
                });
            }
        });
    }

    /**
     * Filter step yang melibatkan user: sebagai approver tunggal (kolom di
     * step), sebagai approver anak pada step advanced, atau sebagai pelaku
     * keputusan yang tercatat.
     *
     * @param  Collection<int, string>  $roleIds
     */
    private function applyInvolvementFilter(Builder $query, User $user, $roleIds): void {
        $query->where(function (Builder $query) use ($user, $roleIds) {
            // single-approver
            $query->where(function (Builder $query) use ($user, $roleIds) {
                $query->where('is_advanced', false)
                    ->where(function (Builder $query) use ($user, $roleIds) {
                        $query->where(function (Builder $query) use ($roleIds) {
                            $query->where('approver_type', 'role')
                                ->whereIn('approverable_id', $roleIds);
                        })->orWhere(function (Builder $query) use ($user) {
                            $query->where('approver_type', 'user')
                                ->where('approverable_id', $user->id);
                        });
                    });
            })
                // multi-approver: ada sebagai approver anak
                ->orWhere(function (Builder $query) use ($user, $roleIds) {
                    $query->where('is_advanced', true)
                        ->whereHas('approvers', function (Builder $q) use ($user, $roleIds) {
                            $q->where(function ($q) use ($user) {
                                $q->where('approver_type', 'user')->where('approverable_id', $user->id);
                            })->orWhere(function ($q) use ($roleIds) {
                                $q->where('approver_type', 'role')->whereIn('approverable_id', $roleIds);
                            });
                        });
                })
                ->orWhere('acted_by_id', $user->id);
        });
    }
}
