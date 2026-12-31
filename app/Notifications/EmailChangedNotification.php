<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Pemberitahuan ke alamat LAMA bahwa email akun diganti; alamat baru sengaja tidak disebut. */
class EmailChangedNotification extends Notification {
    use Queueable;

    public function __construct(public string $name) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage {
        return (new MailMessage)
            ->subject(__('notification.email_changed.subject'))
            ->greeting(__('notification.email_changed.greeting', ['name' => $this->name]))
            ->line(__('notification.email_changed.line'))
            ->line(__('notification.email_changed.action'));
    }
}
