<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession;

/**
 * Opens the person's session without writing it back. Chat asks every few seconds beside whatever page is open; writing the
 * session each time would overwrite what that page's own request has just put there (last write wins), use up notices meant
 * for the next page, and keep an unattended browser signed in past the organisation's idle time.
 */
class ReadOnlySession extends StartSession
{
    protected function saveSession($request): void {}
}
