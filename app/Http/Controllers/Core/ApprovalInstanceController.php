<?php

namespace App\Http\Controllers\Core;

use App\Enums\FormStatus;
use App\Events\Core\ApprovalDecided;
use App\Http\Controllers\Controller;
use App\Http\Requests\Core\ApprovalDecisionRequest;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Model;
use App\Services\Core\Approval\ApprovalAccessService;
use App\Services\Core\BranchAccess;
use App\Services\Core\CommandBranchScope;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class ApprovalInstanceController extends Controller {
    public function __construct(Request $request) {
        $this->ignorePermission = true;
        parent::__construct($request, ApprovalInstanceStep::class);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        $user    = $request->user();
        $roleIds = $user->activeRoles->pluck('id');

        $steps = ApprovalInstanceStep::query()
            ->whereNot('status', 'waiting')
            ->whereNot('status', 'skipped')
            ->where(function (Builder $query) use ($user, $roleIds) {
                // single-approver: cocok langsung di kolom step
                $query->where(function (Builder $query) use ($user, $roleIds) {
                    $query->where('is_advanced', false)
                        ->where(function (Builder $query) use ($user, $roleIds) {
                            $query->where(function (Builder $query) use ($roleIds) {
                                $query->where('approver_type', 'role')
                                    ->where(function (Builder $query) use ($roleIds) {
                                        $query->where(function (Builder $query) use ($roleIds) {
                                            $query->where('status', 'pending')
                                                ->whereIn('approverable_id', $roleIds);
                                        })->orWhere(function (Builder $query) use ($roleIds) {
                                            $query->whereIn('status', ['approved', 'rejected'])
                                                ->whereIn('approverable_id', $roleIds);
                                        });
                                    });
                            })->orWhere(function (Builder $query) use ($user) {
                                $query->where('approver_type', 'user')
                                    ->where('approverable_id', $user->id);
                            });
                        });
                })
                    // multi-approver: cocok di approver anak
                    ->orWhere(function (Builder $query) use ($user, $roleIds) {
                        $query->where('is_advanced', true)
                            ->whereHas('approvers', function (Builder $q) use ($user, $roleIds) {
                                $q->where(function (Builder $q) use ($user) {
                                    $q->where('approver_type', 'user')->where('approverable_id', $user->id);
                                })->orWhere(function (Builder $q) use ($roleIds) {
                                    $q->where('approver_type', 'role')->whereIn('approverable_id', $roleIds);
                                });
                            });
                    })
                    // histori: sudah acted_by user ini
                    ->orWhere('acted_by_id', $user->id);
            });
        // Langkah dokumen finance cabang lain tidak tampil bagi pengguna yang dibatasi cabang (P3).
        app(FinanceBranchAccess::class)->scopeApprovalSteps($steps);
        // Daftar mengikuti cabang aktif (Aturan Cabang butir 1); dokumen cabang lain tidak tampil.
        $visible = ApprovalInstance::query()->withoutGlobalScopes()->select('id');
        app(CommandBranchScope::class)->constrainMorphed($visible, 'document_type', 'document_id');
        $steps->whereIn('approval_instance_id', $visible);
        $steps->dataTable($request);

        return Inertia::render('Core/ApprovalInstanceIndex');
    }

    public function show(Request $request, ApprovalInstance $approvalInstance) {
        abort_unless(app(ApprovalAccessService::class)->canAccessInstance($request->user(), $approvalInstance), 403);
        // Dokumen cabang lain yang boleh dijangkau: halaman konfirmasi pindah cabang, bukan 404 (Aturan Cabang butir 2).
        BranchAccess::confirmLoggedDocumentBranch($request, $request->user(), $approvalInstance->document_type, $approvalInstance->document_id);

        $document = $approvalInstance->document;
        abort_if(! $document, 404);

        $routeName  = "{$document->route}.show";
        $routeParam = $this->resolveRouteParameter($routeName, $document);
        $targetUrl  = URL::temporarySignedRoute($routeName, now()->addDays(max(1, (int) config('auth.document_link.expire_days', 30))), [
            $routeParam => $document->id,
            'u'         => $request->user()->id,
        ]);

        return redirect()->to($targetUrl);
    }

    private function resolveRouteParameter(string $routeName, Model $document): string {
        $route = Route::getRoutes()->getByName($routeName);

        return $route?->parameterNames()[0] ?? Str::camel(class_basename($document));
    }

    /**
     * Kunci baris instance lalu step di dalam transaksi yang sedang berjalan, kemudian validasi
     * ulang hak memutuskan pada state TERKUNCI.
     *
     * Guard di decision() memakai model hasil route-binding sebelum transaksi, jadi dua keputusan
     * bersamaan pada step yang sama sama-sama lolos. Tanpa re-check ini yang kalah menimpa
     * acted_by, mengirim ApprovalDecided dua kali, dan pada step final dapat menjalankan
     * onApproved()/onRejected() dua kali. Instance dikunci lebih dulu agar urutan kunci selalu
     * sama (instance -> step) dan keputusan pada instance yang sama diserialkan.
     *
     * @return ApprovalInstanceStep|null step segar yang terkunci, atau null bila sudah tak bisa diputuskan
     */
    private function lockDecidableStep(ApprovalInstanceStep $step): ?ApprovalInstanceStep {
        DB::table('approval_instances')->where('id', $step->approval_instance_id)->lockForUpdate()->value('id');

        $locked = ApprovalInstanceStep::query()->whereKey($step->getKey())->lockForUpdate()->first();

        return $locked?->canBeDecidedBy(Auth::user()) ? $locked : null;
    }

    private function unavailableResponse() {
        return back()->with('alert', [
            'message' => __('core/form.approvalDecision.unavailable'),
        ]);
    }

    private function approve(ApprovalInstanceStep $approvalInstanceStep, ?string $notes = null) {
        $level = DB::transactionLevel();
        DB::beginTransaction();
        $approvalInstanceStep = $this->lockDecidableStep($approvalInstanceStep);
        if ($approvalInstanceStep === null) {
            DB::rollBack();

            return $this->unavailableResponse();
        }
        $approval = $approvalInstanceStep->approvalInstance;

        if ($approvalInstanceStep->is_advanced) {
            $this->recordApproverChildDecision($approvalInstanceStep, FormStatus::APPROVED);
        }

        $approvalInstanceStep->update([
            'status'      => FormStatus::APPROVED,
            'acted_at'    => now(),
            'acted_by_id' => Auth::user()->id,
            'notes'       => $notes,
        ]);

        $isApproved  = true;
        $nextPending = null;

        $approval->current_sequence += 1;

        foreach ($approval->steps()->orderBy('sequence')->get() as $step) {
            if ($approval->current_sequence == $step->sequence && $step->status == FormStatus::WAITING) {
                $step->update([
                    'status' => FormStatus::PENDING,
                ]);
                $isApproved  = false;
                $nextPending = $step;

                continue;
            }

            // SKIPPED (auto-approve partial) tidak menghalangi final approval.
            if (! \in_array($step->status, [FormStatus::APPROVED, FormStatus::SKIPPED], true)) {
                $isApproved = false;
            }
        }

        if ($isApproved) {
            $approval->fill([
                'status' => FormStatus::APPROVED,
            ]);
            $approval->save();

            $document     = $this->documentOf($approval);
            $serviceClass = $document::$service ?? null;
            $result       = null;

            // onApproved() berjalan di transaksi yang sama dengan status instance/step: bila ia melempar (mis.
            // ValidationException karena peran akun tak ter-resolve, Requirement 13.7), seluruh keputusan
            // digulung sehingga instance dan step kembali pending dan approver dapat mengulang setelah profil
            // dilengkapi. Galat tetap diteruskan ke pengguna. ApprovalDecided baru dikirim setelah commit agar
            // notifikasi dan lampiran PDF tidak keluar untuk keputusan yang digulung.
            try {
                if ($serviceClass) {
                    $result = app($serviceClass)->onApproved($document);
                }
                DB::commit();
            } catch (Throwable $e) {
                // Kembali ke level sebelum beginTransaction: onApproved() dapat membocorkan level transaksinya sendiri.
                DB::rollBack($level);

                throw $e;
            }

            event(new ApprovalDecided($approval, 'approved'));

            return $serviceClass ? $this->asInertiaResponse($result) : back();
        }
        $approval->save();
        DB::commit();

        event(new ApprovalDecided($approval, 'approved', $nextPending, isFinal: false));

        return back();
    }

    /**
     * onApproved()/onRejected() Service mengembalikan model/null, bukan response. Permintaan
     * Inertia wajib dijawab redirect/response valid, kalau tidak klien menampilkan modal error
     * walau keputusan sudah tersimpan (dan klik ulang berakhir 403).
     */
    private function asInertiaResponse(mixed $result): mixed {
        return $result instanceof SymfonyResponse ? $result : back();
    }

    /**
     * Dokumen tanpa scope cabang: cabangnya sudah diperiksa di `decision()`, dan pengguna cabang utama boleh memutuskan
     * dokumen cabang yang tidak masuk daftarnya. Dipasang sebagai relasi supaya listener melihat dokumen yang sama.
     */
    private function documentOf(ApprovalInstance $approval): Model {
        $document = $approval->document()->withoutGlobalScope('branch')->firstOrFail();
        $approval->setRelation('document', $document);

        return $document;
    }

    private function recordApproverChildDecision(ApprovalInstanceStep $step, FormStatus $status): void {
        $user    = Auth::user();
        $roleIds = $user->activeRoles->pluck('id');

        $matched = $step->approvers()
            ->where(function ($q) use ($user, $roleIds) {
                $q->where(function ($q) use ($user) {
                    $q->where('approver_type', 'user')->where('approverable_id', $user->id);
                })->orWhere(function ($q) use ($roleIds) {
                    $q->where('approver_type', 'role')->whereIn('approverable_id', $roleIds);
                });
            })
            ->where('status', FormStatus::PENDING->value)
            ->first();

        if ($matched) {
            $matched->update([
                'status'      => $status,
                'acted_by_id' => $user->id,
                'acted_at'    => now(),
            ]);
        }

        $step->approvers()->where('status', FormStatus::PENDING->value)->update(['status' => FormStatus::SKIPPED->value]);
    }

    private function reject(ApprovalInstanceStep $approvalInstanceStep, ?string $notes = null) {
        $level = DB::transactionLevel();
        DB::beginTransaction();
        $approvalInstanceStep = $this->lockDecidableStep($approvalInstanceStep);
        if ($approvalInstanceStep === null) {
            DB::rollBack();

            return $this->unavailableResponse();
        }
        $approval = $approvalInstanceStep->approvalInstance;

        if ($approvalInstanceStep->is_advanced) {
            $this->recordApproverChildDecision($approvalInstanceStep, FormStatus::REJECTED);
        }

        $approvalInstanceStep->update([
            'status'      => FormStatus::REJECTED,
            'acted_at'    => now(),
            'acted_by_id' => Auth::user()->id,
            'notes'       => $notes,
        ]);

        $isRejected = false;
        $approval->current_sequence += 1;
        foreach ($approval->steps()->get() as $step) {
            if ($isRejected) {
                $step->update([
                    'status' => FormStatus::SKIPPED,
                ]);
                $approval->current_sequence += 1;
            }
            if ($step->status == FormStatus::REJECTED) {
                $isRejected = true;
            }
        }

        if ($isRejected) {
            $approval->fill([
                'status' => FormStatus::REJECTED,
            ]);
            $approval->save();

            $document     = $this->documentOf($approval);
            $serviceClass = $document::$service ?? null;
            $result       = null;

            // Sama dengan approve() (Q-P2-43): onRejected() berjalan di transaksi yang sama dengan status
            // instance/step; bila melempar, keputusan digulung (instance/step kembali pending, dokumen tetap
            // need_approval) dan galat diteruskan. ApprovalDecided dikirim setelah commit.
            try {
                if ($serviceClass) {
                    $result = app($serviceClass)->onRejected($document);
                }
                DB::commit();
            } catch (Throwable $e) {
                // Kembali ke level sebelum beginTransaction: onRejected() dapat membocorkan level transaksinya sendiri.
                DB::rollBack($level);

                throw $e;
            }

            event(new ApprovalDecided($approval, 'rejected', notes: $notes));

            return $serviceClass ? $this->asInertiaResponse($result) : back();
        }
        $approval->save();
        DB::commit();

        return back();
    }

    public function decision(ApprovalDecisionRequest $request, ApprovalInstanceStep $approvalInstanceStep) {
        $data     = $request->validated();
        $decision = $data['decision'];

        // Batas cabang dokumen finance (P3): diperiksa pada SETIAP langkah, bukan hanya saat onApproved() di langkah
        // terakhir, dari kolom tersimpan sebelum langkah mana pun berubah.
        $instance = $approvalInstanceStep->approvalInstance;
        app(FinanceBranchAccess::class)->assertApprovalDocumentAccessible($instance?->document_type, $instance?->document_id);
        // Aturan Cabang butir 3, semua jenis dokumen: 404 seragam kecuali cabang aktif sama atau pengguna cabang utama.
        if ($instance && class_exists($instance->document_type)) {
            BranchAccess::assertDocumentsAccessible($request->user(), $instance->document_type, [$instance->document_id]);
        }

        if (! $approvalInstanceStep->canBeDecidedBy($request->user())) {
            // Bukan kandidat sama sekali: tolak. Kandidat yang mengklik ulang / membuka halaman
            // basi (step sudah diputuskan, dibatalkan, atau belum gilirannya) cukup diberi tahu.
            abort_unless($approvalInstanceStep->isCandidate($request->user()), 403);

            return $this->unavailableResponse();
        }

        return $this->$decision($approvalInstanceStep, $data['notes'] ?? null);
    }
}
