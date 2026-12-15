<?php

namespace App\Support\Operations;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * HCM programme (operations): one command for the dump the deploy and recovery runbooks ask for
 * (docs/operations/backup-and-disaster-recovery.md §2). MySQL / MariaDB: a consistent `mysqldump --single-transaction`
 * streamed into gzip, the password passed in a private defaults file (never on the command line); SQLite: a copy of the
 * file. Every dump gets a SHA-256 file and a manifest line; dumps older than the retention are pruned. A dump holds
 * personal data: copy it off the host encrypted, as the runbook says.
 */
final class DatabaseBackups
{
    public const PATTERN = '/^db-[a-z0-9_]+-\d{8}-\d{6}\.(sql\.gz|sqlite\.gz)$/';

    /** @return array{file: string, sha256: string, bytes: int} */
    public function dump(?string $connection = null): array
    {
        $connection ??= (string) config('database.default');
        $config = (array) config("database.connections.{$connection}");
        $driver = (string) ($config['driver'] ?? '');
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException("Backups support MySQL, MariaDB and SQLite connections, not [{$driver}].");
        }
        File::ensureDirectoryExists($dir = $this->directory(), 0700);
        $name = 'db-'.preg_replace('/[^a-z0-9_]/', '_', strtolower($connection)).'-'.now()->format('Ymd-His');
        $file = $dir.'/'.$name.($driver === 'sqlite' ? '.sqlite.gz' : '.sql.gz');
        if (File::exists($file)) {
            throw new RuntimeException('A backup with this name already exists; wait a second and run it again.');
        }

        try {
            $driver === 'sqlite' ? $this->copySqlite($config, $file) : $this->dumpMysql($config, $file);
        } catch (\Throwable $e) {
            File::delete($file);
            throw $e;
        }
        @chmod($file, 0600);
        $sha = hash_file('sha256', $file);
        File::put($file.'.sha256', $sha.'  '.basename($file)."\n");
        $entry = ['file' => basename($file), 'sha256' => $sha, 'bytes' => filesize($file), 'connection' => $connection, 'driver' => $driver, 'at' => now()->toIso8601String()];
        File::append($dir.'/manifest.jsonl', json_encode($entry, JSON_UNESCAPED_SLASHES)."\n");

        return ['file' => $file, 'sha256' => $sha, 'bytes' => (int) $entry['bytes']];
    }

    /** True when the file's SHA-256 matches its .sha256 file and the gzip stream is whole. */
    public function verify(string $file): bool
    {
        if (! File::exists($file) || ! File::exists($file.'.sha256')) {
            return false;
        }
        $expected = strtok((string) File::get($file.'.sha256'), " \n");
        if (! hash_equals((string) $expected, hash_file('sha256', $file))) {
            return false;
        }
        $gz = gzopen($file, 'rb');
        if ($gz === false) {
            return false;
        }
        while (! gzeof($gz)) {
            if (gzread($gz, 1 << 20) === false) {
                gzclose($gz);

                return false;
            }
        }

        return gzclose($gz);
    }

    /** Deletes this command's own dumps older than the given days (never anything else in the folder). */
    public function prune(int $days): int
    {
        if ($days < 1 || ! File::isDirectory($dir = $this->directory())) {
            return 0;
        }
        $cut = now()->subDays($days)->getTimestamp();
        $deleted = 0;
        foreach (File::files($dir) as $file) {
            if (preg_match(self::PATTERN, $file->getFilename()) && $file->getMTime() < $cut) {
                File::delete([$file->getPathname(), $file->getPathname().'.sha256']);
                $deleted++;
            }
        }

        return $deleted;
    }

    /** @return list<array{file: string, bytes: int, at: Carbon}> newest first */
    public function list(): array
    {
        if (! File::isDirectory($dir = $this->directory())) {
            return [];
        }

        return collect(File::files($dir))->filter(fn ($f) => preg_match(self::PATTERN, $f->getFilename()))
            ->sortByDesc(fn ($f) => $f->getMTime())
            ->map(fn ($f) => ['file' => $f->getPathname(), 'bytes' => $f->getSize(), 'at' => Carbon::createFromTimestamp($f->getMTime())])
            ->values()->all();
    }

    /** The dump folder (`humiq.backup.path`; storage/app/backups by default). Never the file-system root. */
    public function directory(): string
    {
        $dir = rtrim(trim((string) config('humiq.backup.path')), '/');
        if ($dir === '') {
            throw new RuntimeException('No backup folder is set (HUMIQ_BACKUP_PATH).');
        }

        return $dir;
    }

    private function copySqlite(array $config, string $file): void
    {
        $source = (string) ($config['database'] ?? '');
        if ($source === '' || $source === ':memory:' || ! File::exists($source)) {
            throw new RuntimeException('This SQLite connection has no database file to back up.');
        }
        $in = fopen($source, 'rb');
        $out = gzopen($file, 'wb6');
        stream_copy_to_stream($in, $out);
        fclose($in);
        gzclose($out);
    }

    private function dumpMysql(array $config, string $file): void
    {
        $binary = (string) (config('humiq.backup.mysqldump') ?: 'mysqldump');
        $defaults = tempnam(sys_get_temp_dir(), 'humiq-dump-');
        chmod($defaults, 0600);
        $quote = fn ($v) => '"'.addcslashes((string) $v, '\\"').'"';
        $lines = ['[client]', 'user='.$quote($config['username'] ?? ''), 'password='.$quote($config['password'] ?? '')];
        if (filled($config['unix_socket'] ?? null)) {
            $lines[] = 'socket='.$quote($config['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($config['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($config['port'] ?? 3306);
        }
        File::put($defaults, implode("\n", $lines)."\n");

        $gz = gzopen($file, 'wb6');
        $errors = '';
        try {
            $args = [$binary, '--defaults-extra-file='.$defaults, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', '--default-character-set=utf8mb4'];
            // MySQL's client adds GTID statements a restore into another server refuses; MariaDB's has no such option.
            if (str_contains((new Process([$binary, '--help']))->mustRun()->getOutput(), 'set-gtid-purged')) {
                $args[] = '--set-gtid-purged=OFF';
            }
            $args[] = (string) $config['database'];
            $process = new Process($args, null, null, null, (float) config('humiq.backup.timeout', 3600));
            $process->run(function (string $type, string $buffer) use ($gz, &$errors) {
                $type === Process::OUT ? gzwrite($gz, $buffer) : $errors .= $buffer;
            });
        } finally {
            gzclose($gz);
            File::delete($defaults);
        }
        if (! $process->isSuccessful()) {
            // The client's message names the server and the problem, never the password.
            throw new RuntimeException('The database dump failed: '.trim(mb_substr($errors, 0, 500)));
        }
    }
}
