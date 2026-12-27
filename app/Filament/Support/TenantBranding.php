<?php

namespace App\Filament\Support;

use App\Domain\Configuration\Services\SettingFiles;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Website\Models\WebsiteMedia;
use App\Domain\Website\Services\Website;
use App\Support\Branding\Themes;
use App\Support\Tenancy\TenantContext;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Throwable;

/**
 * HROne setup parity CA-2 (Enterprise → logo, Company → theme): the organisation's own look in the workspace, read per
 * request once the tenant is known. Without settings (the default) the workspace wears the HumIQ mark, the Navy & Teal
 * theme (Themes::DEFAULT), and the theme and light / dark switcher for everyone.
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
     * HumIQ's own logo, for the screens that wear HumIQ's brand (the menu of the platform pages and the Website studio,
     * a workspace showing the HumIQ name without a logo of its own, the HumIQ sign-in page): the public website's, as
     * published from Platform → Public website → Site and brand → Logo and icon (owner, 2026-12-09). Null until one is
     * published: the built-in HumIQ mark. 'dark' is the picture for dark backgrounds, if any; 'with_name' is the
     * website's "Show the site name beside the logo" (off when the picture already carries the name).
     *
     * @return array{light: string, dark: ?string, with_name: bool}|null
     */
    public static function humiqLogo(): ?array
    {
        $request = app()->bound('request') ? request() : null;
        if ($request !== null && $request->attributes->has(self::HUMIQ_LOGO)) {
            return $request->attributes->get(self::HUMIQ_LOGO);
        }

        try {
            $site = app(Website::class)->published()->section('site');
            $keys = array_filter([(string) ($site['logo'] ?? ''), (string) ($site['logo_on_dark'] ?? '')]);
            $media = $keys === [] ? collect() : WebsiteMedia::query()->whereIn('key', $keys)->get()->keyBy('key');
            $light = $media->get((string) ($site['logo'] ?? ''));
            $dark = $media->get((string) ($site['logo_on_dark'] ?? ''));
            $logo = $light === null ? null : ['light' => $light->url(), 'dark' => $dark?->url(), 'with_name' => (bool) ($site['logo_name'] ?? true)];
        } catch (Throwable) {
            $logo = null;
        }
        $request?->attributes->set(self::HUMIQ_LOGO, $logo);

        return $logo;
    }

    /**
     * The browser tab icon of the sign-in page, the workspace and the Website studio: the public website's, as published
     * from Platform → Public website → Site and brand → Logo and icon, so every HumIQ page wears the same one (owner,
     * 2026-12-27). Until one is published, or when the website's tables cannot be read, public/favicon.ico: the same
     * picture, which browsers also use for pages that name no icon (print pages, documents).
     */
    public static function favicon(): string
    {
        $request = app()->bound('request') ? request() : null;
        if ($request !== null && $request->attributes->has(self::FAVICON)) {
            return $request->attributes->get(self::FAVICON);
        }

        try {
            $key = (string) (app(Website::class)->published()->section('site')['favicon'] ?? '');
            $icon = $key === '' ? null : WebsiteMedia::query()->where('key', $key)->first()?->url();
        } catch (Throwable) {
            $icon = null;
        }
        $icon ??= asset('favicon.ico');
        $request?->attributes->set(self::FAVICON, $icon);

        return $icon;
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
     * Rendered at the start of <head>, before anything paints. The page's own values sit in <meta name="humiq-theme">
     * (its theme, whether the person may keep their own, whether the organisation has its own workspace colour); the
     * script, the same on every page, puts the theme on <html data-pos-theme>: the person's own choice from the user
     * menu, kept in this browser, when they may change it, otherwise the page's theme, plus data-pos-custom-primary
     * when the organisation has its own colour (it keeps its buttons in any theme). When the switcher is off for this
     * person, the theme and light / dark mode they chose earlier are dropped.
     *
     * The admin panel moves between pages without reloading (Filament SPA, Livewire wire:navigate), and each move copies
     * the new page's <html> attributes, which drops the theme, and swaps the <head> tags but keeps scripts it has run.
     * So the script watches <html> and puts the theme back at once (before the next paint), reading the meta tag of the
     * page now showing (owner, 2026-12-09: the theme came back to the original on moving to another module).
     */
    public static function head(): string
    {
        $theme = self::theme();
        $meta = '<meta name="humiq-theme" content="'.e($theme).'" data-may="'.(self::mayChangeTheme(auth()->user()) ? '1' : '0').'"'
            .' data-custom="'.(self::themeColour() !== null ? '1' : '0').'">';

        return '<meta name="theme-color" content="'.e(Themes::browserColour($theme)).'">'.$meta.'<script>'.self::script().'</script>';
    }

    /** The theme script of head(): one text for every page, so a page move never runs it twice. */
    private static function script(): string
    {
        $bars = json_encode(array_map(fn (array $theme) => $theme[1], Themes::ALL));
        $own = json_encode(self::OWN_THEME);

        return <<<JS
            (function () {
                if (window.humiqTheme) return;
                var d = document.documentElement, bars = {$bars}, own = {$own};
                function page() {
                    var m = document.querySelector('meta[name="humiq-theme"]');
                    return m ? { theme: m.getAttribute("content"), may: m.getAttribute("data-may") === "1", custom: m.getAttribute("data-custom") === "1" } : null;
                }
                function current(p) {
                    p = p || page();
                    if (!p) return null;
                    var mine = null;
                    if (p.may) { try { mine = localStorage.getItem(own); } catch (e) {} }
                    return bars.hasOwnProperty(mine) ? mine : p.theme;
                }
                function put(name, value) {
                    if (value === null) { if (d.hasAttribute(name)) d.removeAttribute(name); }
                    else if (d.getAttribute(name) !== value) d.setAttribute(name, value);
                }
                function apply() {
                    var p = page();
                    if (!p) return;
                    if (!p.may) { try { localStorage.removeItem(own); localStorage.removeItem("filament:theme:mode"); localStorage.removeItem("theme"); } catch (e) {} }
                    var theme = current(p), bar = document.querySelector('meta[name="theme-color"]');
                    put("data-pos-theme", theme);
                    put("data-pos-theme-default", p.theme);
                    put("data-pos-custom-primary", p.custom ? "" : null);
                    if (bar && bars[theme] && bar.getAttribute("content") !== bars[theme]) bar.setAttribute("content", bars[theme]);
                }
                function pick(theme) {
                    var p = page();
                    try { p && theme === p.theme ? localStorage.removeItem(own) : localStorage.setItem(own, theme); } catch (e) {}
                    apply();
                }
                window.humiqTheme = { apply: apply, current: current, pick: pick };
                apply();
                new MutationObserver(apply).observe(d, { attributes: true, attributeFilter: ["data-pos-theme", "data-pos-theme-default", "data-pos-custom-primary"] });
                document.addEventListener("livewire:navigated", apply);
            })();
            JS;
    }

    private const HUMIQ_LOGO = 'humiq.branding.humiq_logo';

    private const FAVICON = 'humiq.branding.favicon';

    /** The browser storage key of a person's own theme (the user menu's palette switcher, filament-panels theme-switcher). */
    public const OWN_THEME = 'humiq:theme';
}
