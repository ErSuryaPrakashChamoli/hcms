<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Grievance\Models\Grievance;
use App\Domain\Grievance\Models\GrievanceCategory;
use App\Domain\Grievance\Models\GrievanceTransition;
use App\Domain\Grievance\Services\Grievances;
use App\Domain\Identity\Models\Role;
use App\Filament\Resources\Grievances\GrievanceResource;
use App\Filament\Resources\Grievances\Pages\ViewGrievance;
use App\Filament\Resources\Grievances\RelationManagers\HistoryRelationManager;
use Livewire\Livewire;

require_once __DIR__.'/ServiceDeskTestHelpers.php';

/*
 | HCM programme K (2026-12-14): every status, handler, access and escalation change of a grievance is kept in an
 | append-only history (from, to, who, when, note), readable by the case's handlers only on a confidential case.
 */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->grievances = app(Grievances::class);
    $this->icc = Role::factory()->create(['name' => 'Internal Committee']);
    $this->member = tenantUser($this->tenant, ['grievance.view']);
    $this->member->roles()->attach($this->icc);
    $this->outsider = tenantUser($this->tenant, ['grievance.view']);
    $this->hrManager = tenantUser($this->tenant, ['grievance.manage', 'grievance.view']);
    $this->complainant = activeEmployee(null, ['grievance.raise']);
    $this->posh = GrievanceCategory::query()->where('code', 'POSH')->firstOrFail();
    $this->posh->update(['handler_role_ids' => [$this->icc->id]]);
    $this->safety = GrievanceCategory::query()->where('code', 'SAFETY')->firstOrFail();
    $this->rows = fn (Grievance $case, $viewer) => $this->grievances->history($viewer, $case)
        ->map(fn (GrievanceTransition $t) => [$t->kind, $t->from_value ?? $t->fromUser?->name, $t->to_value ?? $t->toUser?->name, $t->actor?->name ?? $t->via, $t->note])->all();
});

it('records every status, handler and access change of a case with who, when and the note given', function () {
    $case = $this->grievances->raise($this->posh, $this->complainant, 'Harassment', 'Details', 'high', false, $this->complainant->user);
    $member2 = tenantUser($this->tenant, ['grievance.view']);
    $member2->roles()->attach($this->icc);
    $viewer = tenantUser($this->tenant, ['grievance.view']);

    $this->travelTo('2026-09-21 10:00:00');
    $this->grievances->assign($case, $member2, $this->member);
    $this->travelTo('2026-09-21 11:00:00');
    $this->grievances->setStatus($case, 'investigating', $member2, 'Interviews scheduled');
    $this->grievances->grantAccess($case, $viewer, 'Legal review', $member2);
    $this->grievances->addNote($case, $member2, 'action', 'Counselling arranged');
    $this->grievances->resolve($case, 'Written warning issued', $member2);
    $this->grievances->close($case, $member2);

    $name = $this->complainant->user->name;
    expect(($this->rows)($case, $member2))->toBe([
        ['status', null, 'submitted', $name, null],
        ['assignment', null, $this->member->name, 'system', null],
        ['status', 'submitted', 'under_review', 'system', null],
        ['assignment', $this->member->name, $member2->name, $this->member->name, null],
        ['status', 'under_review', 'investigating', $member2->name, 'Interviews scheduled'],
        ['access', null, $viewer->name, $member2->name, 'Legal review'],
        ['status', 'investigating', 'action_taken', $member2->name, 'Action recorded on the case file'],
        ['status', 'action_taken', 'resolved', $member2->name, null],
        ['status', 'resolved', 'closed', $member2->name, null],
    ]);
    expect(GrievanceTransition::query()->where('grievance_id', $case->id)->where('to_value', 'investigating')->value('created_at')->toDateTimeString())->toBe('2026-09-21 11:00:00')
        ->and($case->refresh()->first_responded_at->toDateTimeString())->toBe('2026-09-21 11:00:00'); // the first handler action

    // Append-only.
    $row = GrievanceTransition::query()->where('grievance_id', $case->id)->firstOrFail();
    expect(fn () => $row->update(['to_value' => 'closed']))->toThrow(RuntimeException::class, 'append-only')
        ->and(fn () => $row->delete())->toThrow(RuntimeException::class, 'append-only');
    // Each change is also on the audit trail.
    expect(AuditEvent::query()->where('module', 'grievance')->where('entity_id', (string) $case->id)->whereIn('action', ['DELEGATED', 'UPDATE', 'PERMISSION_CHANGED', 'APPROVED'])->count())->toBeGreaterThanOrEqual(5);
});

it('refuses case changes from people who do not handle the case, and records nothing for them', function () {
    $case = $this->grievances->raise($this->posh, $this->complainant, 'Harassment', 'Details', 'high', false, $this->complainant->user);
    $before = GrievanceTransition::query()->count();

    expect(fn () => $this->grievances->setStatus($case, 'investigating', $this->outsider))->toThrow(RuntimeException::class, 'case handler')
        ->and(fn () => $this->grievances->setStatus($case, 'investigating', $this->hrManager))->toThrow(RuntimeException::class, 'case handler') // confidential
        ->and(fn () => $this->grievances->assign($case, $this->outsider, $this->complainant->user))->toThrow(RuntimeException::class, 'case handler')
        ->and(fn () => $this->grievances->resolve($case, 'Done', $this->outsider))->toThrow(RuntimeException::class, 'case handler')
        ->and(fn () => $this->grievances->assign($case, $this->complainant->user, $this->member))->toThrow(RuntimeException::class, 'grievance handler')
        ->and(fn () => $this->grievances->setStatus($case, 'under_review', $this->member))->toThrow(RuntimeException::class, 'already')
        ->and(fn () => $this->grievances->setStatus($case, 'submitted', $this->member))->toThrow(RuntimeException::class, 'submitted');
    expect(GrievanceTransition::query()->count())->toBe($before)->and($case->refresh()->status)->toBe('under_review');
});

