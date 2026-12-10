<?php

use App\Support\Tenancy\ViewerClock;
use Illuminate\Support\Carbon;

/* The greeting and today's date follow the viewer's clock, not the server's UTC clock. */

afterEach(fn () => Carbon::setTestNow());

it('greets by the organisation clock when the person has no time zone of their own', function () {
    $tenant = provisionTenant('Clock Co');
    $tenant->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*'], ['timezone' => null]));

    Carbon::setTestNow(Carbon::parse('2026-12-10 12:40:00', 'UTC')); // 18:10 in India
    expect(ViewerClock::greeting())->toBe('Good evening')
        ->and(ViewerClock::now()->format('H:i'))->toBe('18:10');

    Carbon::setTestNow(Carbon::parse('2026-12-10 05:00:00', 'UTC')); // 10:30 in India
    expect(ViewerClock::greeting())->toBe('Good morning');

    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC')); // 14:30 in India
    expect(ViewerClock::greeting())->toBe('Good afternoon');

    Carbon::setTestNow(Carbon::parse('2026-12-10 19:00:00', 'UTC')); // 00:30 next day in India
    expect(ViewerClock::now()->format('l, j F'))->toBe('Friday, 11 December');
});

it('prefers the person’s own time zone over the organisation’s', function () {
    $tenant = provisionTenant('Clock Two');
    $tenant->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*'], ['timezone' => 'Europe/London']));

    Carbon::setTestNow(Carbon::parse('2026-12-10 12:40:00', 'UTC'));
    expect(ViewerClock::zone())->toBe('Europe/London')
        ->and(ViewerClock::greeting())->toBe('Good afternoon');
});

it('falls back to the server clock for an unknown zone', function () {
    $tenant = provisionTenant('Clock Three');
    $tenant->forceFill(['timezone' => 'Not/AZone'])->save();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*'], ['timezone' => null]));

    expect(ViewerClock::zone())->toBe(config('app.timezone'));
});
