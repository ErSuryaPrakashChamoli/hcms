<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\EmploymentChangeRequest;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Employment\Services\EmploymentChanges;
use App\Domain\Employment\Services\TransferRequests;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\WorkInbox;
use App\Domain\Experience\Sources\EmploymentChangeApprovalSource;
use App\Domain\Experience\Sources\TransferApprovalSource;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\TaskStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowEngine;
use App\Filament\Pages\MyTeam;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/* HCM programme (capability row B): promotions, transfers and manager changes asked for by a line manager (for a direct
   report) or HR, applied only once approved (Approval Center or a workflow), and the letters drafted when they apply. */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*'], ['name' => 'HR One']);
    $this->approver = tenantUser($this->tenant, ['employee.view', 'employee.position', 'compensation.propose', 'compensation.view', 'task.view', 'task.act'], ['name' => 'HR Two']);
    $this->actingAs($this->hr);
    $teamLead = ['employee.view', 'employee.team_changes', 'task.view', 'task.act'];
    $this->lead = employeeWithUser(null, $teamLead);
    forceLifecycle($this->lead, LifecycleState::Active, ['joining_date' => '2024-01-01']);
    $this->report = employeeWithUser($this->lead);
    forceLifecycle($this->report, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $this->otherLead = employeeWithUser(null, $teamLead);
    forceLifecycle($this->otherLead, LifecycleState::Active, ['joining_date' => '2024-01-01']);
    $this->stranger = employeeWithUser($this->otherLead);
    forceLifecycle($this->stranger, LifecycleState::Active, ['joining_date' => '2025-01-01']);
    $this->senior = Designation::factory()->create(['name' => 'Senior Analyst']);
    $this->principal = Designation::factory()->create(['name' => 'Principal Analyst']);
    $this->changes = app(EmploymentChanges::class);
});

function ecrSet(string $key, mixed $value): void
{
    app(SettingsRepository::class)->set($key, $value, 'employment change test');
}

function ecrDesignationOn(Employee $employee, string $date): ?int
{
    return EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->effectiveOn($date)->orderByDesc('effective_from')->value('designation_id');
}

function ecrManagerOn(Employee $employee, string $date): ?int
{
    return ReportingRelationship::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->where('is_primary', true)->effectiveOn($date)->value('manager_id');
}

it('lets a line manager ask for a promotion for a direct report only, and applies it effective-dated once someone else in HR approves', function () {
    $lead = $this->lead->user;
    $ask = fn (Employee $employee, array $changes = []) => $this->changes->requestPromotion($employee,
        ['effective_date' => '2026-10-01', 'changes' => $changes ?: ['designation_id' => $this->senior->id], 'reason' => 'Ready for more'], $lead);

    // Another manager's team, their own record, a field a manager may not change: refused in the service, nothing saved.
    expect(fn () => $ask($this->stranger))->toThrow(RuntimeException::class, 'only for people in your team')
        ->and(fn () => $ask($this->lead))->toThrow(RuntimeException::class, 'only for people in your team')
        ->and(fn () => $ask($this->report, ['location_id' => 1]))->toThrow(RuntimeException::class, 'Choose what the promotion changes')
        ->and(EmploymentChangeRequest::query()->count())->toBe(0);

    $request = $ask($this->report);
    expect($request->status)->toBe('pending')->and($request->route)->toBe('approval')->and($request->initiated_as)->toBe('manager')
        ->and(ecrDesignationOn($this->report, '2026-10-02'))->toBeNull()
        ->and(fn () => $ask($this->report))->toThrow(RuntimeException::class, 'already waiting')
        ->and(NotificationDelivery::query()->where('user_id', $this->approver->id)->where('event', 'employee.promotion_requested')->exists())->toBeTrue();

    // The manager cannot decide it; the HR approver sees it in the Approval Center and approves it there.
    expect($this->changes->mayDecide($lead, $request))->toBeFalse()
        ->and(fn () => $this->changes->approve($request, $lead))->toThrow(RuntimeException::class, 'cannot decide')
        ->and(app(ApprovalCenter::class)->pending($this->approver)->pluck('type'))->toContain('promotion');
    $item = collect(app(EmploymentChangeApprovalSource::class)->pending($this->approver))->sole();
    app(EmploymentChangeApprovalSource::class)->decide($item, $this->approver, 'approve', 'Well earned');

    $request->refresh();
    expect($request->status)->toBe('approved')->and($request->decided_by)->toBe($this->approver->id)->and($request->open_key)->toBeNull()
        ->and(ecrDesignationOn($this->report, '2026-09-30'))->toBeNull()
        ->and(ecrDesignationOn($this->report, '2026-10-01'))->toBe($this->senior->id)
        ->and(EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->findOrFail($request->employee_position_id)->change_type)->toBe('promotion')
        ->and(EmployeeTimelineEntry::query()->where('employee_id', $this->report->id)->where('title', 'Promotion')->value('description'))->toContain($request->reference())
        ->and(AuditEvent::query()->where('action', AuditAction::Promoted)->where('reason', 'like', '%'.$request->reference().'%')->exists())->toBeTrue()
        ->and(NotificationDelivery::query()->where('user_id', $lead->id)->where('event', 'employee.change_request_approved')->exists())->toBeTrue()
        ->and(app(WorkInbox::class)->for($lead)['waiting']->pluck('key'))->not->toContain('mine-ecr:'.$request->id);
});

