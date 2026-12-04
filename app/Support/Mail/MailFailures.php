<?php

namespace App\Support\Mail;

use Filament\Notifications\Notification;
use Throwable;

/**
 * Owner decision 2026-12-04: a mail that cannot be sent (wrong mail sign-in, server down) never stops the work on a
 * screen. The work finishes, the error is logged, and the person sees one "Mail could not be sent." warning per request.
 * Callers that promise an e-mail ask sent() before saying so. Scoped: one tally per request or job.
 */
final class MailFailures
{
    public const NOTICE = 'Mail could not be sent.';

    private int $count = 0;

    private bool $noticed = false;

    public function record(Throwable $error): void
    {
        $this->count++;
        report($error);

        // Only a signed-in person on a screen is told; a guest form (password reset, website enquiry) gives no hint.
        if (! $this->noticed && auth()->check()) {
            $this->noticed = true;
            Notification::make('mail-not-sent')->warning()->persistent()->title(self::NOTICE)->send();
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    /** Runs the sending work and says whether every mail in it went out. */
    public function sent(callable $work): bool
    {
        $before = $this->count;
        $work();

        return $this->count === $before;
    }
}
