<?php

namespace App\Support\Observability;

use App\Domain\Identity\Models\User;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * Operability: provider-agnostic error tracking. The exception handler hands every reported exception (web, queue,
 * console) to report(); one row per fingerprint in platform_errors keeps the count, first and last seen, environment,
 * tenant, route / job / command and a redacted sample (ErrorFingerprint). Platform operators read it on Platform → Errors
 * and are alerted by humiq:errors:alert.
 *
 * It never throws and never stops the default logging:
 * - re-entry is refused (an error raised while recording is not recorded);
 * - a failed write pauses recording in this process for a minute (and a lost database connection is not written at all);
 * - writes are bounded: one per fingerprint per HUMIQ_ERROR_WRITE_THROTTLE_SECONDS in a process; repeats in between are
 *   counted in memory (at most 50 fingerprints) and written with the next write, after the response
 *   (terminating), or between a worker's jobs;
 * - inside an open database transaction nothing is written: the row would be lost with a rollback and its lock held
 *   until the commit; it is written once the work is over.
 */
final class ErrorTracker
{
    private const MAX_PENDING = 50;

    private const PAUSE_SECONDS = 60;

    /** @var array<string, array<string, mixed>> fingerprint => entry waiting to be written */
    private static array $pending = [];

    /** @var array<string, int> fingerprint => when this process last wrote it */
    private static array $written = [];

    private static int $pausedUntil = 0;

    private static bool $busy = false;

    /** @var array{name: string, queue: ?string, tenant: ?int}|null the worker job being processed */
    private static ?array $job = null;

    private static ?string $command = null;

    /** @var WeakMap<object, true>|null applications whose terminating flush is registered */
    private static ?WeakMap $terminating = null;

