<?php

namespace App\Support\Storage;

use Illuminate\Support\Facades\Storage;

/**
 * 2026-11-30: folders under the private disk that the running process cannot write.
 *
 * The local disk creates its folders private (0700), owned by whichever system account made them. When an artisan
 * command, a seeder or a queue worker runs as another account than the web server (root, or the deploy user), the
 * folder it creates (for example tenants/2 while seeding the demo organisation) is closed to the web server, and every
 * later upload into it fails with League\Flysystem\UnableToCreateDirectory. deploy.sh hands storage/ back to the web
 * server's account; this probe lets readiness (run by the web server through /health/ready) and the upload guard name
 * the folders that are still closed.
 *
 * Only the top levels are scanned (private, tenants, each tenant, each tenant's areas), where every upload starts, so
 * the probe stays cheap with many tenants.
 */
final class StorageWritability
{
    /**
     * Folders the current process cannot write, relative to storage/, at most $limit of them.
     *
     * @return list<string>
     */
    public static function closed(int $limit = 5, ?string $root = null): array
    {
        $closed = [];
        $visit = function (string $dir, int $depth) use (&$visit, &$closed, $limit): void {
            if (count($closed) >= $limit) {
                return;
            }
            if (! is_writable($dir) || ! is_executable($dir)) {
                $closed[] = self::relative($dir);

                return;
            }
            if ($depth === 0) {
                return;
            }
            foreach (glob($dir.'/*', GLOB_ONLYDIR | GLOB_NOSORT) ?: [] as $child) {
                if (! is_link($child)) {
                    $visit($child, $depth - 1);
                }
            }
        };
        // private → tenants → {tenant} → {area} (imports, documents, exports, ...).
        foreach ($root !== null ? [rtrim($root, '/')] : self::roots() as $dir) {
            if (is_dir($dir)) {
                $visit($dir, 3);
            }
        }

        return $closed;
    }

    /**
     * The folders behind the disks the storage roles are configured on. A role on object storage has no folders to
     * close, so only local disks count; roles sharing a disk are scanned once.
     *
     * @return list<string>
     */
    private static function roots(): array
    {
        $disks = array_unique(array_map('strval', array_filter([
            config('humiq.documents.disk'), config('humiq.storage.staging_disk'),
            config('humiq.storage.compliance_disk'), config('humiq.enterprise.warehouse_disk'),
        ])));

        return array_values(array_unique(array_map(
            fn (string $disk): string => rtrim(Storage::disk($disk)->path(''), '/'),
            array_filter($disks, fn (string $disk): bool => config("filesystems.disks.{$disk}.driver") === 'local'),
        )));
    }

    private static function relative(string $dir): string
    {
        $storage = rtrim(storage_path(), '/').'/';

        return str_starts_with($dir, $storage) ? 'storage/'.substr($dir, strlen($storage)) : $dir;
    }
}