it('leaves every record as it was when a manager change is rejected, and applies one that is approved from its date', function () {
    $lead = $this->lead->user;
    $request = $this->changes->requestManagerChange($this->report, ['effective_date' => '2026-10-01', 'new_manager_id' => $this->otherLead->id, 'reason' => 'Moves to the other squad'], $lead);
    expect($request->status)->toBe('pending')
        ->and(app(WorkInbox::class)->for($lead)['waiting']->pluck('key'))->toContain('mine-ecr:'.$request->id)
        ->and(fn () => $this->changes->reject($request, $this->approver, ' '))->toThrow(RuntimeException::class, 'Say why');

    $this->changes->reject($request, $this->approver, 'Not this quarter');
    expect($request->refresh()->status)->toBe('rejected')->and($request->reporting_relationship_id)->toBeNull()
        ->and(ecrManagerOn($this->report, '2026-10-02'))->toBe($this->lead->id)
        ->and(NotificationDelivery::query()->where('user_id', $lead->id)->where('event', 'employee.change_request_rejected')->exists())->toBeTrue()
        ->and(fn () => $this->changes->approve($request, $this->approver))->toThrow(RuntimeException::class, 'no longer waiting');

    $again = $this->changes->requestManagerChange($this->report, ['effective_date' => '2026-10-01', 'new_manager_id' => $this->otherLead->id, 'reason' => 'Next quarter after all'], $lead);
    $this->changes->approve($again, $this->approver);
    expect($again->refresh()->status)->toBe('approved')->and($again->reporting_relationship_id)->not->toBeNull()
        ->and(ecrManagerOn($this->report, '2026-09-30'))->toBe($this->lead->id)
        ->and(ecrManagerOn($this->report, '2026-10-01'))->toBe($this->otherLead->id);
});

it('lets a line manager start a transfer for a direct report, decided through the existing transfer approval', function () {
    $sales = Department::factory()->create(['name' => 'Sales']);
    $lead = $this->lead->user;
    $data = ['effective_date' => '2026-10-01', 'changes' => ['department_id' => $sales->id], 'reason' => 'Sales needs her'];

    expect(fn () => $this->changes->requestTransfer($this->stranger, $data, $lead))->toThrow(RuntimeException::class, 'only for people in your team')
        ->and(fn () => app(TransferRequests::class)->request($this->stranger, '2026-10-01', ['department_id' => $sales->id], null, null, null, $lead))->toThrow(RuntimeException::class, 'cannot request transfers');

    $transfer = $this->changes->requestTransfer($this->report, $data, $lead);
    expect($transfer->status)->toBe('pending')->and($transfer->requested_by)->toBe($lead->id)
        ->and(EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $this->report->id)->effectiveOn('2026-10-02')->value('department_id'))->not->toBe($sales->id)
        ->and(fn () => app(TransferRequests::class)->approve($transfer, null, $lead))->toThrow(RuntimeException::class, 'cannot decide transfers')
        ->and(app(ApprovalCenter::class)->pending($this->approver)->pluck('type'))->toContain('transfer');

    app(TransferRequests::class)->approve($transfer, 'Fine', $this->approver);
    expect($transfer->refresh()->status)->toBe('approved')
        ->and(EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $this->report->id)->effectiveOn('2026-10-01')->value('department_id'))->toBe($sales->id)
        ->and(NotificationDelivery::query()->where('user_id', $lead->id)->where('event', 'employee.change_request_approved')->exists())->toBeTrue();
});

