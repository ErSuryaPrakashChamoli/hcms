<?php

namespace App\Domain\Onboarding\Support;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * Onboarding IT access: the systems an organisation sets up for joiners (onboarding.it_access.systems: one per line or
 * comma-separated) and the role that does it when an IT access item names no owner (onboarding.it_access.role, a role
 * slug). A task keeps one row per system — {system, given_by, given_at} — and nothing else: HumIQ never holds a
 * password, user name or any other credential for these systems.
 */
final class ItAccess
{
    public const TYPE = 'it_access';

    /** Longest system name kept. */
    private const NAME_MAX = 80;

    /** @return list<string> the configured systems, in order, each once */
    public static function catalogue(): array
    {
        $value = app(SettingsRepository::class)->get('onboarding.it_access.systems', '');

        return self::clean(is_array($value) ? $value : preg_split('/[\r\n,]+/', (string) $value));
    }

    /**
     * @param  iterable<mixed>  $names
     * @return list<string>
     */
    public static function clean(iterable $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $name = mb_substr(trim(strip_tags((string) $name)), 0, self::NAME_MAX);
            if ($name !== '' && ! in_array(mb_strtolower($name), array_map('mb_strtolower', $out), true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * Checkbox options: the configured systems, then any the item already lists that are no longer configured.
     *
     * @param  list<string>  $also
     * @return array<string, string>
     */
    public static function options(array $also = []): array
    {
        $names = self::clean([...self::catalogue(), ...$also]);

        return array_combine($names, $names);
    }

    /** The IT role an IT access item goes to when it names no role or user, or null when that role does not exist. */
    public static function role(): ?Role
    {
        $slug = (string) app(SettingsRepository::class)->get('onboarding.it_access.role', 'asset-admin');

        return $slug === '' ? null : Role::query()->where('slug', $slug)->first();
    }

    /**
     * The task's rows for these systems, none given yet.
     *
     * @param  list<string>  $systems
     * @return list<array{system: string, given_by: null, given_at: null}>
     */
    public static function rows(array $systems): array
    {
        return array_map(fn (string $system) => ['system' => $system, 'given_by' => null, 'given_at' => null], self::clean($systems));
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $rows
     * @return list<string> systems not given yet
     */
    public static function pending(?array $rows): array
    {
        return array_values(array_map(fn (array $r) => (string) $r['system'], array_filter((array) $rows, fn ($r) => is_array($r) && empty($r['given_at']))));
    }

    /** "E-mail: given by A. Rao, 21 Sep 2026 · VPN: waiting" — each system's state, for a tooltip. */
    public static function summary(?array $rows): ?string
    {
        $rows = array_values(array_filter((array) $rows, 'is_array'));
        if ($rows === []) {
            return null;
        }
        $names = User::query()->whereIn('id', array_filter(array_column($rows, 'given_by')))->pluck('name', 'id');

        return implode(' · ', array_map(fn (array $r) => $r['system'].': '.(empty($r['given_at']) ? 'waiting'
            : 'given'.(isset($names[$r['given_by']]) ? ' by '.$names[$r['given_by']] : '').', '.Carbon::parse($r['given_at'])->format('d M Y')), $rows));
    }

    /** "2 of 4 systems" for lists. */
    public static function progress(?array $rows): ?string
    {
        $rows = array_values(array_filter((array) $rows, 'is_array'));
        if ($rows === []) {
            return null;
        }
        $given = count(array_filter($rows, fn (array $r) => ! empty($r['given_at'])));

        return "{$given} of ".count($rows).' systems';
    }
}
