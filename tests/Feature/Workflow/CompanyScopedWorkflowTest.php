<?php

use App\Domain\Configuration\Applicability\ApplicabilitySelection;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Organisation\Models\Company;
use App\Domain\Workflow\Models\WorkflowInstance;

require_once __DIR__.'/WorkflowTestHelpers.php';

/*
 * HCM programme (audit checklist): a workflow limited to some companies (Applies to) starts only for their employees;
 * one left for every company starts for all of them.
 */

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->manager = employeeWithUser();
    $this->alpha = Company::factory()->create(['code' => 'ALPHA', 'name' => 'Alpha']);
    $this->beta = Company::factory()->create(['code' => 'BETA', 'name' => 'Beta']);
});

it('starts a company-limited workflow only for that company\'s employees', function () {
    [$nodes, $edges] = linear([['id' => 'welcome', 'type' => 'notification', 'name' => 'Welcome', 'config' => ['audience' => [['type' => 'manager']], 'channels' => ['in_app'], 'subject' => 'New joiner', 'body' => 'Welcome']]]);
    $alphaOnly = publishWorkflow($nodes, $edges, ['name' => 'Alpha onboarding', 'key' => 'alpha_onboarding', 'trigger_event' => 'employee.joined']);
    app(EntityApplicability::class)->apply($alphaOnly, ApplicabilitySelection::single($this->alpha->id), $this->admin);
    $everyone = publishWorkflow($nodes, $edges, ['name' => 'All onboarding', 'key' => 'all_onboarding', 'trigger_event' => 'employee.joined']);

    $hire = fn (Company $company, string $name) => app(HireEmployeeAction::class)->handle(['first_name' => $name, 'last_name' => 'X'], ['joining_date' => '2025-01-01'], ['company_id' => $company->id], $this->manager->id);
    $inAlpha = $hire($this->alpha, 'Asha');
    $inBeta = $hire($this->beta, 'Ravi');

    $keys = fn ($employee) => WorkflowInstance::query()->where('subject_id', $employee->id)->with('workflow')->get()->map(fn ($run) => $run->workflow->key)->sort()->values()->all();
    expect($keys($inAlpha))->toBe(['all_onboarding', 'alpha_onboarding'])
        ->and($keys($inBeta))->toBe(['all_onboarding'])
        ->and(app(EntityApplicability::class)->isExplicit($everyone))->toBeFalse();
});
