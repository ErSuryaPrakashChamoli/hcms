<?php

namespace App\Domain\Website\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The website team invitation: a link to choose a password for the Website studio. Sent directly, never queued, so the
 * token never sits in the jobs table (as the workspace invitation, SaaS.2).
 */
class WebsiteTeamInvitation extends Notification
{
    use Queueable;

    public function __construct(
        #[\SensitiveParameter] private readonly string $url,
        private readonly string $site,
        private readonly string $role,
        private readonly int $hours,
        private readonly bool $reset = false,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->reset) {
            return (new MailMessage)
                ->subject("Choose a new password for the {$this->site} Website studio")
                ->line('Someone asked to reset the password of your Website studio account.')
                ->action('Choose a new password', $this->url)
                ->line("The link expires in {$this->hours} hours. If you did not ask for it, ignore this e-mail: your password stays as it is.");
        }

        return (new MailMessage)
            ->subject("You are invited to edit the {$this->site} website")
            ->line("You have been added to the {$this->site} website team as {$this->role}.")
            ->line('Choose a password to open the Website studio, where you edit pages, blog posts, SEO and marketing settings.')
            ->action('Choose your password', $this->url)
            ->line("The link expires in {$this->hours} hours. After that, ask for a new invitation.")
            ->line('For your security you will also set up an authenticator app (two-step sign-in) the first time you sign in.')
            ->line('If you were not expecting this, you can ignore this e-mail.');
    }
}
