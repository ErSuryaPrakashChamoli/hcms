<?php

namespace App\Http\Middleware;

use App\Domain\Chat\Services\ChatAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Messages and calls: only for people who may use them (ChatAccess), checked on every request. */
class EnsureChatAllowed
{
    public function __construct(private readonly ChatAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->access->allowed($request->user()), 403, 'Messages are not available to you.');

        return $next($request);
    }
}
