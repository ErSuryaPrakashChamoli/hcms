<?php

use App\Domain\Attendance\Models\Shift;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Configuration\Models\Policy;
use App\Domain\Configuration\Models\PolicyAssignmentRule;
use App\Domain\Configuration\Services\Policies;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Requirements\EmploymentRequirements;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Integration\Services\IntegrationMappings;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\EmployeeCategory;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\RecruitmentConnection;
use App\Filament\Resources\CompensationChanges\Pages\ManageCompensationChanges;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Livewire\Compensation\CurrentSalary;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/RecruitmentTestHelpers.php';

/*
 * Hand-over contract 1.2 and 1.3 (docs/api/rms-handover-contract.md §4, §7a): the recruitment system reads the codes it may send,
 * sends them with the offer (and the variable pay and joining bonus), and HR's salary draft starts from exactly those.
 */

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India', 'legal_name' => 'Acme India Pvt Ltd']);
    $this->elsewhere = Company::factory()->create(['code' => 'ELSE', 'name' => 'Elsewhere']);
    Location::factory()->create(['code' => 'BLR', 'name' => 'Bengaluru', 'company_id' => $this->company->id]);
    Location::factory()->create(['code' => 'DXB', 'name' => 'Dubai', 'company_id' => $this->elsewhere->id]);
    $this->department = Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->grade = Grade::factory()->create(['code' => 'G7', 'name' => 'Grade 7']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->structure = SalaryStructure::query()->where('code', 'STANDARD')->sole();
    $this->masters = function (?string $key = null, string $code = 'rms') {
        actAsTenant(null);
        $response = $this->withHeader('X-Api-Key', $key ?? $this->rms['key'])->getJson("/api/v1/integrations/{$code}/masters");
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->send = function (string $eventId, string $type, array $overrides = []) {
        $body = rmsBody($eventId, $type, rmsPayload(array_replace_recursive(['position' => ['location' => null, 'designation' => null, 'employment_type' => null],
            'handover' => ['reference' => 'HO-0001', 'handed_over_at' => '2026-12-18T09:00:00Z', 'preboarding_completed_at' => null]], $overrides)));
        actAsTenant(null);
        $response = $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->draft = function (RecruitmentHandOver $handOver) {
        $this->actingAs(tenantUser($this->tenant, ['*']));

        return Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->mountAction('draftSalary', ['handOver' => $handOver->id]);
    };
});

it('gives the connection the active records of its own companies, by code, with the values already mapped to them', function () {
    app(IntegrationMappings::class)->map($this->rms['system'], 'department', 'Tech', $this->department);
    Grade::factory()->create(['code' => 'OLD', 'name' => 'Retired grade', 'status' => 'inactive']);

    $data = ($this->masters)()->assertOk()->json('data');

    expect(collect($data['company'])->pluck('code')->all())->toBe(['ACME'])
        ->and($data['company'][0]['legal_name'])->toBe('Acme India Pvt Ltd')
        ->and(collect($data['location'])->pluck('code'))->toContain('BLR')->not->toContain('DXB')
        ->and(collect($data['department'])->firstWhere('code', 'ENG'))->toBe(['code' => 'ENG', 'name' => 'Engineering', 'companies' => null, 'aliases' => ['Tech']])
        ->and(collect($data['grade'])->pluck('code'))->toContain('G7')->not->toContain('OLD')
        ->and($data)->toHaveKeys(['designation', 'level', 'employment_type', 'salary_structure', 'generated_at']);
});

it('lists the salary structures a yearly CTC can be split by, with what they apply to and no amount', function () {
    approveStructureVersion('STANDARD', '2027-01-01', attributes: ['grade_ids' => [$this->grade->id]]);

    $structure = collect(($this->masters)()->assertOk()->json('data.salary_structure'))->firstWhere('code', 'STANDARD');

    expect(array_keys($structure))->toBe(['code', 'name', 'companies', 'aliases', 'versions'])
        ->and($structure['versions'])->toHaveCount(2)
        ->and($structure['versions'][0]['applies_to'])->toBe([])
        ->and($structure['versions'][0]['effective_to'])->toBe('2026-12-31')
        ->and($structure['versions'][1])->toBe(['effective_from' => '2027-01-01', 'effective_to' => null, 'currency' => 'INR', 'company' => null,
            'applies_to' => ['grade' => ['G7']], 'other_conditions' => []]);

    // Worked out from component amounts (no CTC to split), for another company only, or retired: not offered.
    $set = fn (array $values) => DB::table('salary_structure_versions')->where('salary_structure_id', $this->structure->id)->update($values);
    $listed = fn () => collect(($this->masters)()->json('data.salary_structure'))->contains('code', 'STANDARD');
    $set(['ctc_mode' => 'components']);
    expect($listed())->toBeFalse();
    $set(['ctc_mode' => 'ctc', 'company_id' => $this->elsewhere->id]);
    expect($listed())->toBeFalse();
    $set(['company_id' => null]);
    $this->structure->update(['status' => 'inactive']);
    expect($listed())->toBeFalse();
});

it('gives the rest of the position, the shifts in use, and what HumIQ needs before someone joins', function () {
    EmployeeCategory::factory()->create(['code' => 'STAFF', 'name' => 'Staff']);
    $shift = ['type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240];
    Shift::create(['name' => 'General', 'code' => 'GEN'] + $shift);
    Shift::create(['name' => 'Flexible', 'code' => 'FLX', 'type' => 'flexible', 'start_time' => null, 'end_time' => null] + $shift);
    Shift::create(['name' => 'Ended', 'code' => 'END', 'effective_to' => '2026-12-17'] + $shift);
    Shift::create(['name' => 'Retired', 'code' => 'RET', 'status' => 'inactive'] + $shift);
    app(SettingsRepository::class)->set(JoiningReadiness::SETTING_SECTIONS, ['personal', 'statutory', 'bank'], 'Before joining');

    $data = ($this->masters)()->assertOk()->json('data');

    expect($data)->toHaveKeys(['business_unit', 'division', 'team', 'employee_category', 'work_mode', 'cost_centre'])
        ->and(collect($data['employee_category'])->firstWhere('code', 'STAFF'))->toBe(['code' => 'STAFF', 'name' => 'Staff', 'companies' => null, 'aliases' => []])
        ->and(collect($data['shift'])->keyBy('code')->only(['GEN', 'FLX', 'END', 'RET'])->all())->toEqual([
            'GEN' => ['code' => 'GEN', 'name' => 'General', 'companies' => null, 'aliases' => [], 'type' => 'fixed', 'start_time' => '09:00', 'end_time' => '18:00', 'full_day_minutes' => 480],
            'FLX' => ['code' => 'FLX', 'name' => 'Flexible', 'companies' => null, 'aliases' => [], 'type' => 'flexible', 'start_time' => null, 'end_time' => null, 'full_day_minutes' => 480]])
        ->and($data['onboarding']['required'])->toBe(['personal', 'statutory'])
        ->and($data['onboarding']['required_position'])->toBe([])
        ->and($data['onboarding']['options'])->toHaveKeys(['salutation', 'gender', 'marital_status', 'family_relation', 'qualification_mode', 'state', 'country', 'blood_group', 'qualification'])
        ->and($data['onboarding']['options']['state']['KA'])->toBe('Karnataka')->and($data['onboarding']['options']['country']['IN'])->toBe('India')
        ->and($data['onboarding']['options']['blood_group'])->toContain('O+');

    // The employment data requirements of a hire, as position fields of the hand-over.
    $policy = Policy::query()->create(['type' => EmploymentRequirements::TYPE, 'name' => 'Hire rules', 'code' => 'EDR']);
    app(Policies::class)->draft($policy, ['required_on_hire' => ['employee_category_id', 'grade_id'], 'required_mode' => 'warn']);
    app(Policies::class)->publish($policy, '2026-01-01');
    PolicyAssignmentRule::query()->create(['policy_type' => EmploymentRequirements::TYPE, 'policy_id' => $policy->id, 'name' => 'Everyone', 'priority' => 100, 'conditions' => []]);
    expect(($this->masters)()->json('data.onboarding.required_position'))->toEqualCanonicalizing(['employee_category', 'grade']);
});

it('keeps a salary structure\'s condition on a newer list by name, as a 1.2 sender reads it', function () {
    $category = EmployeeCategory::factory()->create(['code' => 'STAFF', 'name' => 'Staff']);
    approveStructureVersion('STANDARD', '2027-01-01', attributes: ['applicability' => ['employee_category_id' => [$category->id]]]);

    $versions = collect(($this->masters)()->json('data.salary_structure'))->firstWhere('code', 'STANDARD')['versions'];
    expect($versions[1]['applies_to'])->toBe([])->and($versions[1]['other_conditions'])->toHaveCount(1);
});

it('answers the lists to the connection\'s own key only', function () {
    $other = rmsConnection([$this->company->id], 'handed_over', code: 'rms2');
    ($this->masters)($other['key'])->assertForbidden();
    ($this->masters)(app(ApiKeys::class)->issue('writer', ['integrations.write'])['plaintext'])->assertForbidden();

    $tenantB = provisionTenant('B');
    actAsTenant($tenantB);
    $keyB = app(ApiKeys::class)->issue('B', ['integrations.read'])['plaintext'];
    ($this->masters)($keyB)->assertNotFound();
});

it('places the hire by the codes sent, whatever the names say, and falls back to the name for a code that is gone', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['position' => ['company' => 'Some Trading Name', 'department' => 'Tech', 'grade' => 'Seven',
        'codes' => ['company' => 'ACME', 'department' => 'ENG', 'grade' => 'G7']]])->assertStatus(202);
    $handOver = RecruitmentHandOver::query()->sole();

    expect($handOver->status)->toBe('upcoming')
        ->and($handOver->position_ids)->toMatchArray(['company_id' => $this->company->id, 'department_id' => $this->department->id, 'grade_id' => $this->grade->id])
        ->and($handOver->position['codes'])->toBe(['company' => 'ACME', 'department' => 'ENG', 'grade' => 'G7']);

    $sales = Department::factory()->create(['code' => 'SAL', 'name' => 'Sales']);
    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.revised', ['position' => ['company' => 'Some Trading Name', 'department' => 'Sales', 'grade' => 'Seven',
        'codes' => ['company' => 'ACME', 'department' => 'GONE', 'grade' => 'G7']]])->assertStatus(202);

    expect(InboundEvent::query()->where('external_event_id', 'evt-2')->value('status'))->toBe('succeeded')
        ->and($handOver->refresh()->position_ids['department_id'])->toBe($sales->id)
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(1);
});

