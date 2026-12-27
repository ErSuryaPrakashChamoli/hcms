<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Models\User;
use App\Filament\Pages\MyJoining;
use App\Filament\Pages\MyProfile;
use App\Filament\Pages\SignLetter;
use App\Filament\Pages\TaskInbox;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * HCM programme (pre-boarding access): before joining day a joiner opens only the pre-boarding pages — My joining, My
 * profile, the task inbox — and the account pages (sign-out, password, MFA, profile). Any other workspace page sends them
 * to My joining. Their permissions are capped as well (User::isPreJoiner), so pages without a permission check of their
 * own (directory-like pages, home widgets) are covered by this list, and Livewire calls can only reach components
 * mounted from these pages.
 */
class LimitPreJoinerPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = (string) $request->route()?->getName();
        if (! $user instanceof User || ! str_starts_with($route, 'filament.admin.') || str_starts_with($route, 'filament.admin.auth.')
            || in_array($route, self::allowed(), true) || ! $user->isPreJoiner()) {
            return $next($request);
        }

        return $request->isMethod('GET') ? redirect()->to(MyJoining::getUrl()) : abort(403);
    }

    /** @return list<string> */
    public static function allowed(): array
    {
        return [MyJoining::getRouteName(), MyProfile::getRouteName(), TaskInbox::getRouteName(), SignLetter::getRouteName()];
    }
}
