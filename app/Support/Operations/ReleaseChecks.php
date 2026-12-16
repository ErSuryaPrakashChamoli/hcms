<?php

namespace App\Support\Operations;

use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Support\Mail\MailFailures;
use App\Support\Observability\HealthChecks;
use App\Support\Observability\PlatformReadiness;
use App\Support\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Closure (runbook review): every prerequisite of the deployment runbook (docs/go-live/HUMIQ_DEPLOYMENT_RUNBOOK.md) as a
 * check an operator runs on the server: `humiq:release:check --stage=before` ahead of maintenance mode,
 * `--stage=after` once deploy.sh is done. humiq:config:validate and humiq:readiness keep their own checks; this adds
 * what the runbook asked people to look at by hand. Reads only, apart from the opt-in test e-mail (--mail-to).
 */
final class ReleaseChecks
{
    public const PASS = 'pass';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    public const INFO = 'info';

    /** @var list<array{area: string, check: string, status: string, detail: string}> */
    private array $checks = [];

    public function __construct(private readonly HealthChecks $health, private readonly DatabaseBackups $backups, private readonly TenantContext $tenants) {}

    /** @return list<array{area: string, check: string, status: string, detail: string}> */
    public function run(string $stage = 'before', ?string $mailTo = null, ?string $snapshot = null): array
    {
        $this->checks = [];
        $production = app()->environment('production');
        $must = fn (bool $ok) => $ok ? self::PASS : ($production ? self::FAIL : self::WARN);

        $this->php($must);
        $this->database($stage, $must);
        $this->backup($stage, $snapshot, $must);
        $this->audit($stage, $must, $production);
        $this->runtime($stage, $must);
        $this->mail($mailTo, $must);
        $this->day1();

        return $this->checks;
    }

    private function add(string $area, string $check, string $status, string $detail = ''): void
    {
        $this->checks[] = compact('area', 'check', 'status', 'detail');
    }

    private function php(callable $must): void
    {
        $this->add('server', 'PHP 8.3 or later', version_compare(PHP_VERSION, '8.3.0', '>=') ? self::PASS : self::FAIL, PHP_VERSION);
        $required = ['pdo_mysql' => 'database', 'zlib' => 'backups (gzip)', 'pcntl' => 'queue workers (stop on time, restart)', 'mbstring' => 'text', 'intl' => 'formatting', 'openssl' => 'encryption'];
        $missing = array_keys(array_filter($required, fn (string $why, string $extension) => ! extension_loaded($extension), ARRAY_FILTER_USE_BOTH));
        $this->add('server', 'PHP extensions the release needs', $missing === [] ? self::PASS : $must(false), $missing === [] ? implode(', ', array_keys($required)) : 'missing: '.implode(', ', $missing));
        // deploy.sh builds the front end on the server (npm ci, npm run build).
        try {
            $node = trim((new Process(['node', '--version']))->setTimeout(15)->mustRun()->getOutput());
            $this->add('server', 'Node 20 or later (deploy.sh builds the assets)', version_compare(ltrim($node, 'v'), '20.0.0', '>=') ? self::PASS : self::FAIL, $node);
        } catch (Throwable) {
            $this->add('server', 'Node 20 or later (deploy.sh builds the assets)', self::FAIL, 'node is not installed for this account');
        }
    }