it('never lets a code reach a company the connection may not hire into', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['position' => ['company' => 'Acme India', 'codes' => ['company' => 'ELSE']]])->assertStatus(202);

    expect(InboundEvent::query()->sole()->result['rejected'])->toBe('company_not_permitted')->and(Employee::query()->where('source', 'rms')->count())->toBe(0);
});

it('keeps the variable pay and the joining bonus encrypted and out of the audit trail, and refuses more variable pay than CTC', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['ctc' => '1200000.00', 'variable_pay' => '200001.00', 'joining_bonus' => '54321.00']])->assertStatus(202);
    $handOver = RecruitmentHandOver::query()->sole();

    expect($handOver->offered_variable_pay)->toBe('200001.00')->and($handOver->offered_joining_bonus)->toBe('54321.00')
        ->and(DB::table('recruitment_hand_overs')->value('offered_variable_pay'))->not->toContain('200001')
        ->and(DB::table('recruitment_hand_overs')->value('offered_joining_bonus'))->not->toContain('54321')
        ->and(AuditEvent::query()->where('module', 'integration')->get()->toJson())->not->toContain('200001')->not->toContain('54321');

    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.revised', ['offer' => ['ctc' => '100.00', 'variable_pay' => '100.01']]);
    expect(InboundEvent::query()->where('external_event_id', 'evt-2')->sole()->result['rejected'])->toBe('invalid_payload')
        ->and($handOver->refresh()->offered_ctc)->toBe('1200000.00');
});

