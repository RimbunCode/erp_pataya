<?php

namespace App\Listeners\Core\Submission;

use App\Events\Core\DocumentStatusChanged;
use App\Models\User\User;
use App\Notifications\DocumentSubmittedNotification;
use App\Services\Core\Mention\MentionAudienceResolver;
use App\Services\Core\Notification\NotifyUser;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyRoleOnStatusChange implements ShouldQueue {
    public function handle(DocumentStatusChanged $event): void {
        $members    = User::whereHas('activeRoles', fn ($q) => $q->whereIn('name', $event->roles))->get();
        $candidates = app(MentionAudienceResolver::class)->notificationRecipients(collect(), $members, $event->document);
        if ($candidates->isEmpty()) {
            return;
        }

        app(NotifyUser::class)->send($candidates, new DocumentSubmittedNotification(
            $event->document,
            implode(',', $event->roles),
        ));
    }
}
