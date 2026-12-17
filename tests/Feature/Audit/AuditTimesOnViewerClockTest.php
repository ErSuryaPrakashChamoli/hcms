<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Organisation\Models\Company;
use App\Filament\Resources\AuditEvents\Pages\ListAuditEvents;
use App\Filament\Resources\AuditEvents\Pages\ViewAuditEvent;
use Livewire\Livewire;

/*
 * Launch closure 2026-12-17 (hands-on journey 1): Change history showed audit times in UTC with no zone, so a
 * certificate verified at 17:35 in India read as 12:05. Audit times are now shown on the viewer's clock (their own time
 * zone, else the organisation's) with the zone named, and the "occurred between" days are the viewer's days.
 */

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    // 20:30:15 UTC on 16 Dec is 02:00:15 IST on 17 Dec: the two clocks fall on different days.
    $this->travelTo('2026-12-16 20:30:15');
    $this->company = Company::factory()->create(['name' => 'Clockwise Fictional Ltd']);
    $this->event = AuditEvent::query()->where('entity_type', Company::class)->where('entity_id', $this->company->id)->firstOrFail();
    $this->travelBack();
    // Provisioning wrote newer events: the search keeps this one on the first page.
});

it('shows audit times on the organisation\'s clock, with the zone named', function () {
    expect($this->tenant->timezone)->toBe('Asia/Kolkata');
    $this->actingAs(tenantUser($this->tenant, ['*']));

    Livewire::test(ListAuditEvents::class)->searchTable('Clockwise')
        ->assertCanSeeTableRecords([$this->event])
        ->assertSee('17 Dec 2026, 02:00:15 IST')
        ->assertDontSee('16 Dec 2026, 20:30:15');
    Livewire::test(ViewAuditEvent::class, ['record' => $this->event->getKey()])->assertSee('17 Dec 2026, 02:00:15 IST');
});

it('uses the viewer\'s own time zone over the organisation\'s', function () {
    $this->actingAs(tenantUser($this->tenant, ['*'], ['timezone' => 'UTC']));

    Livewire::test(ListAuditEvents::class)->searchTable('Clockwise')->assertSee('16 Dec 2026, 20:30:15 UTC')->assertDontSee('02:00:15 IST');
});

it('filters by the viewer\'s days, not the server\'s', function () {
    $this->actingAs(tenantUser($this->tenant, ['*']));

    Livewire::test(ListAuditEvents::class)->searchTable('Clockwise')
        ->filterTable('occurred_between', ['from' => '2026-12-17', 'until' => '2026-12-17'])
        ->assertCanSeeTableRecords([$this->event]);
    Livewire::test(ListAuditEvents::class)->searchTable('Clockwise')
        ->filterTable('occurred_between', ['from' => '2026-12-16', 'until' => '2026-12-16'])
        ->assertCanNotSeeTableRecords([$this->event]);
    Livewire::test(ListAuditEvents::class)->searchTable('Clockwise')
        ->filterTable('occurred_between', ['from' => '2026-12-18'])
        ->assertCanNotSeeTableRecords([$this->event]);
});