it('starts HR\'s salary draft from exactly what the recruitment system sent', function () {
    approveStructureVersion('STANDARD', '2026-12-19', attributes: ['grade_ids' => [$this->grade->id]]);
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['ctc' => '1200000.00', 'variable_pay' => '200000.00', 'joining_bonus' => '50000.00', 'salary_template' => 'STANDARD'],
        'position' => ['grade' => 'Grade 7', 'codes' => ['grade' => 'G7']]]);
    $handOver = RecruitmentHandOver::query()->sole();

    ($this->draft)($handOver)
        ->assertActionDataSet(['salary_structure_id' => $this->structure->id, 'ctc_annual' => '1200000.00', 'variable_target_annual' => '200000.00'])
        ->assertMountedActionModalSee('A joining bonus of 50,000.00 was also offered')
        ->assertMountedActionModalDontSee('does not apply to this joiner')
        ->callMountedAction()->assertHasNoErrors();

    $change = CompensationChange::query()->sole();
    expect($change->status)->toBe('draft')->and((float) $change->ctc_annual)->toBe(1200000.0)->and((float) $change->variable_target_annual)->toBe(200000.0)
        ->and($change->salary_structure_id)->toBe($this->structure->id)->and($change->currency)->toBe('INR');
});

it('proposes the structure HumIQ\'s own rules give the joiner when the recruitment system sent none, and refuses too much variable pay', function () {
    ($this->send)('evt-1', 'candidate.handed_over');
    $others = SalaryStructure::query()->where('code', '!=', 'STANDARD')->pluck('id');
    SalaryStructure::query()->whereKey($others)->update(['status' => 'inactive']);

    ($this->draft)(RecruitmentHandOver::query()->sole())->assertActionDataSet(['salary_structure_id' => $this->structure->id, 'variable_target_annual' => null])
        ->setActionData(['variable_target_annual' => 1200001])->callMountedAction()->assertHasActionErrors(['variable_target_annual']);
    expect(CompensationChange::query()->count())->toBe(0);
});

