<?php

namespace App\Filament\Support;

use App\Domain\Platform\Support\DemoAccountLocked;
use Closure;
use Filament\Notifications\Notification;
use Throwable;

use function Livewire\on;

/**
 * The demo organisation's shared sign-ins refuse a new password, address or authenticator, and deletion
 * (DemoOrganisation). The screens that offer those changes leave them out for such an account; on any other path (a bulk
 * action, an action this list misses) the refusal is a notice on the page, never the server-error page. Nothing was saved.
 */
final class DemoAccountGuard
{
    public static function register(): void
    {
        on('exception', function (mixed $target, Throwable $e, Closure $stopPropagation): void {
            if (! $e instanceof DemoAccountLocked) {
                return;
            }
            Notification::make()->warning()
                ->title('Shared demo sign-in')
                ->body($e->getMessage().' Nothing was changed.')
                ->send();
            $stopPropagation();
        });
    }
}
