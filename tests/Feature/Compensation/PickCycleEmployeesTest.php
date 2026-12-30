<?php

use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Experience\Services\ExperienceNavigation;
use App\Domain\Experience\Services\HomeComposer;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Services\WorkflowEngine;
use App\Filament\Pages\Inbox;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/* Owner, 2026-12-08: on review, tick some of a pay review cycle's employees to approve or reject ("approve all except one"). */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = payrollCompany();
    $this->uploader = tenantUser($this->tenant, ['compensation.cycles', 'compensation.propose', 'compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view', 'task.view']);
    $this->second = tenantUser($this->tenant, ['compensation.review', 'compensation.approve', 'compensation.execute', 'compensation.view', 'task.view', 'task.act']);
    $this->actingAs($this->uploader);
    $this->employees = collect(range(1, 3))->map(function () {
        $employee = employeeWithUser(null, ['task.view']);
        forceLifecycle($employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);

        return $employee;
    });
    app(SettingsRepository::class)->set(CompensationDuties::SETTING, 2);

    $imports = app(SalaryImports::class);
    $path = EmployeeImports::directory().'/'.uniqid().'.csv';
    $rows = $this->employees->map(fn (Employee $e) => "{$e->employee_code},STANDARD,600000,2026-10-01,1600")->implode("\n");
    Storage::disk('local')->put($path, "Employee code,Salary structure,Annual CTC,Effective from,CONV\n{$rows}\n");
    $import = $imports->inspect($imports->register($path, 'consultants.csv', $this->uploader));
    $import = $imports->run($imports->approve($imports->validate($imports->map($import, $import->mapping)), $this->uploader, 'Consultants'), $this->uploader);
    $this->cycle = CompensationCycle::query()->findOrFail($import->options['compensation_cycle_id']);
    $this->id = 'compensation_cycle:'.$this->cycle->id;
    $this->lineOf = fn (Employee $e) => CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $this->cycle->id)->where('employee_id', $e->id)->sole();
    $this->inForce = fn (Employee $e) => (float) EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->active()->where('employee_id', $e->id)->effectiveOn('2026-10-15')->value('ctc_annual');
    $this->actingAs($this->second);
});

it('lists the cycle\'s employees to pick, with their pay before and after', function () {
    $item = app(ApprovalCenter::class)->find($this->second, $this->id);
    $parts = app(ApprovalDecisions::class)->parts($this->second, $item);

    expect($parts)->toHaveCount(3)
        ->and(array_column($parts, 'id'))->toBe($this->employees->map(fn (Employee $e) => (int) ($this->lineOf)($e)->id)->all())
        ->and($parts[0]['label'])->toContain($this->employees[0]->employee_code)
        ->and($parts[0]['detail'])->toContain('6,00,000');
});

it('approves all but one: the one left unticked is rejected and keeps its pay, the rest are executed', function () {
    [$keep, $also, $out] = $this->employees->all();
    $picked = [($this->lineOf)($keep)->id, ($this->lineOf)($also)->id];

    $message = app(ApprovalDecisions::class)->decide($this->second, $this->id, 'approve', null, $picked);

    expect($message)->toStartWith('Reviewed, approved and executed')->toEndWith('1 rejected')
        ->and($this->cycle->refresh()->status)->toBe('executed')
        ->and(($this->inForce)($keep))->toBe(600000.0)
        ->and(($this->inForce)($also))->toBe(600000.0)
        ->and(($this->inForce)($out))->toBe(0.0)
        ->and(($this->lineOf)($out)->status)->toBe('rejected')
        ->and(($this->lineOf)($out)->decision_note)->toBe('Not approved with the rest of '.$this->cycle->code.'.')
        ->and((int) ($this->lineOf)($out)->rejected_by)->toBe($this->second->id);
});