it('says so when the structure chosen in the recruitment system does not apply to the joiner', function () {
    approveStructureVersion('STANDARD', '2026-12-19', attributes: ['grade_ids' => [$this->grade->id]]);
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['salary_template' => 'STANDARD']]);

    ($this->draft)(RecruitmentHandOver::query()->sole())->assertMountedActionModalSee('does not apply to this joiner here');
});

it('follows a revised structure and pay, and tells HR on the joiner\'s timeline without the amounts', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['variable_pay' => '0.00', 'joining_bonus' => '0.00']]);
    $handOver = RecruitmentHandOver::query()->sole();
    expect($handOver->salary_structure_id)->toBeNull()->and($handOver->offered_variable_pay)->toBeNull();

    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.revised', ['offer' => ['ctc' => '1300000.00', 'variable_pay' => '100000.00', 'salary_template' => 'STANDARD']])->assertStatus(202);
    $handOver->refresh();
    $note = EmployeeTimelineEntry::query()->where('title', 'Offered pay changed in RecruitmentEdge')->sole();

    expect($handOver->salary_structure_id)->toBe($this->structure->id)->and($handOver->offered_ctc)->toBe('1300000.00')->and($handOver->offered_variable_pay)->toBe('100000.00')
        ->and($note->toJson())->not->toContain('1300000')->not->toContain('100000');

    // "0.00" takes the variable pay away again; a repeat of the same offer says nothing new.
    $this->travel(1)->minutes();
    ($this->send)('evt-3', 'offer.revised', ['offer' => ['ctc' => '1300000.00', 'variable_pay' => '0.00', 'salary_template' => 'STANDARD']]);
    ($this->send)('evt-4', 'offer.revised', ['offer' => ['ctc' => '1300000.00', 'variable_pay' => '0.00', 'salary_template' => 'STANDARD']]);
    expect((float) $handOver->refresh()->offered_variable_pay)->toBe(0.0)->and(EmployeeTimelineEntry::query()->where('title', 'Offered pay changed in RecruitmentEdge')->count())->toBe(2);
});

it('shows the agreed pay in the employee\'s salary section and assigns the salary from it', function () {
    approveStructureVersion('STANDARD', '2026-12-01', attributes: ['grade_ids' => [$this->grade->id]]);
    ($this->send)('evt-1', 'candidate.handed_over', ['offer' => ['ctc' => '204000.00', 'variable_pay' => '0.00', 'salary_template' => 'STANDARD', 'expected_joining_date' => '2026-12-25'],
        'position' => ['grade' => 'Grade 7', 'codes' => ['grade' => 'G7']]]);
    $employee = Employee::query()->findOrFail(RecruitmentHandOver::query()->sole()->employee_id);
    // HR's own employee code changes nothing: the pay follows the employee, not the code.
    $employee->update(['employee_code' => 'FA0634']);
    $this->actingAs(tenantUser($this->tenant, ['*']));

    $panel = Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee])
        ->assertSee('Annual CTC agreed in RecruitmentEdge')->assertSee('2,04,000')->assertSee('Assigned by itself when they are marked as joined')->assertSee('No salary assigned')->assertDontSee('No salary yet')
        ->mountAction('assignSalary')
        ->assertActionDataSet(['salary_structure_id' => $this->structure->id, 'ctc_annual' => '204000.00', 'variable_target_annual' => null, 'effective_from' => '2026-12-25', 'currency' => 'INR',
            'reason' => 'Offered pay from RecruitmentEdge (offer OFF-0001)']);
    $panel->callMountedAction();

    $change = CompensationChange::query()->sole();
    expect($change->status)->toBe('submitted')->and((float) $change->ctc_annual)->toBe(204000.0)->and($change->salary_structure_id)->toBe($this->structure->id);
    Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee])->assertSee('A salary change is waiting')->assertDontSee('Annual CTC agreed in');
});

