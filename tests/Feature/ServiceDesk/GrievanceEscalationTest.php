<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Grievance\Models\GrievanceCategory;
use App\Domain\Grievance\Models\GrievanceTransition;
use App\Domain\Grievance\Services\Grievances;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\ServiceDesk\Models\ServiceDeskReminderLog;
use App\Domain\ServiceDesk\Models\ServiceSlaPolicy;
use App\Domain\ServiceDesk\Services\ServiceDesk;
use App\Domain\ServiceDesk\Services\ServiceDeskProcessor;
use App\Domain\ServiceDesk\Services\ServiceRequests;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use App\Filament\Resources\GrievanceCategories\GrievanceCategoryResource;
use App\Filament\Resources\Grievances\GrievanceResource;

require_once __DIR__.'/ServiceDeskTestHelpers.php';

/*
 | HCM programme K (2026-12-14): configurable escalation of grievances (and SLA policies) by level, on the scheduled
 | service-desk run, with confidential cases told only to their handlers.
 */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->grievances = app(Grievances::class);
    $this->processor = app(ServiceDeskProcessor::class);

    // The Internal Committee handles PoSH cases. Its first member reports to a manager who is not on the committee.
    $this->boss = activeEmployee(null, ['grievance.raise']);
    $this->member = activeEmployee($this->boss, ['grievance.view'])->user;
    $this->icc = Role::factory()->create(['name' => 'Internal Committee']);
    $this->member->roles()->attach($this->icc);
    $this->outsider = tenantUser($this->tenant, ['grievance.view']);
    $this->hrManager = tenantUser($this->tenant, ['grievance.manage', 'grievance.view']);
    $this->complainantManager = activeEmployee(null, ['grievance.raise']);
    $this->complainant = activeEmployee($this->complainantManager, ['grievance.raise']);
    $this->posh = GrievanceCategory::query()->where('code', 'POSH')->firstOrFail();
    $this->safety = GrievanceCategory::query()->where('code', 'SAFETY')->firstOrFail();
    $this->run = fn () => $this->processor->run()['grievances'];
    $this->delivered = fn (?User $user = null) => NotificationDelivery::query()->where('event', 'grievance.escalated')->when($user, fn ($q) => $q->where('user_id', $user->id));
});

