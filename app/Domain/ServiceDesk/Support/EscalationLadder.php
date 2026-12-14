<?php

namespace App\Domain\ServiceDesk\Support;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\PermissionRegistry;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * HCM programme K (2026-12-14): escalation levels, shared by grievance categories and SLA policies.
 *
 * Each level follows one overdue time — the first response or the resolution — and fires once, a number of hours after
 * that time has passed, to the people it names:
 * - the case handler and / or the handler's line manager;
 * - named users;
 * - everyone holding one of the named roles;
 * - everyone holding a permission.
 *
 * A level fires only when it is higher than the level already reached, so a case is never told the same thing twice.
 * Levels for the same overdue time come in order (each later than the one before). No levels = the caller's own
 * behaviour from before (a daily reminder for grievances, the role / repeat / maximum for SLA policies).
 *
 * @phpstan-type Level array{trigger: string, after_hours: int, notify: list<string>, user_ids: list<int>, role_ids: list<int>, permission: ?string, channels: list<string>}
 */
final class EscalationLadder
{
    public const MAX_LEVELS = 5;

    public const MAX_HOURS = 8760;

    public const TRIGGERS = ['first_response' => 'First response overdue', 'resolution' => 'Resolution overdue'];

    public const NOTIFY = ['assignee' => 'Case handler', 'assignee_manager' => "Handler's manager"];

    /**
     * Checks and tidies the levels as entered; null when there are none. Users and roles must belong to the bound tenant.
     *
     * @return list<Level>|null
     */
    public static function normalise(mixed $levels): ?array
    {
        $levels = array_values(array_filter((array) ($levels ?? []), fn ($level) => is_array($level)));
        if ($levels === []) {
            return null;
        }
        if (count($levels) > self::MAX_LEVELS) {
            throw new RuntimeException('At most '.self::MAX_LEVELS.' escalation levels.');
        }
        $channels = array_keys((array) config('humiq.notifications.channels', []));
        $normalised = [];
        $latest = [];
        foreach ($levels as $index => $level) {
            $n = $index + 1;
            $trigger = (string) ($level['trigger'] ?? '');
            if (! array_key_exists($trigger, self::TRIGGERS)) {
                throw new RuntimeException("Escalation level {$n}: choose first response or resolution.");
            }
            $after = $level['after_hours'] ?? 0;
            $after = $after === null || $after === '' ? 0 : $after;
            if (! is_numeric($after) || (float) $after !== floor((float) $after) || (int) $after < 0 || (int) $after > self::MAX_HOURS) {
                throw new RuntimeException("Escalation level {$n}: hours must be a whole number from 0 to ".self::MAX_HOURS.'.');
            }
            $after = (int) $after;
            if (array_key_exists($trigger, $latest) && $after <= $latest[$trigger]) {
                throw new RuntimeException("Escalation level {$n} must come later than the level before it.");
            }
            $latest[$trigger] = $after;

            $notify = array_values(array_unique(array_map('strval', array_filter((array) ($level['notify'] ?? [])))));
            if (array_diff($notify, array_keys(self::NOTIFY)) !== []) {
                throw new RuntimeException("Escalation level {$n}: unknown recipient.");
            }
            $users = self::ids($level['user_ids'] ?? []);
            $roles = self::ids($level['role_ids'] ?? []);
            if ($users !== [] && User::query()->forCurrentTenant()->whereIn('id', $users)->count() !== count($users)) {
                throw new RuntimeException("Escalation level {$n}: only users of this organisation.");
            }
            if ($roles !== [] && Role::query()->whereIn('id', $roles)->count() !== count($roles)) {
                throw new RuntimeException("Escalation level {$n}: only roles of this organisation.");
            }
            $permission = filled($level['permission'] ?? null) ? (string) $level['permission'] : null;
            if ($permission !== null && ! app(PermissionRegistry::class)->isKnown($permission)) {
                throw new RuntimeException("Escalation level {$n}: unknown permission.");
            }
            if ($notify === [] && $users === [] && $roles === [] && $permission === null) {
                throw new RuntimeException("Escalation level {$n}: choose who is told.");
            }
            $via = array_values(array_unique(array_map('strval', array_filter((array) ($level['channels'] ?? [])))));
            if (array_diff($via, $channels) !== []) {
                throw new RuntimeException("Escalation level {$n}: unknown channel.");
            }

            $normalised[] = ['trigger' => $trigger, 'after_hours' => $after, 'notify' => $notify, 'user_ids' => $users, 'role_ids' => $roles, 'permission' => $permission, 'channels' => $via === [] ? ['in_app'] : $via];
        }

        return $normalised;
    }

    /**
     * The levels due now and above the level already reached, by level number (1-based), lowest first.
     *
     * @param  list<Level>|null  $levels
     * @param  array<string, CarbonInterface|null>  $overdueSince  trigger => when it became overdue (null = it is not)
     * @return array<int, Level>
     */
    public static function due(?array $levels, array $overdueSince, int $reached, CarbonInterface $now): array
    {
        $due = [];
        foreach ($levels ?? [] as $index => $level) {
            $since = $overdueSince[$level['trigger']] ?? null;
            if ($index + 1 > $reached && $since !== null && $since->copy()->addHours($level['after_hours'])->lessThanOrEqualTo($now)) {
                $due[$index + 1] = $level;
            }
        }

        return $due;
    }

    /** One line for lists: "Resolution overdue + 24 h → Case handler, 2 people, 1 role". */
    public static function describe(array $level): string
    {
        $who = array_values(array_filter([
            ...array_map(fn (string $k) => self::NOTIFY[$k] ?? $k, (array) ($level['notify'] ?? [])),
            ($n = count((array) ($level['user_ids'] ?? []))) > 0 ? $n.' '.($n === 1 ? 'person' : 'people') : null,
            ($r = count((array) ($level['role_ids'] ?? []))) > 0 ? $r.' '.($r === 1 ? 'role' : 'roles') : null,
            filled($level['permission'] ?? null) ? 'holders of '.$level['permission'] : null,
        ]));

        return (self::TRIGGERS[$level['trigger'] ?? ''] ?? 'Overdue').((int) ($level['after_hours'] ?? 0) > 0 ? ' + '.(int) $level['after_hours'].' h' : '').' → '.implode(', ', $who);
    }

    /** @return list<int> */
    private static function ids(mixed $ids): array
    {
        return array_values(array_unique(array_map('intval', array_filter((array) $ids, fn ($id) => is_numeric($id) && (int) $id > 0))));
    }
}
