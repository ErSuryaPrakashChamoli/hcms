<?php

use App\Support\Tenancy\ViewerClock;
use Filament\Support\Facades\FilamentTimezone;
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

it('shows a stored UTC moment on the viewer’s clock, in hand-made text and in every Filament date-time field', function () {
    $tenant = provisionTenant('Clock Four');
    $tenant->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    actAsTenant($tenant);
    $this->actingAs(tenantUser($tenant, ['*'], ['timezone' => null]));

    $stored = Carbon::parse('2026-12-22 10:40:00', 'UTC');
    expect(ViewerClock::at($stored)->format('j M, H:i'))->toBe('22 Dec, 16:10')
        ->and($stored->format('H:i'))->toBe('10:40') // the value itself is not moved
        ->and(ViewerClock::at(null))->toBeNull()
        ->and(FilamentTimezone::get())->toBe('Asia/Kolkata');
});