it('escalates a confidential case level by level to its handlers only, records it on the case, and never repeats a level', function () {
    $this->posh->update(['handler_role_ids' => [$this->icc->id], 'sla_days' => 3, 'first_response_hours' => 24, 'escalation_levels' => [
        ['trigger' => 'first_response', 'after_hours' => 0, 'notify' => ['assignee', 'assignee_manager']],
        ['trigger' => 'resolution', 'after_hours' => 0, 'role_ids' => [$this->icc->id], 'user_ids' => [$this->outsider->id], 'permission' => 'grievance.manage', 'channels' => ['in_app', 'sms']],
        ['trigger' => 'resolution', 'after_hours' => 48, 'notify' => ['assignee']],
    ]]);
    $case = $this->grievances->raise($this->posh, $this->complainant, 'Harassment by Mr Accused', 'What happened in the meeting room', 'high', false, $this->complainant->user);
    $member2 = tenantUser($this->tenant, ['grievance.view']);
    $member2->roles()->attach($this->icc);
    expect($case->assignee_id)->toBe($this->member->id)
        ->and($case->first_response_due_at->toDateTimeString())->toBe('2026-09-22 09:00:00')
        ->and($case->due_on->toDateString())->toBe('2026-09-24');

    $this->travelTo('2026-09-22 08:59:00');
    expect(($this->run)())->toBe(0);

    // Level 1: no first response within 24 hours. The handler is told; the handler's manager is not on the case.
    $this->travelTo('2026-09-22 09:00:00');
    expect(($this->run)())->toBe(1)->and(($this->run)())->toBe(0);
    $case->refresh();
    expect($case->escalation_level)->toBe(1)->and($case->escalated_at->toDateTimeString())->toBe('2026-09-22 09:00:00')
        ->and(($this->delivered)()->pluck('user_id')->all())->toBe([$this->member->id])
        ->and(($this->delivered)($this->boss->user)->exists())->toBeFalse();
    $step = GrievanceTransition::query()->where('grievance_id', $case->id)->where('kind', 'escalation')->sole();
    expect($step->only(['from_value', 'to_value', 'via', 'note', 'actor_id']))->toBe(['from_value' => '0', 'to_value' => '1', 'via' => 'system', 'note' => 'First response overdue', 'actor_id' => null])
        ->and($step->recipient_user_ids)->toBe([$this->member->id]);
    $audit = AuditEvent::query()->where('module', 'grievance')->where('action', 'ESCALATED')->sole();
    expect($audit->metadata)->toMatchArray(['level' => 1, 'trigger' => 'first_response', 'recipient_user_ids' => [$this->member->id], 'left_out' => 1]);

    // The handler answers: the first-response clock stops.
    $this->travelTo('2026-09-22 10:00:00');
    $this->grievances->setStatus($case->refresh(), 'investigating', $this->member, 'Interviews scheduled');
    expect($case->refresh()->first_responded_at->toDateTimeString())->toBe('2026-09-22 10:00:00');

    // Level 2: due on the 24th, so overdue from the 25th. Committee members only: the named outsider and the
    // grievance managers cannot open a confidential case, so they are left out (and counted).
    $this->travelTo('2026-09-24 23:00:00');
    expect(($this->run)())->toBe(0);
    $this->travelTo('2026-09-25 00:30:00');
    expect(($this->run)())->toBe(1)->and($case->refresh()->escalation_level)->toBe(2);
    $told = ($this->delivered)()->where('channel', 'in_app')->where('created_at', '>=', '2026-09-25 00:00:00')->pluck('user_id')->sort()->values()->all();
    expect($told)->toBe(collect([$this->member->id, $member2->id])->sort()->values()->all());
    foreach ([$this->outsider, $this->hrManager, $this->admin, $this->complainant->user, $this->complainantManager->user, $this->boss->user] as $nobody) {
        expect(($this->delivered)($nobody)->exists())->toBeFalse();
    }
    // A channel without a provider is recorded as not sent.
    expect(($this->delivered)()->where('channel', 'sms')->pluck('status')->unique()->all())->toBe(['not_sent']);
    expect(AuditEvent::query()->where('action', 'ESCALATED')->latest('id')->first()->metadata['left_out'])->toBeGreaterThanOrEqual(3);

    // Level 3: 48 hours after the resolution fell overdue, and once only.
    $this->travelTo('2026-09-26 23:59:00');
    expect(($this->run)())->toBe(0);
    $this->travelTo('2026-09-27 00:00:00');
    expect(($this->run)())->toBe(1)->and(($this->run)())->toBe(0);
    $this->travelTo('2026-09-30 00:00:00');
    expect(($this->run)())->toBe(0)
        ->and($case->refresh()->escalation_level)->toBe(3)
        ->and(GrievanceTransition::query()->where('grievance_id', $case->id)->where('kind', 'escalation')->pluck('to_value')->all())->toBe(['1', '2', '3'])
        ->and(AuditEvent::query()->where('module', 'grievance')->where('action', 'ESCALATED')->count())->toBe(3)
        ->and(ServiceDeskReminderLog::query()->where('reminder', 'grievance_escalation')->count())->toBe(3);

    // References only: never the subject, the details or who raised it.
    foreach (($this->delivered)()->get() as $delivery) {
        expect($delivery->subject.' '.$delivery->body)->toContain($case->number)
            ->not->toContain('Harassment')->not->toContain('Accused')->not->toContain('meeting room')
            ->not->toContain($this->complainant->person->first_name);
    }
    expect(($this->delivered)()->first()->subject)->toBe('Grievance case GRV-2026-00001: first response overdue (level 1)');

    // A resolved case escalates no further.
    $this->grievances->resolve($case->refresh(), 'Inquiry completed', $this->member);
    expect(($this->run)())->toBe(0);
});

