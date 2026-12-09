<?php

namespace App\Filament\Support;

use App\Domain\Configuration\Services\SettingFiles;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Website\Services\Website;
use App\Support\Branding\Themes;
use App\Support\Tenancy\TenantContext;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Throwable;

/**
 * HROne setup parity CA-2 (Enterprise → logo, Company → theme): the organisation's own look in the workspace, read per
 * request once the tenant is known. Without settings (the default) the workspace looks exactly as before: the HumIQ
 * mark, the HumIQ Iris theme, and the theme and light / dark switcher for everyone.
 */
final class TenantBranding
{
    /**
     * A signed link to the organisation's logo, or null (no tenant, or no logo). Signed out, the logo of the organisation
     * the browser remembers (branded sign-in, SignInBranding), if any.
     */
    public static function logoUrl(): ?string
    {
        if (auth()->user() === null) {
            return SignInBranding::current()['logo'] ?? null;
        }
        if (app(TenantContext::class)->id() === null) {
            return null;
        }
        try {
            return app(SettingFiles::class)->url('branding.logo_path');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The organisation's workspace colour (#rrggbb), or null for the HumIQ colour. Signed out, the colour of the
     * organisation the browser remembers (branded sign-in), if any.
     */
    public static function themeColour(): ?string
    {
        if (app(TenantContext::class)->id() === null) {
            return auth()->guest() ? (SignInBranding::current()['colour'] ?? null) : null;
        }
        $colour = app(SettingsRepository::class)->get('branding.theme_colour');

        return is_string($colour) && preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1 ? strtolower($colour) : null;
    }

    /**
     * The colour theme for this request, before a person's own choice (Themes): the organisation's (Setup → Core HR →
     * Theme); signed out, the theme of the organisation the browser remembers (branded sign-in); otherwise HumIQ's own,
     * the public website's (Website → Site and brand), which the sign-in page, platform pages and studio wear.
     */
    public static function theme(): string
    {
        if (app(TenantContext::class)->id() !== null) {
            return Themes::valid(app(SettingsRepository::class)->get('branding.theme')) ?? Themes::DEFAULT;
        }
        if (auth()->guest() && ($remembered = Themes::valid(SignInBranding::current()['theme'] ?? null)) !== null) {
            return $remembered;
        }
        try {
            return app(Website::class)->published()->theme();
        } catch (Throwable) {
            return Themes::DEFAULT;
        }
    }

    /** People may change the theme and switch light / dark unless the organisation turned it off; whoever changes settings always may. */
    public static function mayChangeTheme(?User $user): bool
    {
        if ($user === null || app(TenantContext::class)->id() === null) {
            return true;
        }

        return (bool) app(SettingsRepository::class)->get('branding.employee_may_change_theme', true) || $user->can('settings.update');
    }

    /**
     * The organisation's colours for Filament. Registered as a closure when the panel boots (AdminPanelProvider), so it is
     * read when the page first needs a colour: after the tenant is resolved.
     *
     * @return array<string, array<int, string>>
     */
    public static function colours(): array
    {
        return ($colour = self::themeColour()) === null ? [] : ['primary' => Color::hex($colour)];
    }

    /** Registers colours() with Filament (lazily evaluated). */
    public static function register(): void
    {
        FilamentColor::register(fn () => self::colours());
    }

    /**
     * Rendered at the start of <head>, before anything paints: the colour theme on <html data-pos-theme> (a person's own
     * choice from the user menu, kept in this browser, when they may change it; otherwise the theme above), and
     * data-pos-custom-primary when the organisation has its own workspace colour (it keeps its buttons in any theme).
     * When the switcher is off for this person, the theme and light / dark mode they chose earlier are dropped.
     */
    public static function head(): string
    {
        $theme = self::theme();
        $may = self::mayChangeTheme(auth()->user());
        $own = $may
            ? 'var own = localStorage.getItem('.json_encode(self::OWN_THEME).'); if (themes.indexOf(own) !== -1) theme = own;'
            : 'localStorage.removeItem('.json_encode(self::OWN_THEME).'); localStorage.removeItem("filament:theme:mode"); localStorage.removeItem("theme");';
        $custom = self::themeColour() !== null ? 'd.setAttribute("data-pos-custom-primary", "");' : 'd.removeAttribute("data-pos-custom-primary");';

        return '<meta name="theme-color" content="'.e(Themes::browserColour($theme)).'">'
            .'<script>(function () { var d = document.documentElement, theme = '.json_encode($theme).', themes = '.json_encode(array_keys(Themes::ALL)).';'
            .' try { '.$own.' } catch (e) {} d.setAttribute("data-pos-theme", theme); d.setAttribute("data-pos-theme-default", '.json_encode($theme).'); '.$custom.' })();</script>';
    }

    /** The browser storage key of a person's own theme (the user menu's palette switcher, filament-panels theme-switcher). */
    public const OWN_THEME = 'humiq:theme';
}
