<?php

namespace App\Support\Database;

use App\Support\Tenancy\TenantContext;

/**
 * 2026-11-30 (employee import speed): settings read once per bulk run instead of once per row.
 *
 * Hiring one person reads the same configuration many times: the notification rules for each lifecycle event, the
 * active webhooks, the policy assignment rules, the workflows listening for a trigger, the importing person's roles.
 * In a run of thousands of rows those reads repeat thousands of times with the same answer. Inside RunMemo::during()
 * each is read once and reused until the run ends; outside it (every screen, every other job) nothing is remembered and
 * every call reads the database as before.
 *
 * Only configuration the run itself never changes belongs here. Keys are per tenant, and everything is forgotten when
 * the outermost run ends, so a queue worker never carries a value into its next job.
 */
final class RunMemo
{
    private static int $depth = 0;

    /** @var array<string, mixed> */
    private static array $values = [];

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function during(callable $callback): mixed
    {
        self::$depth++;
        try {
            return $callback();
        } finally {
            if (--self::$depth === 0) {
                self::$values = [];
            }
        }
    }

    public static function active(): bool
    {
        return self::$depth > 0;
    }

    /**
     * The remembered value for the key in the current tenant, read once per run; outside a run, read every time.
     *
     * @template T
     *
     * @param  callable(): T  $resolve
     * @return T
     */
    public static function remember(string $key, callable $resolve): mixed
    {
        if (self::$depth === 0) {
            return $resolve();
        }
        $key = (app(TenantContext::class)->id() ?? 'platform').':'.$key;
        if (! array_key_exists($key, self::$values)) {
            self::$values[$key] = $resolve();
        }

        return self::$values[$key];
    }
}
