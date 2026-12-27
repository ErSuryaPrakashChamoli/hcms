<?php

use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Website\Services\MediaLibrary;
use App\Domain\Website\Services\Website;
use App\Filament\Support\TenantBranding;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/*
| HumIQ's own logo (owner, 2026-12-09): the sign-in page and the menu use the logo published with the public website
| (Platform → Public website → Site and brand → Logo and icon) wherever they show HumIQ rather than an organisation.
*/

beforeEach(function () {
    Storage::fake(MediaLibrary::disk());
    $this->operator = platformAdmin();
});

function humiqLogoPicture(string $name): string
{
    $file = UploadedFile::fake()->image($name, 600, 136);

    return app(MediaLibrary::class)->store($file->getRealPath(), $name, null, null, test()->operator)->key;
}

function publishHumiqLogo(array $site): void
{
    $website = app(Website::class);
    $website->saveArea('site', ['enabled' => true] + $site, test()->operator);
    $website->publish(test()->operator, 'HumIQ logo');
}

it('shows the HumIQ mark until the website publishes a logo, then that logo in the menu and on the sign-in page', function () {
    $this->get('/admin/login')->assertOk()->assertDontSee('pos-signin-stage-logo', false)->assertDontSee('pos-signin-humiq-logo', false);
    $this->actingAs($this->operator)->get('/admin')->assertOk()->assertSee('pos-brand-mark', false)->assertDontSee('pos-brand-logo', false);

    // A draft is not enough: the logo shows once published.
    $logo = humiqLogoPicture('humiq.png');
    app(Website::class)->saveArea('site', ['enabled' => true, 'logo' => $logo, 'logo_name' => false], $this->operator);
    $this->get('/admin')->assertOk()->assertDontSee('pos-brand-logo', false);

    publishHumiqLogo(['logo' => $logo, 'logo_name' => false]);
    $url = route('website.media', ['key' => $logo]);
    // No version for dark backgrounds: the logo sits on a white plate on the navy menu.
    $this->get('/admin')->assertOk()->assertSee('class="pos-brand-logo is-plated" src="'.$url.'"', false);

    auth()->logout();
    $this->get('/admin/login')->assertOk()->assertSee('class="pos-signin-stage-logo" src="'.$url.'"', false);
});

it('uses the version for dark backgrounds on the navy menu and the sign-in hero, with the name beside an icon', function () {
    $logo = humiqLogoPicture('icon.png');
    $dark = humiqLogoPicture('icon-dark.png');
    publishHumiqLogo(['logo' => $logo, 'logo_on_dark' => $dark, 'logo_name' => true]);
    $light = route('website.media', ['key' => $logo]);
    $onDark = route('website.media', ['key' => $dark]);

    expect(TenantBranding::humiqLogo())->toBe(['light' => $light, 'dark' => $onDark, 'with_name' => true]);

    $this->actingAs($this->operator)->get('/admin')->assertOk()
        ->assertSee('class="pos-brand-logo is-on-light is-mark" src="'.$light.'"', false)
        ->assertSee('class="pos-brand-logo is-on-dark is-mark" src="'.$onDark.'"', false);
    expect(view('filament.studio.brand')->render())->toContain($onDark)->toContain('Website studio');

    auth()->logout();
    $this->get('/admin/login')->assertOk()
        ->assertSee('class="pos-signin-humiq-logo is-mark" src="'.$onDark.'"', false)
        ->assertSee('Hum<b>IQ</b>', false);
});

it('keeps an organisation its own brand; a workspace showing the HumIQ name without a logo shows HumIQ\'s', function () {
    $logo = humiqLogoPicture('humiq.png');
    publishHumiqLogo(['logo' => $logo, 'logo_name' => false]);
    $url = route('website.media', ['key' => $logo]);

    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*']));
    $this->get('/admin')->assertOk()->assertDontSee($url, false);

    app(SettingsRepository::class)->set('branding.workspace_identity', 'humiq', 'HumIQ name');
    $this->get('/admin')->assertOk()->assertSee($url, false);
    app(TenantContext::class)->clear();
});

it('wears the website\'s published tab icon on the sign-in page, the workspace and the studio, and the HumIQ mark until then', function () {
    $builtIn = '<link rel="icon" href="'.asset('favicon.ico').'"';
    $icon = humiqLogoPicture('icon.png');
    app(Website::class)->saveArea('site', ['enabled' => true, 'favicon' => $icon], $this->operator);
    // A draft is not enough: the icon shows once published.
    $this->get('/admin/login')->assertOk()->assertSee($builtIn, false);

    publishHumiqLogo(['favicon' => $icon]);
    $published = '<link rel="icon" href="'.route('website.media', ['key' => $icon]).'"';
    $this->get('/admin/login')->assertOk()->assertSee($published, false)->assertDontSee($builtIn, false);
    $this->get('/studio/login')->assertOk()->assertSee($published, false);
    $this->actingAs($this->operator)->get('/admin')->assertOk()->assertSee($published, false);

    $tenant = provisionTenant();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*']))->get('/admin')->assertOk()->assertSee($published, false);
    app(TenantContext::class)->clear();
});

it('wears the published tab icon on the error pages and the external feedback form, and favicon.ico until then', function () {
    $builtIn = '<link rel="icon" href="'.asset('favicon.ico').'"';
    $feedback = URL::signedRoute('feedback360.external', ['tenant' => 1, 'token' => str_repeat('a', 64)]);
    $this->get('/admin/no-such-page')->assertNotFound()->assertSee($builtIn, false);
    $this->get($feedback)->assertSee($builtIn, false);

    $icon = humiqLogoPicture('icon.png');
    publishHumiqLogo(['favicon' => $icon]);
    $published = '<link rel="icon" href="'.route('website.media', ['key' => $icon]).'"';
    $this->get('/admin/no-such-page')->assertNotFound()->assertSee($published, false);
    $this->get($feedback)->assertSee($published, false);
});
