<?php

namespace App\Support\Observability;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Proof that a queue worker is running: every worker process notes, at most every 30 seconds, that it is looping or
 * taking a job (AppServiceProvider listens to the worker's Looping and JobProcessing events). Screens that wait on a
 * background job (master upload checks) read it to say plainly whether a worker is there at all, rather than spinning.
 * A worker busy with one long job does not loop, so an old beat means "stopped, or busy with a long task".
 */
final class QueueHeartbeat
{
    public const KEY = 'humiq:queue:heartbeat';

    /** Seconds after which a worker that has not reported is taken as not running. */
    public const FRESH_SECONDS = 180;

    private static int $last = 0;

    public static function beat(): void
    {
        $now = now()->getTimestamp();
        if (abs($now - self::$last) < 30) {
            return;
        }
        self::$last = $now;
        try {
            Cache::put(self::KEY, $now, 3600);
        } catch (Throwable) {
            // A cache outage must never stop a worker from taking jobs.
        }
    }

    /** Seconds since a worker last reported, or null when none has in the last hour. */
    public static function age(): ?int
    {
        try {
            $beat = Cache::get(self::KEY);
        } catch (Throwable) {
            return null;
        }

        return $beat === null ? null : max(0, now()->getTimestamp() - (int) $beat);
    }

    /** Whether a worker reported recently. */
    public static function alive(): bool
    {
        $age = self::age();

        return $age !== null && $age <= self::FRESH_SECONDS;
    }

    /** Whether jobs run inside the request that dispatches them (no worker needed). */
    public static function inline(): bool
    {
        return config('queue.default') === 'sync';
    }

    /** Test helper: forget this process's throttle. */
    public static function reset(): void
    {
        self::$last = 0;
    }
}
