<?php

namespace App\Notifications;

use App\Enums\TodoReminderStage;
use App\Models\Core\Todo;
use App\Notifications\Concerns\FormatsNotificationText;
use App\Services\Core\Notification\NotificationText;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Due-date reminder untuk sebuah ToDo. Satu class mencakup seluruh stage
 * (lead H-x, hari-H, overdue) karena stage cuma beda di lang key mana yang
 * di-resolve — documentType/documentId identik, dan kontrak toArray()
 * dasarnya sama untuk semua stage.
 */
class TodoReminderNotification extends Notification {
    use FormatsNotificationText, Queueable;

    public function __construct(
        public Todo $todo,
        public TodoReminderStage $stage,
        public int $offsetDays,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array {
        return ['database', 'broadcast', 'mail'];
    }

    public function toArray(object $notifiable): array {
        return [
            ...NotificationText::make(
                "notification.todo_reminder.{$this->stage->value}.title",
                "notification.todo_reminder.{$this->stage->value}.message",
                $this->messageParams($this->todoLabel($this->todo)),
            ),
            'documentType' => Todo::class,
            'documentId'   => $this->todo->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage {
        return (new MailMessage)
            ->subject($this->title())
            ->line(__("notification.todo_reminder.{$this->stage->value}.message", $this->messageParams($this->escapeMarkdown($this->todoLabel($this->todo)))));
    }

    public function toBroadcast(object $notifiable): BroadcastMessage {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    private function title(): string {
        return __("notification.todo_reminder.{$this->stage->value}.title");
    }

    /** @return array<string, mixed> */
    private function messageParams(string $label): array {
        return [
            'document' => $label,
            'days'     => abs($this->offsetDays),
            'due_date' => $this->todo->due_date?->format('d/m/Y H:i') ?? '',
        ];
    }
}