it('rejects only the ticked employees and leaves the rest waiting for a decision', function () {
    $out = $this->employees[1];
    $message = app(ApprovalDecisions::class)->decide($this->second, $this->id, 'reject', 'Wrong CTC', [($this->lineOf)($out)->id]);

    expect($message)->toBe('1 rejected · 2 still waiting')
        ->and($this->cycle->refresh()->status)->toBe('submitted')
        ->and(($this->lineOf)($out)->status)->toBe('rejected')
        ->and(($this->lineOf)($this->employees[0])->status)->toBe('submitted');

    $item = app(ApprovalCenter::class)->find($this->second, $this->id);
    expect($item)->not->toBeNull()->and(app(ApprovalDecisions::class)->parts($this->second, $item))->toHaveCount(2);
});

it('rejects the cycle when every employee is ticked for rejection, and needs a reason and a pick', function () {
    $decisions = app(ApprovalDecisions::class);
    $all = $this->employees->map(fn (Employee $e) => ($this->lineOf)($e)->id)->all();

    expect(fn () => $decisions->decide($this->second, $this->id, 'reject', null, [$all[0]]))->toThrow(InvalidArgumentException::class, 'Add a reason')
        ->and(fn () => $decisions->decide($this->second, $this->id, 'approve', null, []))->toThrow(InvalidArgumentException::class, 'Choose at least one employee.');

    $decisions->decide($this->second, $this->id, 'reject', 'Wrong file', $all);
    expect($this->cycle->refresh()->status)->toBe('rejected');
});

it('never lets the uploader reject their own employees, and refuses a line of another cycle', function () {
    $cycles = app(CompensationCycles::class);
    $line = ($this->lineOf)($this->employees[0])->id;

    expect(fn () => $cycles->leaveOut($this->cycle, $this->uploader, [$line], 'Mine'))->toThrow(CompensationRuleViolation::class, 'preparer')
        ->and(fn () => $cycles->leaveOut($this->cycle, $this->second, [$line, 999999], 'Not here'))->toThrow(CompensationRuleViolation::class, 'no longer waiting')
        ->and(($this->lineOf)($this->employees[0])->status)->toBe('submitted');
});

it('shows the tick list in the Inbox and decides the ticked employees from there', function () {
    $out = $this->employees[2];
    $picked = $this->employees->take(2)->map(fn (Employee $e) => (string) ($this->lineOf)($e)->id)->all();

    Livewire::test(Inbox::class)->call('open', $this->id)
        ->assertSeeHtml('data-approval-parts')->assertSee($out->employee_code)
        ->call('decide', $this->id, 'approve', '', $picked)
        ->assertHasNoErrors();

    expect($this->cycle->refresh()->status)->toBe('executed')->and(($this->lineOf)($out)->status)->toBe('rejected');
});

it('counts a workflow step to do under Task inbox, not as a decision in the Inbox', function () {
    [$nodes, $edges] = linear([['id' => 'todo', 'type' => 'task', 'name' => 'Set up the laptop', 'config' => ['assignee' => ['type' => 'user', 'user_id' => $this->second->id]]]]);
    app(WorkflowEngine::class)->start(publishWorkflow($nodes, $edges, ['name' => 'Joiner set-up']), $this->employees[0], ['trigger' => 'manual']);
    app(ApprovalCenter::class)->forget($this->second);

    expect(app(ApprovalCenter::class)->count($this->second))->toBe(2)
        ->and(app(ApprovalCenter::class)->decisionCount($this->second))->toBe(1);

    $badges = collect(app(ExperienceNavigation::class)->children($this->second, 'work'))->mapWithKeys(fn (array $c) => [$c['label'] => $c['badge'] ?? 0]);
    expect($badges->filter()->all())->toMatchArray(['Inbox' => 1, 'Task inbox' => 1]);

    $home = app(HomeComposer::class)->for($this->second, 'payroll');
    expect($home['decision_count'])->toBe(1)
        ->and(collect($home['brief'])->map(fn (array $p) => $p[0].' '.$p[1])->all())->toContain('1 task is waiting in your Task inbox');
});