it('keeps the daily overdue reminder to the handler when a category has no escalation levels', function () {
    $handler = tenantUser($this->tenant, ['grievance.view']);
    $case = $this->grievances->raise($this->safety, $this->complainant, 'Wiring', 'Exposed cable', 'high', false, $this->complainant->user);
    $this->grievances->assign($case, $handler, $this->admin);
    expect($case->refresh()->due_on->toDateString())->toBe('2026-10-05');

    $this->travelTo('2026-10-05 12:00:00');
    expect(($this->run)())->toBe(0);
    $this->travelTo('2026-10-06 08:00:00');
    expect(($this->run)())->toBe(1)->and(($this->run)())->toBe(0);
    $this->travelTo('2026-10-07 08:00:00');
    expect(($this->run)())->toBe(1)
        ->and(($this->delivered)()->pluck('user_id')->unique()->all())->toBe([$handler->id])
        ->and($case->refresh()->escalation_level)->toBe(0)
        ->and(GrievanceTransition::query()->where('kind', 'escalation')->exists())->toBeFalse()
        ->and(ServiceDeskReminderLog::query()->where('reminder', 'grievance_overdue')->count())->toBe(2);
});

it('tells the handler\'s manager and named people about a non-confidential case, and stops once a handler responds', function () {
    $named = tenantUser($this->tenant, ['servicedesk.view']);
    $this->safety->update(['first_response_hours' => 4, 'escalation_levels' => [
        ['trigger' => 'first_response', 'after_hours' => 0, 'notify' => ['assignee_manager']],
        ['trigger' => 'first_response', 'after_hours' => 4, 'user_ids' => [$named->id]],
    ]]);
    $answered = $this->grievances->raise($this->safety, $this->complainant, 'Wiring', 'Exposed cable', 'high', false, $this->complainant->user);
    $waiting = $this->grievances->raise($this->safety, $this->complainant, 'Lights', 'Broken lights', 'medium', false, $this->complainant->user);
    $this->grievances->assign($answered, $this->member, $this->admin);
    $this->grievances->assign($waiting, $this->member, $this->admin);

    $this->travelTo('2026-09-21 11:00:00');
    $this->grievances->addNote($answered->refresh(), $this->member, 'note', 'Electrician booked');
    expect($answered->refresh()->first_responded_at->toDateTimeString())->toBe('2026-09-21 11:00:00');
    // The employee's own message is not a response.
    $this->grievances->addNote($waiting->refresh(), $this->complainant->user, 'employee', 'Any news?');
    expect($waiting->refresh()->first_responded_at)->toBeNull();

    $this->travelTo('2026-09-21 13:00:00');
    expect(($this->run)())->toBe(1);
    $this->travelTo('2026-09-21 17:00:00');
    expect(($this->run)())->toBe(1);
    expect(($this->delivered)()->orderBy('id')->pluck('user_id')->all())->toBe([$this->boss->user->id, $named->id])
        ->and(GrievanceTransition::query()->where('grievance_id', $answered->id)->where('kind', 'escalation')->exists())->toBeFalse()
        ->and($waiting->refresh()->escalation_level)->toBe(2);
});

it('lets tenant rules on grievance events reach only people who may open a confidential case, without the complainant', function () {
    $this->posh->update(['handler_role_ids' => [$this->icc->id], 'sla_days' => 1]);
    $template = NotificationTemplate::create(['key' => 'grv_rule', 'name' => 'Grievance rule', 'subject' => 'Overdue {{ request.number }} for {{ employee.name }}', 'body' => '{{ subject.subject }} {{ subject.details }} {{ employee.manager }}']);
    NotificationRule::create(['name' => 'Overdue grievances', 'event' => 'grievance.escalated', 'channels' => ['in_app'], 'notification_template_id' => $template->id,
        'audience' => [['type' => 'manager'], ['type' => 'subject'], ['type' => 'user', 'user_id' => $this->outsider->id], ['type' => 'role', 'role_id' => $this->icc->id]]]);
    $case = $this->grievances->raise($this->posh, $this->complainant, 'Harassment by Mr Accused', 'Details', 'high', false, $this->complainant->user);

    $this->travelTo('2026-09-23 08:00:00');
    expect(($this->run)())->toBe(1);
    $deliveries = ($this->delivered)()->get();
    expect($deliveries->pluck('user_id')->all())->toBe([$this->member->id])
        ->and(trim($deliveries->first()->subject))->toBe('Overdue '.$case->number.' for')
        ->and($deliveries->first()->body)->not->toContain('Harassment')->not->toContain($this->complainantManager->person->first_name);
});

