<?php

namespace App\Support\Mail;

use Filament\Notifications\Notification;
use Throwable;

/**
 * Owner decision 2026-12-04: a mail that cannot be sent (wrong mail sign-in, server down) never stops the work on a
 * screen. The work finishes, the error is logged, and the person sees one "Mail could not be sent." warning per request.
 * Callers that promise an e-mail ask sent() before saying so. Code that handles a failed mail itself (rolls back an
 * invitation, marks a delivery failed, counts a signup e-mail failure) sends inside handled(): there the error reaches it.
 * Scoped: one tally per request or job.
 */
final class MailFailures
{
    public const NOTICE = 'Mail could not be sent.';

    private int $count = 0;

    private bool $noticed = false;

    private int $handled = 0;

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

    /**
     * Runs sending work whose caller handles a failed mail itself: the mail error is thrown to it, as without this class.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function handled(callable $work): mixed
    {
        $this->handled++;
        try {
            return $work();
        } finally {
            $this->handled--;
        }
    }

    /** Whether a failed mail is thrown to the caller (handled() work). */
    public function throws(): bool
    {
        return $this->handled > 0;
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
