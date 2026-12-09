<?php

use App\Domain\Configuration\Services\SetupCatalogue;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Website\Services\Website;
use App\Filament\Support\TenantBranding;
use App\Support\Branding\Themes;
use App\Support\Tenancy\TenantContext;

/*
| Colour themes (owner, 2026-12-08): HumIQ Iris (the original look) and Navy & Teal (the HumIQ logo), for the workspace,
| HumIQ's own screens and the public website. A theme swaps colour tokens only (theme.css html[data-pos-theme], site.css
| html[data-ps-theme]); TenantBranding::head() sets the attribute before paint.
*/

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
});

it('wears the organisation theme in the workspace, Iris until it chooses another', function () {
    expect(TenantBranding::theme())->toBe(Themes::IRIS)
        ->and(TenantBranding::head())->toContain('theme = "iris"')->toContain('content="#0e1130"');

    app(SetupCatalogue::class)->save('core', [SetupCatalogue::field('branding.theme') => 'navy_teal'], 'Enterprise', $this->admin);
    expect(app(SettingsRepository::class)->get('branding.theme'))->toBe('navy_teal')
        ->and(TenantBranding::theme())->toBe(Themes::NAVY_TEAL)
        ->and(TenantBranding::head())->toContain('theme = "navy_teal"')->toContain('content="#00345c"')
        ->and(fn () => app(SetupCatalogue::class)->save('core', [SetupCatalogue::field('branding.theme') => 'purple'], 'x', $this->admin))->toThrow(RuntimeException::class);

    $this->get('/admin')->assertOk()
        ->assertSee('d.setAttribute("data-pos-theme", theme)', false)
        ->assertSee('class="pos-palette-switcher"', false)
        ->assertSee('Navy &amp; Teal', false);
});

it('lets a person keep their own theme only when the organisation lets people change it', function () {
    $employee = tenantUser($this->tenant, ['employee.self']);
    $this->actingAs($employee);
    expect(TenantBranding::head())->toContain('localStorage.getItem("humiq:theme")')->not->toContain('localStorage.removeItem');

    app(SettingsRepository::class)->set('branding.employee_may_change_theme', false, 'One look');
    expect(TenantBranding::head())->not->toContain('localStorage.getItem("humiq:theme")')
        ->toContain('localStorage.removeItem("humiq:theme")')
        ->toContain('localStorage.removeItem("filament:theme:mode")');

    // Whoever changes settings always may.
    $this->actingAs($this->admin);
    expect(TenantBranding::head())->toContain('localStorage.getItem("humiq:theme")');
});

it('keeps an organisation colour on its buttons in any theme', function () {
    app(SettingsRepository::class)->set('branding.theme', 'navy_teal', 'Logo colours');
    expect(TenantBranding::head())->toContain('d.removeAttribute("data-pos-custom-primary")');
    app(SettingsRepository::class)->set('branding.theme_colour', '#0f766e', 'Brand');
    expect(TenantBranding::head())->toContain('d.setAttribute("data-pos-custom-primary", "")');
});

it('gives the website and HumIQ screens the theme chosen in Website → Site and brand', function () {
    $operator = platformAdmin();
    $website = app(Website::class);
    expect(fn () => $website->saveArea('site', ['theme' => 'purple'], $operator))->toThrow(InvalidArgumentException::class, 'Choose one of the themes');

    $website->saveArea('site', ['enabled' => true, 'theme' => 'navy_teal'], $operator);
    $website->publish($operator, 'Logo colours');
    expect($website->published()->theme())->toBe(Themes::NAVY_TEAL);

    app(TenantContext::class)->clear();
    $this->actingAs($operator);
    expect(TenantBranding::theme())->toBe(Themes::NAVY_TEAL);

    auth()->logout();
    $this->get('/')->assertOk()
        ->assertSee('data-ps-theme="navy_teal"', false)
        ->assertSee('<meta name="theme-color" content="#00345c">', false);
});

it('designs Navy & Teal for dark mode too: every token Iris changes in dark is set again for Navy & Teal', function () {
    $css = file_get_contents(resource_path('css/filament/admin/theme.css'));
    $block = function (string $selector) use ($css): array {
        $start = strpos($css, "\n".$selector." {\n");
        expect($start)->not->toBeFalse();
        $body = substr($css, $start, strpos($css, "\n}", $start + 1) - $start);
        preg_match_all('/(--pos-[a-z0-9-]+)\s*:/', $body, $m);

        return array_values(array_unique($m[1]));
    };
    $light = $block("html[data-pos-theme='navy_teal']");
    $irisDark = $block('.dark');
    $navyDark = $block("html.dark[data-pos-theme='navy_teal']");

    expect($light)->toContain('--pos-primary')->and($irisDark)->toContain('--pos-primary')
        ->and(array_values(array_diff(array_intersect($light, $irisDark), $navyDark)))->toBe([]);
});