it('checks escalation levels when a category or an SLA policy is saved', function () {
    $foreign = tenantUser(provisionTenant('Other'), ['grievance.view']);
    actAsTenant($this->tenant);
    $level = fn (array $extra = []) => $extra + ['trigger' => 'resolution', 'after_hours' => 0, 'notify' => ['assignee']];
    $cases = [
        [[['trigger' => 'whenever'] + $level()], 'first response or resolution'],
        [[$level(['notify' => []])], 'who is told'],
        [[$level(), $level()], 'later than the level before'],
        [[$level(['after_hours' => -1])], 'whole number'],
        [[$level(['user_ids' => [$foreign->id]])], 'users of this organisation'],
        [[$level(['permission' => 'grievance.nonsense'])], 'unknown permission'],
        [[$level(['channels' => ['pigeon']])], 'unknown channel'],
        [[$level(['notify' => ['the_ceo']])], 'unknown recipient'],
        [array_fill(0, EscalationLadder::MAX_LEVELS + 1, $level()), 'At most'],
    ];
    foreach ($cases as [$levels, $message]) {
        expect(fn () => $this->safety->refresh()->update(['escalation_levels' => $levels]))->toThrow(RuntimeException::class, $message);
    }
    expect(fn () => ServiceSlaPolicy::query()->create(['code' => 'BAD', 'name' => 'Bad', 'calendar' => 'calendar', 'effective_from' => '2026-01-01',
        'targets' => ['normal' => ['first_response_hours' => 1, 'resolution_hours' => 2]], 'escalation_levels' => [$level(['notify' => []])]]))->toThrow(RuntimeException::class, 'who is told');

    $this->safety->refresh()->update(['escalation_levels' => [$level(['after_hours' => '12', 'user_ids' => [(string) $this->outsider->id], 'channels' => []])]]);
    expect($this->safety->refresh()->escalation_levels)->toBe([['trigger' => 'resolution', 'after_hours' => 12, 'notify' => ['assignee'], 'user_ids' => [$this->outsider->id], 'role_ids' => [], 'permission' => null, 'channels' => ['in_app']]]);
    $this->safety->update(['escalation_levels' => []]);
    expect($this->safety->refresh()->escalationLevels())->toBeNull()
        ->and(AuditEvent::query()->where('entity_type', GrievanceCategory::class)->where('entity_id', (string) $this->safety->id)->where('action', 'UPDATE')->count())->toBe(2);
});

it('configures escalation levels on the category screen (grievance managers only)', function () {
    $this->get(GrievanceCategoryResource::getUrl('index'))->assertOk()->assertSee('Daily reminder');
    $this->safety->update(['escalation_levels' => [['trigger' => 'resolution', 'after_hours' => 0, 'notify' => ['assignee']]]]);
    $this->get(GrievanceCategoryResource::getUrl('index'))->assertOk()->assertSee('1 level');
    $this->actingAs($this->outsider)->get(GrievanceCategoryResource::getUrl('index'))->assertForbidden();
});

