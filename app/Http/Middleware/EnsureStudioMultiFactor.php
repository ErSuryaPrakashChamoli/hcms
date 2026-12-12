<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\MultiFactor;
use Closure;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * The Website studio's "set up an authenticator first" check, in place of Filament's: Filament decides once for the whole
 * panel, this decides per person (MultiFactor::requiredFor), so someone an administrator turned multi-factor
 * authentication off for goes straight in. Only attached while the studio requires it (humiq.website.team_mfa_required).
 */
class EnsureStudioMultiFactor
{
    public function __construct(private readonly MultiFactor $mfa) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $user = Filament::auth()->user();
        // Raw attributes (User::hasMfaEnabled): an instance that did not load the column must not 500 under strict mode.
        $passes = $user instanceof User
            ? $user->hasMfaEnabled() || ! $this->mfa->requiredFor($user)
            : $user !== null && MultiFactorChallenge::make()->hasEnabledProviders($user);
        if ($passes) {
            return $next($request);
        }

        return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }
}
