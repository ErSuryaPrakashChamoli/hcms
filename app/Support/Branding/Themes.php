<?php

namespace App\Support\Branding;

/**
 * The HumIQ colour themes (owner, 2026-12-08): Navy & Teal, drawn from the HumIQ logo (deep navy #00345C, teal #018886,
 * white), the default since 2026-12-09 (owner), and the original HumIQ Iris look. A theme only swaps colour tokens: resources/css/filament/admin/theme.css
 * (html[data-pos-theme]) for the workspace, the platform pages and the Website studio, and resources/css/site.css
 * (html[data-ps-theme]) for the public website. Layout, type and meaning stay the same in every theme.
 *
 * Who chooses (TenantBranding::theme): an organisation in Setup → Core HR (branding.theme); a person in the user menu
 * when the organisation lets people change the theme; the public website in Website → Site and brand, which is also
 * the theme of HumIQ's own screens (sign-in, platform pages, the studio).
 */
final class Themes
{
    public const IRIS = 'iris';

    public const NAVY_TEAL = 'navy_teal';

    public const DEFAULT = self::NAVY_TEAL;

    /** key => [label, browser bar colour], the default first. */
    public const ALL = [
        self::NAVY_TEAL => ['Navy & Teal', '#00345c'],
        self::IRIS => ['HumIQ Iris', '#0e1130'],
    ];

    /** The key when it names a theme, otherwise null. */
    public static function valid(mixed $key): ?string
    {
        return is_string($key) && array_key_exists($key, self::ALL) ? $key : null;
    }

    /** @return array<string, string> key => label */
    public static function options(): array
    {
        return array_map(fn (array $theme) => $theme[0], self::ALL);
    }

    public static function label(string $key): string
    {
        return self::ALL[self::valid($key) ?? self::DEFAULT][0];
    }

    /** The colour of the browser's own bar (<meta name="theme-color">). */
    public static function browserColour(string $key): string
    {
        return self::ALL[self::valid($key) ?? self::DEFAULT][1];
    }
}
