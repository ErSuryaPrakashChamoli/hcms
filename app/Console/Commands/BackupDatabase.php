<?php

namespace App\Console\Commands;

use App\Support\Operations\DatabaseBackups;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Throwable;

/**
 * HCM programme (operations): the database dump the deploy (§9 step 2) and recovery runbooks ask for, its checksum and
 * the retention; --verify checks an existing dump instead. Scheduled only when HUMIQ_BACKUP_SCHEDULED is on.
 */
class BackupDatabase extends Command
{
    protected $signature = 'humiq:backup
        {--connection= : Database connection (default: the application\'s)}
        {--keep= : Delete this command\'s dumps older than this many days (default: HUMIQ_BACKUP_KEEP_DAYS)}
        {--verify= : Check the checksum and gzip stream of this dump file instead of taking one}
        {--list : List the dumps in the backup folder}
        {--scheduled : The nightly run: does nothing unless HUMIQ_BACKUP_SCHEDULED is on}';

    protected $description = 'Dump the database (gzip + SHA-256), prune old dumps, or verify or list dumps';

    public function handle(DatabaseBackups $backups): int
    {
        if ($this->option('scheduled') && ! config('humiq.backup.scheduled')) {
            $this->info('Scheduled backups are off (HUMIQ_BACKUP_SCHEDULED).');

            return self::SUCCESS;
        }
        if ($this->option('list')) {
            $rows = array_map(fn (array $b) => [basename($b['file']), Number::fileSize($b['bytes']), $b['at']->toDateTimeString()], $backups->list());
            $rows === [] ? $this->info('No dumps in '.$backups->directory().'.') : $this->table(['File', 'Size', 'Taken'], $rows);

            return self::SUCCESS;
        }
        if (filled($file = $this->option('verify'))) {
            if ($backups->verify((string) $file)) {
                $this->info('Checksum and gzip stream are good: '.basename((string) $file));

                return self::SUCCESS;
            }
            $this->error('The dump is missing, damaged or does not match its checksum: '.basename((string) $file));

            return self::FAILURE;
        }

        try {
            $dump = $backups->dump($this->option('connection') ?: null);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            report($e);

            return self::FAILURE;
        }
        if (! $backups->verify($dump['file'])) {
            $this->error('The dump was written but does not read back: '.basename($dump['file']));

            return self::FAILURE;
        }
        $pruned = $backups->prune((int) ($this->option('keep') ?? config('humiq.backup.keep_days', 35)));
        $this->info('Dump taken: '.$dump['file'].' ('.Number::fileSize($dump['bytes']).', sha256 '.$dump['sha256'].').');
        $this->line($pruned.' older dump(s) removed. Copy the dump off this host, encrypted.');

        return self::SUCCESS;
    }
}
