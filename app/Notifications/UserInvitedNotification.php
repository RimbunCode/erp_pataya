<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Sent when a User transitions into FormStatus::INVITED. Mail-only —
 * `database`/`broadcast` are deliberately excluded since the recipient
 * cannot yet log in to see an in-app notification.
 */
class UserInvitedNotification extends Notification {
    use Queueable;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage {
        $days = (int) config('auth.invitation.expire_days', 7);

        return (new MailMessage)
            ->subject(__('notification.user_invited.subject'))
            ->greeting(__('notification.user_invited.greeting', ['name' => $notifiable->name]))
            ->line(__('notification.user_invited.line'))
            ->action(__('notification.user_invited.action'), URL::temporarySignedRoute(
                'invitation.show',
                now()->addDays($days),
                ['user' => $notifiable->getKey(), 'hash' => sha1($notifiable->email)],
            ))
            ->line(__('notification.user_invited.expiry', ['days' => $days]));
    }
}
