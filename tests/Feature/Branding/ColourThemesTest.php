<?php

use App\Domain\Configuration\Services\SetupCatalogue;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Website\Models\WebsiteRevision;
use App\Domain\Website\Services\Website;
use App\Filament\Support\TenantBranding;
use App\Support\Branding\Themes;
use App\Support\Tenancy\TenantContext;

/*
| Colour themes (owner, 2026-12-08): Navy & Teal (the HumIQ logo, the default since 2026-12-09) and HumIQ Iris (the
| original look), for the workspace, HumIQ's own screens and the public website. A theme swaps colour tokens only
| (theme.css html[data-pos-theme], site.css html[data-ps-theme]); TenantBranding::head() sets the attribute before
| paint and keeps it on every page move.
*/

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
});

it('wears the organisation theme in the workspace, Navy & Teal until it chooses another', function () {
    expect(Themes::DEFAULT)->toBe(Themes::NAVY_TEAL)
        ->and(array_key_first(Themes::options()))->toBe(Themes::NAVY_TEAL)
        ->and(TenantBranding::theme())->toBe(Themes::NAVY_TEAL)
        ->and(TenantBranding::head())->toContain('<meta name="humiq-theme" content="navy_teal"')->toContain('<meta name="theme-color" content="#00345c">');

    app(SetupCatalogue::class)->save('core', [SetupCatalogue::field('branding.theme') => 'iris'], 'Enterprise', $this->admin);
    expect(app(SettingsRepository::class)->get('branding.theme'))->toBe('iris')
        ->and(TenantBranding::theme())->toBe(Themes::IRIS)
        ->and(TenantBranding::head())->toContain('<meta name="humiq-theme" content="iris"')->toContain('<meta name="theme-color" content="#0e1130">')
        ->and(fn () => app(SetupCatalogue::class)->save('core', [SetupCatalogue::field('branding.theme') => 'purple'], 'x', $this->admin))->toThrow(RuntimeException::class);

    $this->get('/admin')->assertOk()
        ->assertSee('<meta name="humiq-theme" content="iris"', false)
        ->assertSee('window.humiqTheme', false)
        ->assertSee('class="pos-palette-switcher"', false)
        ->assertSee('Navy &amp; Teal', false);
});

it('keeps the theme on every page move: one script on every page, watching <html>, reading the page it is on', function () {
    $script = fn (string $head) => preg_match('/<script>(.*)<\/script>/s', $head, $m) === 1 ? $m[1] : null;
    $workspace = TenantBranding::head();

    // Another page with other values: only the meta tag differs, so a page move (Filament SPA) keeps the script it ran.
    app(SettingsRepository::class)->set('branding.theme', 'iris', 'Old look');
    app(SettingsRepository::class)->set('branding.theme_colour', '#0f766e', 'Brand');
    app(TenantContext::class)->clear();
    $this->actingAs(platformAdmin());
    $platform = TenantBranding::head();

    expect($script($workspace))->not->toBeNull()->toBe($script($platform))
        ->and($script($workspace))->toContain('new MutationObserver(apply)')->toContain('"livewire:navigated"')
        ->toContain('meta[name="humiq-theme"]')->toContain('localStorage.getItem(own)');
});

it('lets a person keep their own theme only when the organisation lets people change it', function () {
    $employee = tenantUser($this->tenant, ['employee.self']);
    $this->actingAs($employee);
    expect(TenantBranding::head())->toContain('data-may="1"');

    app(SettingsRepository::class)->set('branding.employee_may_change_theme', false, 'One look');
    expect(TenantBranding::head())->toContain('data-may="0"')
        ->toContain('localStorage.removeItem("filament:theme:mode")');

    // Whoever changes settings always may.
    $this->actingAs($this->admin);
    expect(TenantBranding::head())->toContain('data-may="1"');
});

it('keeps an organisation colour on its buttons in any theme', function () {
    expect(TenantBranding::head())->toContain('data-custom="0"');
    app(SettingsRepository::class)->set('branding.theme_colour', '#0f766e', 'Brand');
    expect(TenantBranding::head())->toContain('data-custom="1"');
});

it('gives the website and HumIQ screens the theme chosen in Website → Site and brand, Navy & Teal by default', function () {
    $operator = platformAdmin();
    $website = app(Website::class);
    expect($website->published()->theme())->toBe(Themes::NAVY_TEAL)
        ->and(fn () => $website->saveArea('site', ['theme' => 'purple'], $operator))->toThrow(InvalidArgumentException::class, 'Choose one of the themes');

    $website->saveArea('site', ['enabled' => true, 'theme' => 'iris'], $operator);
    $website->publish($operator, 'Old look');
    expect($website->published()->theme())->toBe(Themes::IRIS);

    app(TenantContext::class)->clear();
    $this->actingAs($operator);
    expect(TenantBranding::theme())->toBe(Themes::IRIS);

    auth()->logout();
    $this->get('/')->assertOk()
        ->assertSee('data-ps-theme="iris"', false)
        ->assertSee('<meta name="theme-color" content="#0e1130">', false);
});

it('moves saved copies of the website from Iris to Navy & Teal once (owner, 2026-12-09)', function () {
    $operator = platformAdmin();
    $website = app(Website::class);
    $website->saveArea('site', ['enabled' => true, 'theme' => 'iris'], $operator);
    $website->publish($operator, 'Old look');
    $website->saveArea('site', ['enabled' => true, 'theme' => 'iris'], $operator);

    (require database_path('migrations/2027_02_18_100001_wear_navy_and_teal_on_the_website.php'))->up();

    expect(WebsiteRevision::query()->get()->map(fn (WebsiteRevision $r) => $r->content['site']['theme'] ?? null)->unique()->values()->all())->toBe(['navy_teal'])
        ->and(app(Website::class)->draft()->theme())->toBe(Themes::NAVY_TEAL);
    app(TenantContext::class)->clear();
    auth()->logout();
    $this->get('/')->assertOk()->assertSee('data-ps-theme="navy_teal"', false);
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
    // Navy & Teal applies unless the page is marked Iris, so a page without the mark never shows the old look.
    $light = $block("html:not([data-pos-theme='iris'])");
    $irisDark = $block('.dark');
    $navyDark = $block("html.dark:not([data-pos-theme='iris'])");

    expect($light)->toContain('--pos-primary')->and($irisDark)->toContain('--pos-primary')
        ->and(array_values(array_diff(array_intersect($light, $irisDark), $navyDark)))->toBe([])
        ->and(file_get_contents(resource_path('css/site.css')))->toContain("html:not([data-ps-theme='iris']) {");
});
