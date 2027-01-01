<?php

namespace App\Notifications;

use App\Models\Finances\FiscalPeriod;
use App\Models\User\User;
use App\Services\Core\Notification\NotificationText;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Pemberitahuan in-app saat periode fiskal dibuka kembali (Finance Fase 6, Requirement 7.6), dikirim ke pemegang
 * izin `close_period`. Hanya kanal `database` dan `broadcast` (bel notifikasi); tanpa email.
 */
class PeriodReopenedNotification extends Notification {
    use Queueable;

    public function __construct(
        public FiscalPeriod $period,
        public ?User $by,
        public string $reason,
        public string $from,
        public string $to,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array {
        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array {
        return [
            ...NotificationText::make('notification.period_reopened.title', 'notification.period_reopened.message', [
                'period' => $this->period->name,
                'user'   => $this->by?->name ?? '-',
                'from'   => ['key' => "finances/fiscalPeriod.status_labels.{$this->from}"],
                'to'     => ['key' => "finances/fiscalPeriod.status_labels.{$this->to}"],
                'reason' => $this->reason,
            ]),
            'documentType' => FiscalPeriod::class,
            'documentId'   => $this->period->getKey(),
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