it('keeps the agreed pay from somebody who may not see every salary', function () {
    ($this->send)('evt-1', 'candidate.handed_over');
    $employee = Employee::query()->findOrFail(RecruitmentHandOver::query()->sole()->employee_id);
    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'compensation.self']));

    expect(CurrentSalary::canViewForRecord($employee, ViewEmployee::class))->toBeFalse();
});

/** Somebody handed over with ₹2,04,000 a year who joined on 18 December 2026. */
function joinedWithAgreedPay(object $test, array $offer = []): Employee
{
    ($test->send)('evt-1', 'candidate.handed_over', ['offer' => $offer + ['ctc' => '204000.00', 'variable_pay' => '0.00', 'salary_template' => 'STANDARD', 'expected_joining_date' => '2026-12-18']]);
    $employee = Employee::query()->findOrFail(RecruitmentHandOver::query()->sole()->employee_id);
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, '2026-12-18', 'Joined');

    return $employee->refresh();
}

it('assigns the salary approved in recruitment by itself when the person joins, naming nobody here as its approver', function () {
    $employee = joinedWithAgreedPay($this);

    $change = CompensationChange::query()->sole();
    $salary = EmployeeSalaryAssignment::query()->sole();
    expect(RecruitmentHandOver::query()->sole()->status)->toBe('joined')
        ->and($change->only(['status', 'source', 'change_type', 'proposed_by', 'approved_by']))->toBe(['status' => 'effective', 'source' => 'agreed_offer', 'change_type' => 'hire', 'proposed_by' => null, 'approved_by' => null])
        ->and($change->approved_at)->not->toBeNull()
        ->and((int) $salary->employee_id)->toBe((int) $employee->id)->and((float) $salary->ctc_annual)->toBe(204000.0)
        ->and($salary->salary_structure_id)->toBe($this->structure->id)->and($salary->effective_from->toDateString())->toBe('2026-12-18');

    // Once only, and the salary section shows it as any other salary.
    $this->artisan('humiq:recruitment:assign-salaries')->assertSuccessful();
    expect(CompensationChange::query()->count())->toBe(1);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee])->assertSee('2,04,000')->assertDontSee('No salary assigned');
    Livewire::test(ManageCompensationChanges::class)->assertCanSeeTableRecords([$change])->assertSee('Approved in recruitment');
});

it('still lets the person join when the salary cannot be assigned, says why, and assigns it later', function () {
    $this->structure->update(['status' => 'inactive']);
    $employee = joinedWithAgreedPay($this);

    expect($employee->lifecycle_state)->toBe(LifecycleState::Joined)->and(CompensationChange::query()->count())->toBe(0)
        ->and(EmployeeTimelineEntry::query()->where('employee_id', $employee->id)->where('title', 'Salary to assign')->sole()->description)->toContain('The salary structure is not active')->not->toContain('204000');
    $this->actingAs(tenantUser($this->tenant, ['*']));
    Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee])->assertSee('Not assigned by itself');

    $this->structure->update(['status' => 'active']);
    $this->artisan('humiq:recruitment:assign-salaries --dry-run')->expectsOutputToContain('would be assigned')->assertSuccessful();
    expect(EmployeeSalaryAssignment::query()->count())->toBe(0);
    $this->artisan('humiq:recruitment:assign-salaries')->expectsOutputToContain('assigned')->assertSuccessful();
    expect((float) EmployeeSalaryAssignment::query()->sole()->ctc_annual)->toBe(204000.0);
});

it('leaves the salary to HR when the connection does not assign salaries', function () {
    $this->rms['system']->update(['settings' => ['assign_salary' => false] + (array) $this->rms['system']->settings]);
    joinedWithAgreedPay($this);
    $this->artisan('humiq:recruitment:assign-salaries')->assertSuccessful();

    expect(CompensationChange::query()->count())->toBe(0);
});
