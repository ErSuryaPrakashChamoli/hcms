<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Location;
use App\Domain\ServiceDesk\Exceptions\ServiceDeskRuleViolation;
use App\Domain\ServiceDesk\Models\ServiceSlaPolicy;
use App\Domain\ServiceDesk\Services\ServiceDesk;
use App\Domain\ServiceDesk\Services\ServiceDeskAnalytics;
use App\Domain\ServiceDesk\Services\ServiceRequests;
use App\Filament\Pages\ServiceDeskAnalyticsPage;

require_once __DIR__.'/ServiceDeskTestHelpers.php';

/*
 | HCM programme K (2026-12-14): the SLA figures of HR service analytics — met, breached, compliance, overdue backlog —
 | worked out by hand for a known set of requests, and who may read them.
 */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    config(['humiq.servicedesk.analytics_min_group' => 1]);
    $this->company = Company::factory()->create();
    $this->delhi = Location::factory()->create(['company_id' => $this->company->id]);
    $this->agent = sdAgent();
    // Calendar hours: first response in 4 h, resolution in 8 h (a request raised at 09:00 is due at 17:00).
    $this->policy = ServiceSlaPolicy::query()->create(['code' => 'CAL8', 'name' => 'Calendar 8h', 'calendar' => 'calendar', 'effective_from' => '2026-01-01',
        'targets' => ['normal' => ['first_response_hours' => 4, 'resolution_hours' => 8]]]);
    $this->service = sdApprovedService('SLA_FIG', ['sla_policy_id' => $this->policy->id, 'assignment' => ['role_id' => sdTeam($this->agent)->id]]);
    $this->restricted = sdApprovedService('SLA_ER', ['sla_policy_id' => $this->policy->id, 'confidentiality' => 'restricted', 'availability' => ['employee' => false, 'manager' => false, 'hr' => true]]);
    $this->desk = app(ServiceDesk::class);
    $submit = fn () => app(ServiceRequests::class)->submit($this->service, $e = activeEmployee(null, ['servicedesk.request']), $e->user);

    // Seven standard requests and one restricted case, all raised at 09:00 and due at 17:00.
    $this->met = $submit();             // resolved at 12:00: met
    $this->late = $submit();            // resolved the next day: breached
    $this->open = $submit();            // still open past 17:00: breached
    $this->pausedEarly = $submit();     // waiting for the employee from 15:00 (before it fell due): not breached
    $this->pausedLate = $submit();      // waiting for the employee from 18:00 (after it fell due): breached
    $this->cancelled = $submit();       // cancelled at 10:00: neither
    $hrUser = sdAgent(['servicedesk.confidential']);
    $this->confidential = app(ServiceRequests::class)->submit($this->restricted, activeEmployee(null, ['servicedesk.request']), $hrUser, [], ['source' => 'hr']);
    // One request from an employee in Delhi, still open past its due time: breached.
    $delhiUser = tenantUser($this->tenant, ['servicedesk.request']);
    $delhiEmployee = app(HireEmployeeAction::class)->handle(['first_name' => 'Delhi', 'last_name' => 'Emp'], ['joining_date' => '2025-01-01', 'user_id' => $delhiUser->id],
        ['company_id' => $this->company->id, 'location_id' => $this->delhi->id]);
    forceLifecycle($delhiEmployee, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $this->delhiOpen = app(ServiceRequests::class)->submit($this->service, $delhiEmployee->refresh(), $delhiUser);

    $this->travelTo('2026-09-21 10:00:00');
    $this->desk->cancel($this->cancelled->refresh(), $this->agent, 'Raised by mistake');
    $this->travelTo('2026-09-21 12:00:00');
    $this->desk->resolve($this->met->refresh(), 'Answered', $this->agent);
    $this->travelTo('2026-09-21 15:00:00');
    $this->desk->waitOnEmployee($this->pausedEarly->refresh(), $this->agent);
    $this->travelTo('2026-09-21 18:00:00');
    $this->desk->waitOnEmployee($this->pausedLate->refresh(), $this->agent);
    $this->travelTo('2026-09-22 10:00:00');
    $this->desk->resolve($this->late->refresh(), 'Answered late', $this->agent);
    // Raised at 11:00 on the 22nd, due at 19:00: not due yet when the figures are read.
    $this->travelTo('2026-09-22 11:00:00');
    $this->notDue = $submit();
    $this->travelTo('2026-09-22 12:00:00');
});

it('counts requests that met and breached their SLA, leaving out paused clocks, cancelled and confidential cases', function () {
    $analyst = tenantUser($this->tenant, ['servicedesk.analytics']);
    $this->actingAs($analyst);
    $s = app(ServiceDeskAnalytics::class)->summary($analyst, '2026-09-21', '2026-09-22');

    expect($this->pausedEarly->refresh()->sla_paused_at->toDateTimeString())->toBe('2026-09-21 15:00:00')
        ->and($this->pausedEarly->due_at->toDateTimeString())->toBe('2026-09-21 17:00:00'); // past, but its clock stopped first
    expect($s['suppressed'])->toBeFalse()
        ->and($s['received'])->toBe(8)                 // every standard request, the cancelled one included
        ->and($s['resolved'])->toBe(2)
        ->and($s['sla_met'])->toBe(1)                  // resolved at 12:00, due 17:00
        ->and($s['sla_compliance_percent'])->toBe(50.0)
        ->and($s['breached'])->toBe(4)                 // resolved late, open past due (2), paused after it fell due
        ->and($s['open'])->toBe(5)
        ->and($s['backlog_overdue'])->toBe(2)          // open, on HR's clock and past due
        ->and($s['confidential_cases'])->toBe(1);
});

it('reads only the requests in the viewer\'s organisation scope', function () {
    $scoped = tenantUser($this->tenant, ['servicedesk.analytics']);
    app(AccessScopes::class)->assign($scoped, ['company' => [$this->company->id], 'location' => [$this->delhi->id]]);
    $this->actingAs($scoped);
    $s = app(ServiceDeskAnalytics::class)->summary($scoped, '2026-09-21', '2026-09-22');

    expect($s['received'])->toBe(1)->and($s['breached'])->toBe(1)->and($s['sla_met'])->toBe(0)->and($s['sla_compliance_percent'])->toBeNull();
});

it('gives the SLA figures only to holders of the service analytics permission, on screen too', function () {
    foreach ([$this->agent, tenantUser($this->tenant, ['servicedesk.view', 'servicedesk.manage']), tenantUser($this->tenant, ['grievance.manage'])] as $user) {
        $this->actingAs($user);
        expect(fn () => app(ServiceDeskAnalytics::class)->summary($user))->toThrow(ServiceDeskRuleViolation::class);
        $this->get(ServiceDeskAnalyticsPage::getUrl())->assertForbidden();
    }
    $analyst = tenantUser($this->tenant, ['servicedesk.analytics']);
    $this->actingAs($analyst);
    $this->get(ServiceDeskAnalyticsPage::getUrl(['from' => '2026-09-21', 'to' => '2026-09-22']))->assertOk()->assertSee('Met SLA')->assertSee('Breached');
});
