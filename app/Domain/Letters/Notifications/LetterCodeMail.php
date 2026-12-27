<?php

namespace App\Domain\Letters\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The one-time code for signing or declining a letter (LetterCodes). Sent directly, never queued, so the code sits in no table. */
class LetterCodeMail extends Notification
{
    public function __construct(#[\SensitiveParameter] private readonly string $code, private readonly string $purpose, private readonly int $minutes) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your code for '.$this->purpose)
            ->line("Your code is **{$this->code}**.")
            ->line("It works for {$this->minutes} minutes. Do not share it with anyone.");
    }
}