it('escalates a request by its SLA policy\'s levels instead of the role, to people who can open it', function () {
    $agent = sdAgent();
    $lead = sdAgent();
    $leads = sdTeam($lead);
    $stranger = tenantUser($this->tenant, ['employee.view']);
    $policy = ServiceSlaPolicy::query()->create(['code' => 'LADDER', 'name' => 'Ladder', 'calendar' => 'calendar', 'effective_from' => '2026-01-01',
        'escalation_role_id' => $leads->id, 'escalation_repeat_hours' => 1, 'max_escalation_level' => 9,
        'targets' => ['normal' => ['first_response_hours' => 4, 'resolution_hours' => 8]],
        'escalation_levels' => [
            ['trigger' => 'first_response', 'after_hours' => 0, 'role_ids' => [$leads->id]],
            ['trigger' => 'resolution', 'after_hours' => 0, 'role_ids' => [$leads->id], 'user_ids' => [$stranger->id]],
        ]]);
    $service = sdApprovedService('LADDER_Q', ['sla_policy_id' => $policy->id, 'assignment' => ['role_id' => sdTeam($agent)->id]]);
    $employee = activeEmployee(null, ['servicedesk.request']);
    $ticket = app(ServiceRequests::class)->submit($service, $employee, $employee->user, [], ['subject' => 'Private wording']);
    $escalated = fn () => NotificationDelivery::query()->where('event', 'servicedesk.ticket.escalated');

    $this->travelTo('2026-09-21 13:05:00');
    expect($this->processor->run()['escalated'])->toBe(1)->and($ticket->refresh()->escalation_level)->toBe(1);
    $this->travelTo('2026-09-21 16:00:00');
    expect($this->processor->run()['escalated'])->toBe(0); // the role's hourly repeat does not apply to a policy with levels
    $this->travelTo('2026-09-21 17:05:00');
    expect($this->processor->run()['escalated'])->toBe(1)->and($this->processor->run()['escalated'])->toBe(0);
    $this->travelTo('2026-09-23 17:00:00');
    expect($this->processor->run()['escalated'])->toBe(0)
        ->and($ticket->refresh()->escalation_level)->toBe(2)
        ->and($escalated()->pluck('user_id')->unique()->all())->toBe([$lead->id])
        ->and($escalated()->where('user_id', $stranger->id)->exists())->toBeFalse()
        ->and($escalated()->pluck('subject')->implode(' '))->not->toContain('Private wording')->toContain('resolution overdue (level 2)');
    $audits = AuditEvent::query()->where('action', 'REQUEST_ESCALATED')->orderBy('id')->get();
    expect($audits->map(fn ($a) => $a->metadata['level'])->all())->toBe([1, 2])
        ->and($audits->last()->metadata)->toMatchArray(['trigger' => 'resolution', 'recipient_user_ids' => [$lead->id], 'left_out' => 1]);
});

it('stops a request\'s first-response level once HR responds', function () {
    $agent = sdAgent();
    $policy = ServiceSlaPolicy::query()->create(['code' => 'FR', 'name' => 'First response', 'calendar' => 'calendar', 'effective_from' => '2026-01-01',
        'targets' => ['normal' => ['first_response_hours' => 4, 'resolution_hours' => 48]],
        'escalation_levels' => [['trigger' => 'first_response', 'after_hours' => 0, 'notify' => ['assignee'], 'user_ids' => [$agent->id]]]]);
    $service = sdApprovedService('FR_Q', ['sla_policy_id' => $policy->id, 'assignment' => ['role_id' => sdTeam($agent)->id]]);
    $employee = activeEmployee(null, ['servicedesk.request']);
    $ticket = app(ServiceRequests::class)->submit($service, $employee, $employee->user);
    $this->travelTo('2026-09-21 12:00:00');
    app(ServiceDesk::class)->acknowledge($ticket->refresh(), $agent);
    $this->travelTo('2026-09-21 14:00:00');
    expect($this->processor->run()['escalated'])->toBe(0)->and($ticket->refresh()->escalation_level)->toBe(0);
});

it('shows the escalation reached and the first-response clock on the case to its handlers only', function () {
    $this->safety->update(['first_response_hours' => 2, 'escalation_levels' => [['trigger' => 'first_response', 'after_hours' => 0, 'notify' => ['assignee']]]]);
    $case = $this->grievances->raise($this->safety, $this->complainant, 'Wiring', 'Exposed cable', 'high', false, $this->complainant->user);
    $this->grievances->assign($case, $this->member, $this->admin);
    $this->travelTo('2026-09-21 11:00:00');
    expect(($this->run)())->toBe(1);

    $this->actingAs($this->member)->get(GrievanceResource::getUrl('view', ['record' => $case]))->assertOk()->assertSee('Escalated')->assertSee('Level 1')->assertSee('First response due');
    $this->actingAs($this->complainant->user)->get(GrievanceResource::getUrl('view', ['record' => $case]))->assertOk()->assertDontSee('Level 1')->assertDontSee('First response due');
});