it('lets a published workflow decide promotions and transfers, out of the Approval Center meanwhile', function () {
    $approve = [['id' => 'approve', 'type' => 'approval', 'name' => 'Approve', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->approver->id]]]];
    [$nodes, $edges] = linear($approve);
    publishWorkflow($nodes, $edges, ['trigger_event' => 'employee.promotion_requested', 'subject_type' => null]);
    [$nodes, $edges] = linear($approve);
    publishWorkflow($nodes, $edges, ['trigger_event' => 'employee.transfer_requested', 'subject_type' => null]);
    expect(config('humiq.workflows.trigger_events'))->toHaveKeys(['employee.promotion_requested', 'employee.manager_change_requested', 'employee.transfer_requested'])
        ->and(config('humiq.workflows.subject_types'))->toHaveKeys([EmploymentChangeRequest::class, TransferRequest::class]);
    $engine = app(WorkflowEngine::class);
    $task = fn ($subject) => WorkflowInstance::query()->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->id)->sole()
        ->tasks()->where('status', TaskStatus::Pending)->firstOrFail();

    $promotion = $this->changes->requestPromotion($this->report, ['effective_date' => '2026-10-01', 'changes' => ['designation_id' => $this->senior->id], 'reason' => 'Ready'], $this->lead->user);
    expect($promotion->route)->toBe('workflow')
        ->and(app(EmploymentChangeApprovalSource::class)->pending($this->approver))->toBe([])
        ->and(fn () => $this->changes->approve($promotion, $this->approver))->toThrow(RuntimeException::class, 'workflow decides');
    $engine->completeTask($task($promotion), 'approved', 'Agreed', $this->approver);
    expect($promotion->refresh()->status)->toBe('approved')->and($promotion->route)->toBe('workflow')
        ->and(ecrDesignationOn($this->report, '2026-10-01'))->toBe($this->senior->id);

    // A workflow's rejection ends the request and changes nothing.
    $rejected = $this->changes->requestPromotion($this->stranger, ['effective_date' => '2026-10-01', 'changes' => ['designation_id' => $this->senior->id], 'reason' => 'Ready'], $this->otherLead->user);
    $engine->completeTask($task($rejected), 'rejected', 'Not yet', $this->approver);
    expect($rejected->refresh()->status)->toBe('rejected')->and(ecrDesignationOn($this->stranger, '2026-10-02'))->toBeNull();

    $transfer = $this->changes->requestTransfer($this->report, ['effective_date' => '2026-11-01', 'changes' => ['department_id' => Department::factory()->create()->id], 'reason' => 'Move'], $this->lead->user);
    expect(app(TransferApprovalSource::class)->pending($this->approver))->toBe([])
        ->and(fn () => app(TransferRequests::class)->approve($transfer, null, $this->approver))->toThrow(RuntimeException::class, 'workflow decides');
    $engine->completeTask($task($transfer), 'approved', 'Ok', $this->approver);
    expect($transfer->refresh()->status)->toBe('approved')->and($transfer->reviewed_by)->toBe($this->approver->id);
});

it('applies HR\'s own promotion at once only when the organisation says so, and a manager\'s request still waits', function () {
    $hrAsks = fn (Employee $employee) => $this->changes->requestPromotion($employee, ['effective_date' => '2026-10-01', 'changes' => ['designation_id' => $this->senior->id], 'reason' => 'Promote'], $this->hr);
    expect($this->changes->withoutWorkflow())->toBe('approval')
        ->and($hrAsks($this->stranger)->status)->toBe('pending');

    ecrSet('employee.changes.without_workflow', 'direct_for_hr');
    $direct = $hrAsks($this->report);
    expect($direct->status)->toBe('approved')->and($direct->route)->toBe('direct')->and($direct->initiated_as)->toBe('hr')
        ->and(ecrDesignationOn($this->report, '2026-10-01'))->toBe($this->senior->id);

    $managers = $this->changes->requestManagerChange($this->report, ['effective_date' => '2026-10-01', 'new_manager_id' => $this->otherLead->id, 'reason' => 'Swap'], $this->lead->user);
    expect($managers->status)->toBe('pending')->and(ecrManagerOn($this->report, '2026-10-02'))->toBe($this->lead->id);
});

