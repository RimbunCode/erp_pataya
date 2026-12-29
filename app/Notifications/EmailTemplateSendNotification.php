<?php

namespace App\Notifications;

use Symfony\Component\Mime\Email;
use Illuminate\Support\Facades\Storage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmailTemplateSendNotification extends Notification implements ShouldQueue {
    use Queueable;

    public function __construct(
        protected string $renderedSubject,
        protected string $renderedBody,
        protected array $attachments = [],
        protected ?string $fromName = null,
        protected array $embeds = [],
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage {
        $mail = (new MailMessage)
            ->subject($this->renderedSubject)
            ->view('mail.email-template', ['body' => $this->renderedBody]);

        // `??`: notifikasi yang sudah di antrean sebelum deploy belum punya properti ini.
        self::embed($mail, $this->embeds ?? []);

        if ($this->fromName) {
            // Alamat pengirim TETAP dari config, tidak pernah dari input
            // user — hanya nama tampilan yang berasal dari request.
            $mail->from(config('mail.from.address'), $this->fromName);
        }

        foreach ($notifiable->cc ?? [] as $ccAddress) {
            $mail->cc($ccAddress);
        }
        foreach ($notifiable->bcc ?? [] as $bccAddress) {
            $mail->bcc($bccAddress);
        }

        foreach ($this->attachments as $attachment) {
            $mail->attach($attachment['path'], ['as' => $attachment['name']]);
        }

        return $mail;
    }

    /**
     * Antrean hanya membawa path; isinya dibaca saat surel dibuat.
     *
     * @param  list<array{cid: string, path: string, mime: string}>  $embeds
     */
    public static function embed(MailMessage $mail, array $embeds): void {
        if ($embeds !== []) {
            $mail->withSymfonyMessage(function (Email $email) use ($embeds): void {
                foreach ($embeds as $image) {
                    // Berkas yang sudah hilang dilewati, bukan jadi bagian kosong.
                    $bytes = Storage::get($image['path']);
                    if ($bytes !== null) {
                        $email->embed($bytes, $image['cid'], $image['mime']);
                    }
                }
            });
        }
    }
}
