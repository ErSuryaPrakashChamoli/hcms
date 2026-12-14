<?php

use App\Domain\Platform\Services\SettingsRepository;

/*
 * HCM programme (audit checklist): the organisation's idle timeout (Security policy → session_idle_minutes) signs a
 * person out after that many minutes without a request; activity keeps the session, and 0 means never.
 */

beforeEach(function () {
    $this->travelTo('2026-12-14 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->user = tenantUser($this->tenant, ['*']);
    $this->settings = app(SettingsRepository::class);
    actAsTenant(null);
});

function idleSetting(int $minutes): void
{
    actAsTenant(test()->tenant);
    test()->settings->set('security.session_idle_minutes', $minutes, 'Idle timeout');
    actAsTenant(null);
}

it('signs a person out after the idle minutes, and keeps an active session', function () {
    idleSetting(15);
    $this->actingAs($this->user);

    $this->get('/admin')->assertSuccessful();
    $this->travel(14)->minutes();
    $this->get('/admin')->assertSuccessful();
    $this->assertAuthenticatedAs($this->user);

    $this->travel(16)->minutes();
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->assertGuest();
});

it('never signs anyone out for idling when the organisation sets no timeout', function () {
    idleSetting(0);
    $this->actingAs($this->user);

    $this->get('/admin')->assertSuccessful();
    $this->travel(8)->hours();
    $this->get('/admin')->assertSuccessful();
    $this->assertAuthenticatedAs($this->user);
});
