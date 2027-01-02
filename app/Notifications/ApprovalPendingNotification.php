<?php

namespace App\Notifications;

use App\Models\Core\ApprovalInstanceStep;
use App\Notifications\Concerns\FormatsNotificationText;
use App\Services\Core\Notification\NotificationText;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to each candidate approver (direct user, or every user in a role)
 * when a step becomes PENDING — either the first step of a new approval
 * instance, or the next step after the previous one was decided.
 */
class ApprovalPendingNotification extends Notification {
    use FormatsNotificationText, Queueable;

    public function __construct(
        public ApprovalInstanceStep $step,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array {
        return ['database', 'broadcast', 'mail'];
    }

    public function toArray(object $notifiable): array {
        $document = $this->document();
        $label    = $document->code ?? $document->name ?? '';

        return [
            ...NotificationText::make('notification.approval.pending.title', 'notification.approval.pending.message', ['document' => $label]),
            'documentType' => $document::class,
            'documentId'   => $document->getKey(),
        ];
    }

    public function toMail(object $notifiable): MailMessage {
        $document = $this->document();
        $label    = $document->code ?? $document->name ?? '';

        return (new MailMessage)
            ->subject(__('notification.approval.pending.title'))
            ->line(__('notification.approval.pending.message', ['document' => $this->escapeMarkdown((string) $label)]));
    }

    /** Tanpa scope cabang: pengirim (mis. penyetuju cabang utama) belum tentu punya cabang dokumen di daftarnya. */
    private function document(): Model {
        $approval = $this->step->approvalInstance;
        $loaded   = $approval->relationLoaded('document') ? $approval->getRelation('document') : null;

        return $loaded ?? $approval->document()->withoutGlobalScope('branch')->firstOrFail();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
