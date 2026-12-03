<?php

namespace App\Domain\Identity\Support;

use App\Domain\Identity\Services\PermissionRegistry;

/**
 * A permission as people see it on the role screens, for messages and screen text: its description from the catalogue
 * (config/humiq.php), never its key. "needs learning.manage" meant nothing to the administrator who has to grant it; the
 * role editor lists it as "Configure courses, learning paths, assessments and sessions".
 */
final class PermissionName
{
    /** The permission's name in quotes, e.g. “Configure courses, learning paths, assessments and sessions” (the key when unknown). */
    public static function of(string $key): string
    {
        $label = app(PermissionRegistry::class)->catalogue()[$key] ?? null;

        return $label === null ? $key : '“'.$label.'”';
    }

    /** The permission in a sentence: the “…” permission. */
    public static function phrase(string $key): string
    {
        return 'the '.self::of($key).' permission';
    }

    /**
     * Any one of several permissions in a sentence: the “…” permission, or one of the permissions “…” or “…”.
     *
     * @param  iterable<string>  $keys
     */
    public static function anyOf(iterable $keys): string
    {
        return self::listed($keys, ' or ', 'one of the permissions ');
    }

    /**
     * Every one of several permissions in a sentence: the “…” permission, or the permissions “…” and “…”.
     *
     * @param  iterable<string>  $keys
     */
    public static function allOf(iterable $keys): string
    {
        return self::listed($keys, ' and ', 'the permissions ');
    }

    /** @param  iterable<string>  $keys */
    private static function listed(iterable $keys, string $last, string $several): string
    {
        $keys = array_values(array_unique([...$keys]));
        if ($keys === []) {
            return 'a permission';
        }
        if (count($keys) === 1) {
            return self::phrase($keys[0]);
        }
        $names = array_map(self::of(...), $keys);
        $tail = array_pop($names);

        return $several.($names === [] ? $tail : implode(', ', $names).$last.$tail);
    }
}