    /** Exception handler callback (bootstrap/app.php). */
    public static function report(Throwable $e): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            if (! (bool) config('humiq.errors.enabled', true) || time() < self::$pausedUntil) {
                return;
            }
            if (self::lostConnection($e)) {
                self::pause(null);

                return;
            }
            self::capture($e);
        } catch (Throwable $failure) {
            self::pause($failure);
        } finally {
            self::$busy = false;
        }
    }

    /** Writes what is waiting; $force ignores the per-fingerprint throttle (end of request, command or worker). */
    public static function flush(bool $force = false): void
    {
        if (self::$pending === [] || time() < self::$pausedUntil) {
            return;
        }
        $wasBusy = self::$busy;
        self::$busy = true;
        try {
            $throttle = max(0, (int) config('humiq.errors.write_throttle_seconds', 10));
            foreach (self::$pending as $fingerprint => $entry) {
                if (! $force && isset(self::$written[$fingerprint]) && time() - self::$written[$fingerprint] < $throttle) {
                    continue;
                }
                self::write($entry);
                self::$written[$fingerprint] = time();
                unset(self::$pending[$fingerprint]);
            }
            if (count(self::$written) > 500) {
                self::$written = array_slice(self::$written, -200, null, true);
            }
        } catch (Throwable $failure) {
            self::pause($failure);
        } finally {
            self::$busy = $wasBusy;
        }
    }

    /**
     * Worker and command events (AppServiceProvider): the job or command an error belongs to; between a worker's jobs,
     * what is waiting is written.
     */
    public static function observe(object $event): void
    {
        try {
            // A sync job runs inside its caller (a web request, a command): its errors belong to that caller.
            if ($event instanceof JobProcessing && $event->connectionName !== 'sync') {
                self::$job = ['name' => (string) $event->job->resolveName(), 'queue' => $event->job->getQueue(), 'tenant' => QueuePayload::tenantId((array) $event->job->payload())];
            } elseif ($event instanceof JobProcessed && $event->connectionName !== 'sync') {
                self::$job = null;
            } elseif ($event instanceof Looping) {
                self::$job = null;
                self::flush();
            } elseif ($event instanceof CommandStarting) {
                self::$command ??= $event->command;
            } elseif ($event instanceof CommandFinished && self::$command === $event->command) {
                self::$command = null;
            }
        } catch (Throwable) {
            // Observing must never disturb a worker or a command.
        }
    }

    /** Test helper: forget this process's state. */
    public static function reset(): void
    {
        self::$pending = self::$written = [];
        self::$pausedUntil = 0;
        self::$busy = false;
        self::$job = self::$command = null;
        self::$terminating = null;
    }

    /** Fingerprints counted but not written yet (tests). */
    public static function pendingCount(): int
    {
        return count(self::$pending);
    }

    private static function capture(Throwable $e): void
    {
        $described = ErrorFingerprint::describe($e);
        $context = self::context();
        $fingerprint = $described['fingerprint'];
        $now = CarbonImmutable::now();

        if (isset(self::$pending[$fingerprint])) {
            self::$pending[$fingerprint]['count']++;
        } elseif (count(self::$pending) >= self::MAX_PENDING) {
            return; // bounded: a storm of distinct errors is not held in memory
        } else {
            self::$pending[$fingerprint] = ['count' => 1, 'first_seen_at' => $now] + $described;
        }
        self::$pending[$fingerprint] = [
            'last_seen_at' => $now,
            'tenant' => $context['tenant'],
            'source' => $context['source'],
            'context' => $context['context'],
            'sample' => $context['sample'] + ['trace' => $described['trace'], 'previous' => $described['previous']],
        ] + self::$pending[$fingerprint];

        self::registerTerminatingFlush();
        if (DB::transactionLevel() === 0) {
            self::flush();
        }
    }

    /** @param  array<string, mixed>  $entry */
    private static function write(array $entry): void
    {
        /** @var CarbonImmutable $now */
        $now = $entry['last_seen_at'];
        $count = max(1, (int) $entry['count']);
        $at = fn (CarbonImmutable $time) => $time->format('Y-m-d H:i:s');
        $windowStart = $at($now->subMinutes(max(1, (int) config('humiq.errors.spike_window_minutes', 10))));
        $cooldown = $at($now->subMinutes(max(1, (int) config('humiq.errors.alert_cooldown_minutes', 60))));
        $threshold = max(2, (int) config('humiq.errors.spike_threshold', 50));
        $labels = [
            'environment' => Str::limit((string) app()->environment(), 32, ''),
            'last_tenant_id' => $entry['tenant'],
            'last_source' => $entry['source'],
            'last_context' => $entry['context'] === null ? null : Str::limit((string) $entry['context'], 255, ''),
            'sample' => json_encode($entry['sample'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'last_seen_at' => $at($now),
            'updated_at' => $at($now),
        ];

        // One statement. The values are integers and formatted times computed here, never input. Column order matters on
        // MySQL (assignments read the columns already assigned): the alert reads the status and window before they change.
        $fresh = "(window_started_at IS NULL OR window_started_at < '{$windowStart}')";
        $windowCount = "CASE WHEN {$fresh} THEN {$count} ELSE window_count + {$count} END";
        $update = fn () => DB::table('platform_errors')->where('fingerprint', $entry['fingerprint'])->update([
            'alert_pending' => DB::raw("CASE WHEN status = 'resolved' THEN 'regressed' WHEN alert_pending IS NOT NULL THEN alert_pending"
                ." WHEN (alerted_at IS NULL OR alerted_at < '{$cooldown}') AND {$windowCount} >= {$threshold} THEN 'spike' ELSE NULL END"),
            'resolved_at' => null,
            'resolved_by' => null,
            'status' => 'open',
            'window_count' => DB::raw($windowCount),
            'window_started_at' => DB::raw("CASE WHEN {$fresh} THEN '{$at($now)}' ELSE window_started_at END"),
            'occurrences' => DB::raw("occurrences + {$count}"),
        ] + $labels);

        if ($update() > 0) {
            return;
        }
        try {
            DB::table('platform_errors')->insert([
                'fingerprint' => $entry['fingerprint'],
                'exception_class' => Str::limit($entry['class'], 255, ''),
                'message' => $entry['message'],
                'file' => $entry['file'],
                'line' => $entry['line'],
                'status' => 'open',
                'occurrences' => $count,
                'first_seen_at' => $at($entry['first_seen_at']),
                'window_started_at' => $at($now),
                'window_count' => $count,
                'alert_pending' => 'new',
                'created_at' => $at($now),
            ] + $labels);
        } catch (UniqueConstraintViolationException) {
            $update(); // another process recorded it first
        }
    }

    /** @return array{source: string, context: ?string, tenant: ?int, sample: array<string, mixed>} */
    private static function context(): array
    {
        $tenant = rescue(fn () => app(TenantContext::class)->id(), null, false);
        $sample = ['environment' => (string) app()->environment(), 'request_id' => Context::get('request_id')];

        if (self::$job !== null) {
            return ['source' => 'queue', 'context' => self::$job['name'], 'tenant' => self::$job['tenant'] ?? $tenant,
                'sample' => $sample + ['job' => self::$job['name'], 'queue' => self::$job['queue']]];
        }
        $request = app()->bound('request') ? request() : null;
        $route = $request?->route();
        if ($route !== null || ! app()->runningInConsole()) {
            $name = $route?->getName() ?? ($route !== null ? $route->uri() : null);
            // The path without its query string, with ids and other data normalised away.
            $path = $request !== null ? ErrorFingerprint::redact('/'.ltrim($request->path(), '/')) : null;
            // Who, as a kind only (never an id): a user already resolved by the request, without a lookup of its own.
            $user = rescue(function () {
                $guard = auth()->guard();

                return ! $guard->hasUser() ? 'guest' : ($guard->user() instanceof User && $guard->user()->isPlatformAdmin() ? 'operator' : 'user');
            }, 'unknown', false);

            return ['source' => 'web', 'context' => $name ?? $path, 'tenant' => $tenant,
                'sample' => $sample + ['method' => $request?->method(), 'route' => $name, 'path' => $path, 'user' => $user]];
        }
        $command = self::$command ?? self::commandFromArgv();

        return ['source' => 'console', 'context' => $command, 'tenant' => $tenant, 'sample' => $sample + ['command' => $command]];
    }

    private static function commandFromArgv(): ?string
    {
        foreach (array_slice((array) ($_SERVER['argv'] ?? []), 1) as $arg) {
            if (is_string($arg) && $arg !== '' && ! str_starts_with($arg, '-')) {
                return Str::limit($arg, 100, '');
            }
        }

        return null;
    }

    private static function registerTerminatingFlush(): void
    {
        $app = app();
        self::$terminating ??= new WeakMap;
        if (! isset(self::$terminating[$app])) {
            self::$terminating[$app] = true;
            $app->terminating(fn () => self::flush(true));
        }
    }

    private static function lostConnection(Throwable $e): bool
    {
        $detector = new LostConnectionDetector;
        for ($current = $e, $depth = 0; $current !== null && $depth < 3; $current = $current->getPrevious(), $depth++) {
            if ($detector->causedByLostConnection($current)) {
                return true;
            }
        }

        return false;
    }

    private static function pause(?Throwable $failure): void
    {
        self::$pausedUntil = time() + self::PAUSE_SECONDS;
        self::$pending = [];
        try {
            Log::warning('Error tracking paused for a minute', ['reason' => $failure === null ? 'database connection lost' : $failure::class]);
        } catch (Throwable) {
            // Nothing else to do.
        }
    }
}
