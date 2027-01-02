<?php

namespace App\Listeners\Core\Approval;

use App\Events\Core\ApprovalDecided;
use App\Notifications\ApprovalDecidedNotification;
use App\Services\Core\Notification\NotifyUser;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyApprovalDecision implements ShouldQueue {
    public function handle(ApprovalDecided $event): void {
        // Belum keputusan akhir (QA W11C-3). Dinilai dari event, bukan status saat antrean jalan.
        if (! $event->isFinalDecision()) {
            return;
        }

        $creator = $event->approvalInstance->document?->createdBy;
        // Disetujui otomatis saat diajukan: pembuat yang mengajukan sendiri sudah tahu, pembuat lain tetap diberi tahu.
        if (! $creator || ($event->automatic && $event->actorId === $creator->getKey())) {
            return;
        }

        app(NotifyUser::class)->send($creator, new ApprovalDecidedNotification(
            $event->approvalInstance,
            $event->decision,
            $event->notes,
        ));
    }
}
