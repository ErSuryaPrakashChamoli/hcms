<?php

namespace App\Domain\Platform\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Operability: e-mail to platform operators about new, spiking or recurring errors. Carries the redacted, normalised
 * message, location and counts only (never a tenant, person or request detail).
 */
class PlatformErrorAlert extends Notification
{
    /** @param  list<string>  $lines */
    public function __construct(private readonly string $subject, private readonly array $lines, private readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject);
        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail->action('Open errors', $this->url);
    }
}
