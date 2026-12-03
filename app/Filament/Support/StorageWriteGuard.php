<?php

namespace App\Filament\Support;

use App\Support\Storage\StorageWritability;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use League\Flysystem\FilesystemOperationFailed;
use Livewire\Component;
use Livewire\Form;
use Throwable;

use function Livewire\on;

/**
 * 2026-11-30 (production: Data import → Master uploads → Employees showed the server-error page with
 * "Unable to create a directory at …/storage/app/private/tenants/2/imports"). A file that cannot be written to the
 * server's storage — a folder the web server's account may not write, a full disk — is a server problem, not the
 * person's: on any screen the upload stops with a notice saying nothing was saved and who can fix it, and the cause
 * (with the closed folders) goes to the log for the administrator. The page stays as it was.
 *
 * The fix itself is on the server: ./deploy.sh hands storage/ back to the web server's account
 * (docs/operations/deploy-commands.md, "Uploads fail").
 */
final class StorageWriteGuard
{
    /** The Flysystem operations that put something on the disk. */
    private const WRITES = [
        FilesystemOperationFailed::OPERATION_WRITE,
        FilesystemOperationFailed::OPERATION_CREATE_DIRECTORY,
        FilesystemOperationFailed::OPERATION_MOVE,
        FilesystemOperationFailed::OPERATION_COPY,
        FilesystemOperationFailed::OPERATION_SET_VISIBILITY,
    ];

    public static function register(): void
    {
        on('exception', function (mixed $target, Throwable $e, Closure $stopPropagation): void {
            if (! self::applies($e)) {
                return;
            }
            $component = $target instanceof Form ? $target->getComponent() : $target;
            if (! $component instanceof Component) {
                return;
            }

            self::handle($component, $e);
            $stopPropagation();
        });
    }

    public static function applies(Throwable $e): bool
    {
        return $e instanceof FilesystemOperationFailed && in_array($e->operation(), self::WRITES, true);
    }

    public static function handle(Component $component, Throwable $e): void
    {
        Notification::make()->danger()
            ->title('The file could not be saved')
            ->body('The server could not store the file, so nothing was saved. This is a server setting, not a problem with your file: ask your system administrator to make the application\'s storage folder writable, then try again.')
            ->persistent()
            ->send();

        Log::error('A file could not be written to storage; the upload was stopped and the person told.', [
            'component' => $component::class,
            'operation' => $e instanceof FilesystemOperationFailed ? $e->operation() : null,
            'message' => $e->getMessage(),
            'closed_folders' => StorageWritability::closed(),
            'process_user' => function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : get_current_user(),
            'fix' => 'Run ./deploy.sh, or as root: chown -R <web user>:<web group> storage bootstrap/cache (docs/operations/deploy-commands.md, "Uploads fail").',
        ]);
    }
}