it('sends a promotion from Transfer / promote and from My team as a request, never applied at once', function () {
    Filament::getPanel('admin')->boot();

    Livewire::test(ViewEmployee::class, ['record' => $this->report->getRouteKey()])
        ->callAction('assignPosition', data: ['change_type' => 'promotion', 'effective_from' => '2026-10-01', 'designation_id' => $this->senior->id, 'audit_reason' => 'Promoted'])
        ->assertHasNoActionErrors();
    $fromHr = EmploymentChangeRequest::query()->where('employee_id', $this->report->id)->sole();
    expect($fromHr->status)->toBe('pending')->and($fromHr->initiated_as)->toBe('hr')->and($fromHr->changes)->toMatchArray(['designation_id' => $this->senior->id])
        ->and(ecrDesignationOn($this->report, '2026-10-02'))->toBeNull();

    $this->actingAs($this->lead->user);
    $this->get(MyTeam::getUrl())->assertOk();
    Livewire::test(MyTeam::class)
        ->assertActionVisible(TestAction::make('requestEmploymentChange')->table($this->report))
        ->callAction(TestAction::make('requestEmploymentChange')->table($this->report), ['kind' => 'manager_change', 'effective_date' => '2026-10-01',
            'new_manager_id' => $this->otherLead->id, 'pay_mode' => 'none', 'reason' => 'Moves squads'])
        ->assertHasNoActionErrors();
    $fromManager = EmploymentChangeRequest::query()->where('kind', 'manager_change')->sole();
    expect($fromManager->status)->toBe('pending')->and($fromManager->initiated_as)->toBe('manager')->and($fromManager->requested_by)->toBe($this->lead->user_id)
        ->and(ecrManagerOn($this->report, '2026-10-02'))->toBe($this->lead->id);
    $this->get(MyTeam::getUrl())->assertOk()->assertSee('Change requests')->assertSee('Manager change');
});

it('drafts the promotion and salary revision letters only when the settings are on, never issued', function () {
    syncComplianceRules();
    payrollCompany();
    $employee = salariedEmployee(600000, ['task.view'], '2025-01-01', ['CONV' => 1600], $this->lead);
    LetterTemplate::create(['name' => 'Promotion', 'code' => 'PROMO', 'type' => 'promotion', 'format' => LetterTemplate::HTML, 'requires_approval' => false,
        'subject' => 'Promotion', 'body' => '<p>{{ employee.name }} becomes {{ promotion.designation }} from {{ promotion.effective_date }}.</p>']);
    LetterTemplate::create(['name' => 'Increment', 'code' => 'INCR', 'type' => 'increment', 'format' => LetterTemplate::HTML, 'requires_approval' => false,
        'subject' => 'Salary revision', 'body' => '<p>Your CTC is {{ salary.ctc.annual }} a year (was {{ revision.previous_ctc_annual }}).</p>']);
    $promote = fn (string $from, Designation $to) => $this->changes->approve($this->changes->requestPromotion($employee,
        ['effective_date' => $from, 'changes' => ['designation_id' => $to->id], 'reason' => 'Promote', 'pay' => ['ctc_mode' => 'percent', 'increase_percent' => 10]], $this->lead->user), $this->approver);
    $execute = function (int $changeId) {
        $actors = compensationActors();
        $changes = app(CompensationChanges::class);
        $change = CompensationChange::query()->withoutGlobalScope(AccessScope::class)->findOrFail($changeId);
        expect($change->status)->toBe('submitted')->and($change->change_type)->toBe('promotion')->and($change->proposed_by)->toBe($this->approver->id);
        $changes->review($change, $actors['reviewer']);
        $changes->approve($change, $actors['approver']);
        $changes->schedule($change, $actors['executor']);
    };

    // Off (the default): the promotion and its pay change apply, no letter is drafted.
    $first = $promote('2026-10-01', $this->senior);
    $execute($first->compensation_change_id);
    expect(Letter::query()->count())->toBe(0);

    ecrSet('letters.draft_on_promotion', true);
    ecrSet('letters.draft_on_salary_revision', true);
    $second = $promote('2026-11-01', $this->principal);
    $promotionLetter = Letter::query()->where('process', 'promotion')->sole();
    expect($promotionLetter->employee_id)->toBe($employee->id)->and($promotionLetter->body)->toContain('Principal Analyst')
        ->and($promotionLetter->issued_at)->toBeNull()->and($promotionLetter->status)->not->toBe('issued')
        ->and($promotionLetter->source_id)->toBe($second->employee_position_id);

    $execute($second->compensation_change_id);
    $revision = Letter::query()->where('process', 'salary_revision')->sole();
    expect($revision->body)->toContain('726,000.00')->toContain('660,000.00')
        ->and($revision->issued_at)->toBeNull()
        ->and(Letter::query()->count())->toBe(2);
});
