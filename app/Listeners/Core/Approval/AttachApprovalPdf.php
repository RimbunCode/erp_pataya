<?php

namespace App\Listeners\Core\Approval;

use App\Enums\FormStatus;
use App\Events\Core\ApprovalDecided;
use App\Jobs\Core\AttachGeneratedPdfJob;
use Illuminate\Contracts\Queue\ShouldQueue;

class AttachApprovalPdf implements ShouldQueue {
    public function handle(ApprovalDecided $event): void {
        // `nextPendingStep`: keputusan tingkat awal bisa diproses antrean sesudah status akhirnya APPROVED (PDF dobel, W11C-3).
        if ($event->decision !== 'approved' || $event->nextPendingStep !== null || $event->approvalInstance->status?->value !== FormStatus::APPROVED->value) {
            return;
        }

        AttachGeneratedPdfJob::dispatch($event->approvalInstance, $event->actorId, $event->branchId);
    }
}