    private function database(string $stage, callable $must): void
    {
        $driver = (string) DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->add('database', 'MySQL 8.0+ or MariaDB 10.11+', $must(false), "driver {$driver}");
        } else {
            try {
                $version = (string) DB::selectOne('select version() as v')->v;
                $maria = stripos($version, 'mariadb') !== false;
                $number = preg_match('/^\d+\.\d+(\.\d+)?/', $version, $m) ? $m[0] : '0';
                $ok = $maria ? version_compare($number, '10.11', '>=') : version_compare($number, '8.0', '>=');
                $this->add('database', 'MySQL 8.0+ or MariaDB 10.11+', $ok ? self::PASS : self::FAIL, $version);
                $isolation = (string) (DB::selectOne($maria && version_compare($number, '11.1', '<') ? 'select @@tx_isolation as i' : 'select @@transaction_isolation as i')->i ?? '');
                $this->add('database', 'Isolation level REPEATABLE READ', str_replace('_', '-', strtoupper($isolation)) === 'REPEATABLE-READ' ? self::PASS : self::WARN, $isolation);
                $engine = (string) (DB::selectOne('select @@default_storage_engine as e')->e ?? '');
                $this->add('database', 'Default engine InnoDB', strcasecmp($engine, 'InnoDB') === 0 ? self::PASS : self::FAIL, $engine);
            } catch (Throwable $e) {
                $this->add('database', 'MySQL 8.0+ or MariaDB 10.11+', self::FAIL, 'cannot read the server version: '.class_basename($e));
            }
        }
        $pending = $this->pendingMigrations();
        if ($pending === null) {
            $this->add('database', 'Migrations', self::FAIL, 'cannot read the migrations table');
        } elseif ($stage === 'after') {
            $this->add('database', 'Every migration ran', $pending === [] ? self::PASS : self::FAIL, $pending === [] ? 'none pending' : count($pending).' pending: '.implode(', ', array_slice($pending, 0, 5)));
        } else {
            $this->add('database', 'Migrations this release will run', self::INFO, count($pending).($pending === [] ? '' : ': '.implode(', ', array_slice($pending, 0, 3)).(count($pending) > 3 ? ' …' : '')));
        }
    }

    /** @return list<string>|null the names of migrations not yet run (null = unreadable) */
    private function pendingMigrations(): ?array
    {
        try {
            $migrator = app('migrator');
            assert($migrator instanceof Migrator);
            if (! $migrator->repositoryExists()) {
                return null;
            }
            $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));
            $ran = $migrator->getRepository()->getRan();

            return array_values(array_diff(array_keys($files), $ran));
        } catch (Throwable) {
            return null;
        }
    }

    private function backup(string $stage, ?string $snapshot, callable $must): void
    {
        $driver = (string) DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $binary = (string) (config('humiq.backup.mysqldump') ?: 'mysqldump');
            try {
                $version = trim((new Process([$binary, '--version']))->setTimeout(15)->mustRun()->getOutput());
                $this->add('backup', 'Dump tool runs', self::PASS, $version);
            } catch (Throwable) {
                $this->add('backup', 'Dump tool runs', $must(false), "{$binary} is missing or does not run (HUMIQ_BACKUP_MYSQLDUMP)");
            }
        }
        try {
            $folder = $this->backups->directory();
            $this->add('backup', 'Backup folder is writable', is_dir($folder) && is_writable($folder) ? self::PASS : $must(false), $folder);
        } catch (Throwable $e) {
            $this->add('backup', 'Backup folder is writable', $must(false), $e->getMessage());
        }
        $latest = rescue(fn () => $this->backups->list(), [], false)[0] ?? null;
        $age = $latest === null ? null : $latest['at']->diffInHours(now());
        $fresh = $latest !== null && $age <= 12 && $this->backups->verify((string) $latest['file']);
        $detail = $latest === null ? 'no backup in the backup folder' : basename((string) $latest['file']).', '.(int) $age.' h old'.($fresh ? ', checksum verified' : ', checksum not verified');
        if (filled($snapshot)) {
            $this->add('backup', 'Backup taken for this release', self::PASS, "provider snapshot recorded: {$snapshot}");
        } elseif ($stage === 'before') {
            $this->add('backup', 'Backup taken for this release (12 h, verified)', $fresh ? self::PASS : self::FAIL, $detail.($fresh ? '' : '. Run humiq:backup, or record a provider snapshot with --snapshot='));
        } else {
            $this->add('backup', 'Latest backup', $latest === null ? self::WARN : self::INFO, $detail);
        }
    }

    private function audit(string $stage, callable $must, bool $production): void
    {
        $key = (string) config('humiq.audit.chain_key', '');
        $keyed = (bool) config('humiq.audit.keyed_chain', true);
        $this->add('audit', 'Audit chain key of its own (HUMIQ_AUDIT_CHAIN_KEY)', $keyed && strlen($key) >= 32 ? self::PASS : $must(false),
            ! $keyed ? 'keyed chain is off' : ($key === '' ? 'not set: events are keyed with a key derived from APP_KEY' : (strlen($key) < 32 ? 'shorter than 32 characters' : 'set')));

        $disk = (string) config('humiq.audit.anchor_disk', 'local');
        $config = config("filesystems.disks.{$disk}");
        $shared = in_array($disk, ['local', 'public', (string) config('humiq.documents.disk', 'local'), (string) config('filesystems.default', 'local')], true);
        // A local anchor folder inside the application's own storage is as writable as the database's server.
        $inside = is_array($config) && ($config['driver'] ?? null) === 'local' && str_starts_with(rtrim((string) realpath((string) ($config['root'] ?? '')) ?: (string) ($config['root'] ?? ''), '/').'/', rtrim(storage_path(), '/').'/');
        $this->add('audit', 'Audit anchors on a disk of their own (HUMIQ_AUDIT_ANCHOR_DISK)', is_array($config) && ! $shared && ! $inside ? self::PASS : (is_array($config) ? $must(false) : self::FAIL),
            match (true) {
                ! is_array($config) => "disk {$disk} is not configured",
                $shared => "disk {$disk} is the application's own disk: whoever can change the database may rewrite it",
                $inside => "disk {$disk} keeps its folder inside storage/: set HUMIQ_AUDIT_ANCHOR_ROOT to another volume or host",
                default => "{$disk} ({$config['driver']})",
            });

        $files = is_array($config) ? rescue(fn () => Storage::disk($disk)->files((string) config('humiq.audit.anchor_path', 'audit-anchors')), [], false) : [];
        $newest = collect($files)->map(fn (string $f) => rescue(fn () => Storage::disk($disk)->lastModified($f), 0, false))->max();
        $recent = $newest !== null && $newest > 0 && now()->getTimestamp() - (int) $newest <= 26 * 3600;
        $this->add('audit', 'Audit anchors written in the last day', $recent ? self::PASS : ($stage === 'after' && $production ? self::WARN : self::INFO),
            $newest ? 'newest '.Carbon::createFromTimestamp((int) $newest)->diffForHumans() : 'none yet: humiq:audit:anchor (scheduled daily)');
    }

    private function runtime(string $stage, callable $must): void
    {
        $health = $this->health->run()['checks'];
        foreach (['scheduler' => 'Scheduler heartbeat (cron runs schedule:run every minute)', 'queue_worker' => 'Queue worker heartbeat (supervised queue:work)'] as $name => $label) {
            $ok = ($health[$name]['status'] ?? null) === 'ok';
            $this->add('runtime', $label, $ok ? self::PASS : ($stage === 'after' ? $must(false) : self::WARN), json_encode($health[$name]['detail'] ?? null) ?: '');
        }
        $failed = $this->tenants->bypass(fn () => NotificationDelivery::query()->where('status', 'failed')->where('created_at', '>=', now()->subDay())->count());
        $stuck = $this->tenants->bypass(fn () => NotificationDelivery::query()->where('status', 'queued')->where('created_at', '<', now()->subHour())->count());
        $this->add('runtime', 'Notification deliveries failed in the last day', $failed === 0 ? self::PASS : self::WARN, (string) $failed);
        $this->add('runtime', 'Notification deliveries queued for over an hour', $stuck === 0 ? self::PASS : self::WARN, (string) $stuck);
        // Outbound webhooks (the RMS receiver among them) that gave up in the last day.
        $dead = $this->tenants->bypass(fn () => WebhookDelivery::query()->whereIn('status', WebhookDelivery::FAILED)->where('updated_at', '>=', now()->subDay())->count());
        $this->add('runtime', 'Webhook deliveries given up in the last day', $dead === 0 ? self::PASS : self::WARN, (string) $dead);
    }

    private function mail(?string $to, callable $must): void
    {
        $mailer = (string) config('mail.default');
        $this->add('mail', 'Mail transport', in_array($mailer, ['log', 'array'], true) ? $must(false) : self::PASS, $mailer.($mailer === 'smtp' ? ' '.config('mail.mailers.smtp.host').':'.config('mail.mailers.smtp.port') : ''));
        if (blank($to)) {
            $this->add('mail', 'Test e-mail delivered to the mail server', self::INFO, 'not sent: pass --mail-to=<an operations mailbox>');

            return;
        }
        // Acceptance closure (ops rehearsal): a reserved address (.example, .test, .local …) is taken off every message on
        // production (SuppressUndeliverableMail), so the test would prove nothing while reading as a pass.
        if (PlatformReadiness::isReservedEmail((string) $to)) {
            $this->add('mail', 'Test e-mail delivered to the mail server', self::FAIL, "not sent: {$to} is a reserved address that is never mailed; pass a real operations mailbox");

            return;
        }
        try {
            $sent = app(MailFailures::class)->handled(fn () => Mail::raw('HumIQ release check: the mail server accepted this message at '.now()->toDateTimeString().'.', function ($message) use ($to) {
                $message->to((string) $to)->subject('HumIQ release check');
            }));
            // No sent message = a listener stopped it or the transport did not hand it over: never a pass.
            if ($sent === null) {
                $this->add('mail', 'Test e-mail delivered to the mail server', self::FAIL, "not sent to {$to}: the message was stopped before the mail server");

                return;
            }
            $this->add('mail', 'Test e-mail delivered to the mail server', self::PASS, "accepted for {$to}; confirm it arrived");
        } catch (Throwable $e) {
            $this->add('mail', 'Test e-mail delivered to the mail server', self::FAIL, class_basename($e).': '.mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** What changes for people on day one (runbook 2.3), as numbers to announce. */
    private function day1(): void
    {
        $leavers = rescue(fn () => $this->tenants->bypass(fn () => ExitCase::query()->withoutGlobalScopes()->whereIn('status', ExitCase::OPEN)->whereNull('access_ended_at')
            ->whereDate('last_working_day', '<', today())->count()), null, false);
        $this->add('day one', 'Leavers who lose sign-in at the next 04:00 run', self::INFO, $leavers === null ? 'unreadable' : (string) $leavers);
    }
}
