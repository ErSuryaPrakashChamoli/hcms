<?php

use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Models\WorkflowInstance;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
 * HCM programme L4: the joining approval can start by itself when an upcoming joiner is added (Setup → Before joining →
 * Start joining approval). "When HR requests it" stays the default, and a workflow that cannot start never stops the hire.
 */

beforeEach(function () {
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->checker = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = Company::factory()->create(['code' => 'ALPHA']);
    $this->settings = app(SettingsRepository::class);
    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Joining approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    $this->workflow = publishWorkflow($nodes, $edges, ['name' => 'Joining approval', 'subject_type' => Employee::class]);
    $this->settings->set(JoiningReadiness::SETTING_APPROVAL, $this->workflow->id, 'Approve joiners');
});

function approvalStartHire(string $joining, string $first = 'Asha'): Employee
{
    return app(HireEmployeeAction::class)->handle(['first_name' => $first, 'last_name' => 'Rao'], ['joining_date' => $joining], ['company_id' => test()->company->id]);
}

function approvalRuns(Employee $employee)
{
    return WorkflowInstance::query()->where('subject_type', $employee->getMorphClass())->where('subject_id', $employee->id);
}

it('leaves the approval to HR by default', function () {
    $joiner = approvalStartHire('2026-12-21');

    expect(approvalRuns($joiner)->count())->toBe(0)
        ->and(app(JoiningReadiness::class)->canRequestApproval($joiner))->toBeTrue();
});

it('starts the approval when an upcoming joiner is added, once, and never for a direct hire', function () {
    $this->settings->set(JoiningReadiness::SETTING_APPROVAL_START, 'on_create', 'Start on add');

    $joiner = approvalStartHire('2026-12-21');
    $run = approvalRuns($joiner)->sole();
    expect($run->status)->toBe(InstanceStatus::Running)
        ->and($run->started_by ?? $this->hr->id)->toBe($this->hr->id)
        ->and(app(JoiningReadiness::class)->canRequestApproval($joiner))->toBeFalse();

    // Someone who joined today is employed at once: there is nothing to approve.
    $direct = approvalStartHire('2026-12-14', 'Ravi');
    expect(approvalRuns($direct)->count())->toBe(0);
});

it('still adds the joiner when the approval cannot start', function () {
    $this->settings->set(JoiningReadiness::SETTING_APPROVAL_START, 'on_create', 'Start on add');
    $this->workflow->forceFill(['status' => ActiveStatus::Inactive])->save();

    $joiner = approvalStartHire('2026-12-21');

    expect($joiner->exists)->toBeTrue()
        ->and(approvalRuns($joiner)->count())->toBe(0);
});
