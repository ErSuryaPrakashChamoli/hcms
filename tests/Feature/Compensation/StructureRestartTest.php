<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Services\CompensationStructures;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\SalaryComponent;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Owner, 2026-12-23: the Standard structure was set up in December 2026 as v2 (1 Dec), v3 (2 Dec) and v4 (3 Dec), each
| approved the day before the next, so a pay change dated 1 Dec or 30 Nov read v2's or v1's formulas. The current version
| is put in force from 1 April 2026 instead (humiq:structure:restart); the versions it replaces are archived.
*/

beforeEach(function () {
    $this->travelTo('2026-12-23 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->company = payrollCompany();
    $this->structures = app(CompensationStructures::class);
    $this->standard = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $this->approver = tenantUser($this->tenant, ['compensation.approve']);
    $this->v1 = $this->standard->versions()->sole();
    $special = SalaryComponent::query()->where('code', 'SPECIAL')->firstOrFail();
    $this->v2 = approveStructureVersion('STANDARD', '2026-12-01');
    $this->v3 = approveStructureVersion('STANDARD', '2026-12-02');
    $this->v4 = approveStructureVersion('STANDARD', '2026-12-03', [], ['ctc_mode' => 'ctc', 'balancing_component_id' => $special->id]);
    $this->checksum = fn (SalaryStructureVersion $version) => (fn () => $this->checksum($version))->call($this->structures);
});

it('puts the current version in force from an earlier date and archives the versions no salary needs', function () {
    salariedEmployee(422420, ['task.view'], '2026-10-25');

    // The plan changes nothing.
    $plan = $this->structures->restartFrom($this->standard, '2026-04-01', $this->approver, 'Set up with the wrong start date', apply: false);
    expect($plan['current']->id)->toBe($this->v4->id)->and($plan['from'])->toBe('2026-04-01')->and($plan['was_from'])->toBe('2026-12-03')
        ->and(collect($plan['archive'])->pluck('version')->all())->toBe([1, 2, 3])->and($plan['close'])->toBe([])
        ->and($this->v4->refresh()->effective_from->toDateString())->toBe('2026-12-03')
        ->and($this->structures->versionOn($this->standard, '2026-11-30')->id)->toBe($this->v1->id);

    $this->structures->restartFrom($this->standard, '2026-04-01', $this->approver, 'Set up with the wrong start date');

    $v4 = $this->v4->refresh();
    expect($v4->effective_from->toDateString())->toBe('2026-04-01')->and($v4->effective_to)->toBeNull()->and($v4->status)->toBe('active')
        // Its setup and approval stay; the checksum is the one of the new start.
        ->and($v4->approved_by)->toBe($this->v4->approved_by)->and($v4->checksum)->toBe(($this->checksum)($v4))
        ->and([$this->v1->refresh()->status, $this->v2->refresh()->status, $this->v3->refresh()->status])->toBe(['archived', 'archived', 'archived'])
        ->and(SalaryStructureVersion::query()->count())->toBeGreaterThanOrEqual(4) // archived, never deleted
        ->and($this->structures->versionOn($this->standard, '2026-11-30')->id)->toBe($v4->id)
        ->and($this->structures->versionOn($this->standard, '2026-12-01')->id)->toBe($v4->id)
        ->and($this->structures->versionOn($this->standard, '2026-04-01')->id)->toBe($v4->id)
        ->and($this->structures->versionOn($this->standard, '2026-03-31'))->toBeNull();

    $corrected = AuditEvent::query()->where('entity_type', $v4->getMorphClass())->where('entity_id', (string) $v4->id)->where('action', 'CORRECTED')->sole();
    expect($corrected->reason)->toBe('Set up with the wrong start date')->and($corrected->actor_id)->toBe($this->approver->id)
        ->and(AuditEvent::query()->where('entity_type', $v4->getMorphClass())->where('entity_id', (string) $this->v2->id)->where('action', 'ARCHIVE')->exists())->toBeTrue();

    // Outside the correction an approved version is as closed as before.
    expect(fn () => $v4->update(['effective_from' => '2026-01-01']))->toThrow(CompensationRuleViolation::class, 'Only a draft structure version is edited')
        ->and(fn () => $v4->delete())->toThrow(CompensationRuleViolation::class, 'never deleted');
});

it('ends an earlier version a salary falls in the day before, instead of archiving it', function () {
    salariedEmployee(422420, ['task.view'], '2026-02-01');

    $plan = $this->structures->restartFrom($this->standard, '2026-04-01', $this->approver, 'Set up with the wrong start date');

    expect(collect($plan['archive'])->pluck('version')->all())->toBe([2, 3])->and(collect($plan['close'])->pluck('version')->all())->toBe([1])
        ->and($this->v1->refresh()->status)->toBe('superseded')->and($this->v1->effective_to->toDateString())->toBe('2026-03-31')
        ->and($this->structures->versionOn($this->standard, '2026-03-31')->id)->toBe($this->v1->id)
        ->and($this->structures->versionOn($this->standard, '2026-04-01')->id)->toBe($this->v4->id);
});

it('refuses a closed payroll month, a version waiting, a later date, no reason and no approve permission', function () {
    $restart = fn (string $from, ?object $actor = null, string $reason = 'Wrong start') => $this->structures->restartFrom($this->standard, $from, $actor ?? $this->approver, $reason);

    expect(fn () => $restart('2026-12-03'))->toThrow(CompensationRuleViolation::class, 'already starts on 2026-12-03; the date must be earlier')
        ->and(fn () => $restart('2026-04-01', reason: ' '))->toThrow(CompensationRuleViolation::class, 'needs a reason')
        ->and(fn () => $restart('2026-04-01', tenantUser($this->tenant, ['compensation.configure'])))->toThrow(CompensationRuleViolation::class, 'This needs');

    PayrollRun::query()->create(['company_id' => $this->company->id, 'payroll_period_id' => PayrollPeriod::for($this->company, 2026, 5)->id, 'status' => 'finalized', 'finalized_at' => now(), 'totals' => []]);
    expect(fn () => $restart('2026-04-01'))->toThrow(CompensationRuleViolation::class, 'Payroll is finalized through 2026-05-31')
        ->and($this->v4->refresh()->effective_from->toDateString())->toBe('2026-12-03');

    $draft = $this->structures->newVersion($this->standard, tenantUser($this->tenant, ['compensation.configure']), '2027-01-01');
    expect(fn () => $restart('2026-06-01'))->toThrow(CompensationRuleViolation::class, 'Version 5 is draft: approve or archive it first');

    $this->structures->archive($draft, tenantUser($this->tenant, ['compensation.configure']), 'Not needed');
    expect($restart('2026-06-01')['current']->effective_from->toDateString())->toBe('2026-06-01');
});

it('shows the plan from the server and makes the change only with --apply', function () {
    salariedEmployee(422420, ['task.view'], '2026-10-25');
    $args = ['tenant' => $this->tenant->slug, 'structure' => 'standard', 'from' => '2026-04-01', '--by' => $this->approver->email, '--reason' => 'Set up with the wrong start date'];

    $this->artisan('humiq:structure:restart', $args)
        ->expectsOutputToContain('v4 will be in force from 1 Apr 2026 (it started on 3 Dec 2026).')
        ->expectsOutputToContain('Archived: v1 (')->expectsOutputToContain('Nothing changed: add --apply')->assertSuccessful();
    expect($this->v4->refresh()->effective_from->toDateString())->toBe('2026-12-03');

    $this->artisan('humiq:structure:restart', $args + ['--apply' => true])->expectsOutputToContain('v4 is in force from 1 Apr 2026')->expectsOutputToContain('Done.')->assertSuccessful();
    expect($this->v4->refresh()->effective_from->toDateString())->toBe('2026-04-01');

    $this->artisan('humiq:structure:restart', ['--by' => 'nobody@example.test'] + $args)->expectsOutputToContain('Give --by')->assertFailed();
    $this->artisan('humiq:structure:restart', ['from' => '2026-05-01'] + $args)->expectsOutputToContain('already starts on 2026-04-01')->assertFailed();
});
