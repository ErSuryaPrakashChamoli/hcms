<?php

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Organisation\Models\Department;
use App\Domain\Workflow\Services\WorkflowEngine;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/WorkflowTestHelpers.php';

/*
 | Decision D50: a workflow approval can go to the head of the subject employee's department. A department without a
 | head uses the nearest parent department's head; a head's own request goes to the head above; with nobody, the
 | node's fallback applies. Finance and Department Head are built-in roles.
 */

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->engine = app(WorkflowEngine::class);
    $this->inDepartment = function (Employee $employee, Department $department): Employee {
        DB::table('employee_positions')->where('employee_id', $employee->id)->update(['department_id' => $department->id]);

        return $employee->fresh();
    };
    [$nodes, $edges] = linear([['id' => 'head', 'type' => 'approval', 'name' => 'Department head',
        'config' => ['mode' => 'single', 'approver' => ['type' => 'department_head'], 'fallback' => ['type' => 'user', 'user_id' => $this->hr->id]]]]);
    $this->workflow = publishWorkflow($nodes, $edges);
});

it('sends the approval to the head of the employee\'s department, else of the parent department, never to the head themself', function () {
    $cfo = employeeWithUser();
    $controller = employeeWithUser();
    $finance = Department::factory()->create(['code' => 'FIN', 'name' => 'Finance', 'head_employee_id' => $cfo->id]);
    $accounts = Department::factory()->create(['code' => 'ACC', 'name' => 'Accounts', 'parent_department_id' => $finance->id, 'head_employee_id' => $controller->id]);
    $payables = Department::factory()->create(['code' => 'PAY', 'name' => 'Payables', 'parent_department_id' => $accounts->id]);

    $clerk = ($this->inDepartment)(employeeWithUser(), $payables);
    $controller = ($this->inDepartment)($controller, $accounts);

    expect($this->engine->start($this->workflow, $clerk)->tasks()->sole()->assignee_id)->toBe($controller->user_id)
        ->and($this->engine->start($this->workflow, $controller)->tasks()->sole()->assignee_id)->toBe($cfo->user_id)
        ->and($payables->fresh()->effectiveHead()?->id)->toBe($controller->id);
});

it('uses the node\'s fallback when the department has no head, or the head cannot sign in', function () {
    $ops = Department::factory()->create(['code' => 'OPS', 'name' => 'Operations']);
    $worker = ($this->inDepartment)(employeeWithUser(), $ops);
    expect($this->engine->start($this->workflow, $worker)->tasks()->sole()->assignee_id)->toBe($this->hr->id);

    $head = employeeWithUser();
    $ops->update(['head_employee_id' => $head->id]);
    $head->user->forceFill(['status' => UserStatus::Suspended])->save();
    expect($this->engine->start($this->workflow, $worker)->tasks()->sole()->assignee_id)->toBe($this->hr->id);
});

it('offers the department head as an approver type, and ships Finance and Department Head roles with known permissions', function () {
    expect(config('humiq.workflows.approver_types'))->toHaveKey('department_head')
        ->and(config('humiq.roles.finance.permissions'))->toContain('payroll.payments', 'expense.pay', 'exit.clear')->not->toContain('payroll.*', 'compensation.execute')
        ->and(config('humiq.roles.department-head.permissions'))->toContain('leave.approve', 'employee.team_changes');
    foreach (['finance', 'department-head'] as $role) {
        expect(collect(config("humiq.roles.{$role}.permissions"))->reject(fn (string $key) => app(PermissionRegistry::class)->isKnown($key))->all())->toBe([]);
    }
});