it('shows a confidential case\'s history to its handlers only', function () {
    $case = $this->grievances->raise($this->posh, $this->complainant, 'Harassment', 'Details', 'high', false, $this->complainant->user);
    $this->grievances->setStatus($case, 'investigating', $this->member, 'Interviews scheduled');
    $granted = tenantUser($this->tenant, ['grievance.view']);
    $this->grievances->grantAccess($case, $granted, 'Legal review', $this->member);

    expect($this->grievances->historyView($this->member, $case->refresh()))->toBe('full')
        ->and($this->grievances->historyView($granted, $case))->toBe('full')
        ->and($this->grievances->historyView($this->complainant->user, $case))->toBeNull() // confidential: handlers only
        ->and($this->grievances->historyView($this->outsider, $case))->toBeNull()
        ->and($this->grievances->historyView($this->hrManager, $case))->toBeNull()
        ->and($this->grievances->historyView($this->admin, $case))->toBeNull()
        ->and($this->grievances->history($this->complainant->user, $case))->toHaveCount(0)
        ->and($this->grievances->history($this->outsider, $case))->toHaveCount(0)
        ->and($this->grievances->history($this->member, $case))->toHaveCount(5);

    $this->actingAs($this->member);
    expect(HistoryRelationManager::canViewForRecord($case, ViewGrievance::class))->toBeTrue();
    Livewire::test(HistoryRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewGrievance::class])
        ->assertOk()->assertSee('Interviews scheduled')->assertSee('Legal review')->assertSee($granted->name);
    $this->get(GrievanceResource::getUrl('view', ['record' => $case]))->assertOk()->assertSee('Case history');

    $this->actingAs($this->complainant->user);
    expect(HistoryRelationManager::canViewForRecord($case, ViewGrievance::class))->toBeFalse();
    // Even opened directly, the table reads nothing for them.
    Livewire::test(HistoryRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewGrievance::class])
        ->assertDontSee('Interviews scheduled')->assertDontSee('Legal review');
    $this->get(GrievanceResource::getUrl('view', ['record' => $case]))->assertOk()->assertDontSee('Case history');
});

it('shows the employee who raised a non-confidential case its status changes only', function () {
    $handler = tenantUser($this->tenant, ['grievance.view']);
    $case = $this->grievances->raise($this->safety, $this->complainant, 'Wiring', 'Exposed cable', 'high', false, $this->complainant->user);
    $this->grievances->assign($case, $handler, $this->hrManager);
    $this->grievances->setStatus($case, 'investigating', $handler, 'Checking the contractor first');

    expect($this->grievances->historyView($this->complainant->user, $case))->toBe('statuses')
        ->and($this->grievances->history($this->complainant->user, $case)->pluck('kind')->unique()->all())->toBe(['status'])
        ->and($this->grievances->history($this->complainant->user, $case)->pluck('to_value')->all())->toBe(['submitted', 'under_review', 'investigating'])
        ->and($this->grievances->historyView($this->hrManager, $case))->toBe('full'); // non-confidential: grievance managers in scope handle it

    $this->actingAs($this->complainant->user);
    Livewire::test(HistoryRelationManager::class, ['ownerRecord' => $case, 'pageClass' => ViewGrievance::class])
        ->assertOk()->assertSee('Investigating')->assertDontSee('Checking the contractor first')->assertDontSee($handler->name);
});

it('never names an anonymous complainant in the history or the audit trail', function () {
    $this->actingAs($this->complainant->user);
    $case = $this->grievances->raise($this->safety, null, 'Loose wiring', 'Third floor', 'high', true, $this->complainant->user);

    $first = GrievanceTransition::query()->where('grievance_id', $case->id)->orderBy('id')->firstOrFail();
    expect($first->only(['kind', 'to_value', 'actor_id', 'via']))->toBe(['kind' => 'status', 'to_value' => 'submitted', 'actor_id' => null, 'via' => 'anonymous'])
        ->and(AuditEvent::query()->where('entity_type', Grievance::class)->where('entity_id', (string) $case->id)->whereNotNull('actor_id')->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('entity_type', Grievance::class)->where('entity_id', (string) $case->id)->where('action', 'CREATE')->value('source'))->toBe('anonymous')
        ->and($this->grievances->historyView($this->complainant->user, $case))->toBeNull();

    // Later changes on the returned case are audited as usual.
    $this->actingAs($this->hrManager);
    $this->grievances->assign($case, $this->member, $this->hrManager);
    expect(AuditEvent::query()->where('entity_type', Grievance::class)->where('entity_id', (string) $case->id)->where('action', 'UPDATE')->where('actor_id', $this->hrManager->id)->exists())->toBeTrue();
});
