<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Models\User;
use App\Domain\Letters\Services\AppointmentAcceptance;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone sent an appointment letter opens nothing in the workspace until they accept it (AppointmentAcceptance): every page,
 * Livewire call and protected download goes to the one page that leads to the letter. Account pages (sign-out, password,
 * MFA) stay open.
 */
class HoldForAppointmentLetter
{
    public const ROUTE = 'letters.accept-first';

    public function __construct(private readonly AppointmentAcceptance $acceptance, private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = (string) $request->route()?->getName();
        if (! $user instanceof User || $user->tenant_id === null || $this->tenants->id() !== (int) $user->tenant_id
            || str_starts_with($route, 'filament.admin.auth.') || $this->acceptance->holding($user) === null) {
            return $next($request);
        }

        return $request->expectsJson() ? response()->json(['message' => 'Accept your appointment letter first.'], 403) : redirect()->route(self::ROUTE);
    }
}
