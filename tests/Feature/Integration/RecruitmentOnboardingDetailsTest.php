<?php

use App\Domain\Attendance\Models\Shift;
use App\Domain\Attendance\Models\WorkSchedule;
use App\Domain\Attendance\Models\WorkScheduleAssignment;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentDetails;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\InboundEvents;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\CostCentre;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\EmployeeCategory;
use App\Domain\Organisation\Models\WorkMode;
use App\Domain\People\Models\PersonQualification;
use App\Filament\Pages\RecruitmentConnection;
use App\Filament\Pages\UpcomingJoiners;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/RecruitmentTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/*
 * Hand-over contract 1.3 (docs/api/rms-handover-contract.md §4a): the whole planned position with the shift, the candidate's own
 * details filed on the joiner's profile (HR's corrections win), the notice to HR and "Details from recruitment".
 * Every identifier here is made up.
 */

const ROD_PAN = 'ABCDE1234F';
const ROD_AADHAAR = '123456789012';

/** Everything a candidate can give through the preboarding link. */
function rodDetails(array $overrides = []): array
{
    return array_replace([
        'personal' => ['salutation' => 'ms', 'marital_status' => 'married', 'nationality' => 'Indian', 'blood_group' => 'O+', 'is_fresher' => false],
        'address' => [['type' => 'current', 'address_line_1' => '12 Test Street', 'city' => 'Bengaluru', 'state_code' => 'KA', 'postal_code' => '560001', 'country_code' => 'IN'],
            ['type' => 'permanent', 'address_line_1' => '7 Sample Road', 'city' => 'Pune', 'state_code' => 'MH', 'postal_code' => '411001', 'country_code' => 'IN']],
        'emergency_contact' => [['name' => 'Kiran Verma', 'relation' => 'spouse', 'phone' => '+91 98100 00002']],
        'family' => [['name' => 'Kiran Verma', 'relation' => 'spouse', 'date_of_birth' => '1994-05-06', 'gender' => 'male', 'is_dependent' => true, 'occupation' => 'Teacher']],
        'education' => [['qualification' => 'B.Tech', 'specialisation' => 'Computer Science', 'institution' => 'Sample Institute', 'year_started' => 2014, 'year_of_completion' => 2018, 'grade_or_score' => '8.1', 'mode' => 'full_time', 'is_highest' => true]],
        'previous_employment' => [['employer' => 'Example Systems', 'designation' => 'Engineer', 'from_date' => '2018-07-01', 'to_date' => '2026-11-30', 'reason_for_leaving' => 'Growth']],
        'statutory' => ['pan' => 'abcde1234f', 'aadhaar_reference' => '1234 5678 9012', 'uan' => '100200300400'],
    ], $overrides);
}

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->send = function (string $eventId, array $overrides = [], string $type = 'candidate.handed_over', ?string $occurredAt = null) {
        $data = rmsPayload(['position' => array_replace(['location' => null, 'designation' => null, 'employment_type' => null], $overrides['position'] ?? []),
            'handover' => ['reference' => 'HO-0001', 'handed_over_at' => '2026-12-18T09:00:00Z', 'preboarding_completed_at' => '2026-12-17T09:00:00Z']] + $overrides);
        $body = rmsBody($eventId, $type, $data, $occurredAt);
        actAsTenant(null);
        $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body)->assertStatus(202);
        $this->flushHeaders();
        actAsTenant($this->tenant);
        $this->travel(1)->minutes();

        return InboundEvent::query()->where('external_event_id', $eventId)->sole();
    };
    $this->joiner = fn (): Employee => Employee::query()->where('source', 'rms')->latest('id')->firstOrFail();
    $this->statutory = fn (): ?EmployeeStatutoryDetail => EmployeeStatutoryDetail::query()->where('employee_id', ($this->joiner)()->id)->first();
});

it('files everything the candidate gave on the joiner\'s profile, so every section HumIQ asks for is filled', function () {
    $event = ($this->send)('evt-1', ['candidate' => ['date_of_birth' => '1995-03-04', 'gender' => 'female'], 'onboarding' => rodDetails()]);
    $employee = ($this->joiner)();
    $person = $employee->person;

    expect($event->status)->toBe('succeeded', (string) $event->last_error)
        ->and($event->result['details_filed'])->toBe(['personal', 'address', 'emergency_contact', 'family', 'education', 'previous_employment', 'statutory'])
        ->and(collect(['personal', 'address', 'emergency_contact', 'family', 'education', 'previous_employment', 'statutory'])->reject(fn ($s) => ProfileSections::filled($employee, $s))->all())->toBe([])
        ->and($person->only(['salutation', 'marital_status', 'nationality', 'blood_group']))->toBe(['salutation' => 'ms', 'marital_status' => 'married', 'nationality' => 'Indian', 'blood_group' => 'O+'])
        ->and($person->addresses()->orderBy('id')->pluck('city', 'type')->all())->toBe(['current' => 'Bengaluru', 'permanent' => 'Pune'])
        ->and($person->emergencyContacts()->sole()->only(['name', 'relation', 'priority']))->toBe(['name' => 'Kiran Verma', 'relation' => 'Spouse', 'priority' => 1])
        ->and($person->familyMembers()->sole()->is_dependent)->toBeTrue()
        ->and($person->qualifications()->sole()->only(['qualification', 'year_of_completion', 'is_highest', 'is_verified']))->toBe(['qualification' => 'B.Tech', 'year_of_completion' => 2018, 'is_highest' => true, 'is_verified' => false])
        ->and($person->experiences()->sole()->employer)->toBe('Example Systems')
        ->and(($this->statutory)()->only(['pan', 'aadhaar_reference', 'uan']))->toBe(['pan' => ROD_PAN, 'aadhaar_reference' => ROD_AADHAAR, 'uan' => '100200300400']);
});

it('keeps the statutory numbers out of the audit trail, the timeline, the notice and the plain column', function () {
    ($this->send)('evt-1', ['onboarding' => rodDetails()]);

    $texts = json_encode([AuditEvent::query()->with('fieldChanges')->get()->toArray(), EmployeeTimelineEntry::query()->get()->toArray(), NotificationDelivery::query()->get()->toArray(),
        InboundEvent::query()->sole()->result, DB::table('recruitment_hand_overs')->get()]);
    expect($texts)->not->toContain(ROD_PAN)->not->toContain(strtolower(ROD_PAN))->not->toContain(ROD_AADHAAR)->not->toContain('1234 5678 9012')->not->toContain('100200300400');
});

it('places the whole planned position, notes an unknown shift and never holds the joiner for it', function () {
    $category = EmployeeCategory::factory()->create(['code' => 'STAFF', 'name' => 'Staff']);
    $mode = WorkMode::factory()->create(['code' => 'FLD', 'name' => 'Field work']);
    $cost = CostCentre::factory()->create(['code' => 'CC1', 'name' => 'Product', 'company_id' => $this->company->id]);
    $event = ($this->send)('evt-1', ['position' => ['employee_category' => 'Permanent staff', 'work_mode' => 'Field work', 'cost_centre' => 'Product', 'shift' => 'Moonlight',
        'codes' => ['employee_category' => 'STAFF', 'cost_centre' => 'CC1']]]);

    expect($event->status)->toBe('succeeded', json_encode($event->review))
        ->and(($this->joiner)()->positions()->sole()->only(['employee_category_id', 'work_mode_id', 'cost_centre_id']))
        ->toBe(['employee_category_id' => $category->id, 'work_mode_id' => $mode->id, 'cost_centre_id' => $cost->id])
        ->and($event->result['notes'])->toBe(["Shift 'Moonlight' is not a shift here; HR assigns their work schedule."]);

    $remote = WorkMode::factory()->create(['code' => 'SHP', 'name' => 'On the ship']);
    ($this->send)('evt-2', ['position' => ['work_mode' => 'On the ship']], 'offer.revised');
    expect(($this->joiner)()->positions()->sole()->work_mode_id)->toBe($remote->id);
});

it('works as before for a sender that knows nothing of the new fields', function () {
    $event = ($this->send)('evt-1');

    expect($event->status)->toBe('succeeded')->and($event->result)->not->toHaveKeys(['details_filed', 'details_kept'])
        ->and(($this->statutory)())->toBeNull()->and(($this->joiner)()->person->addresses()->count())->toBe(0)
        ->and(RecruitmentHandOver::query()->sole()->onboarding)->toHaveKeys(['candidate'])->not->toHaveKey('personal');
});

it('refuses a malformed value by its name, never repeating it, and creates nobody', function (array $onboarding, string $field, string $value) {
    $event = ($this->send)('evt-1', ['onboarding' => $onboarding]);

    expect($event->result['rejected'])->toBe('invalid_payload')
        ->and($event->last_error)->toContain($field)->not->toContain($value)
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(0);
})->with([
    'a PAN' => [['statutory' => ['pan' => 'NOTAPAN']], 'onboarding.statutory.pan', 'NOTAPAN'],
    'an unknown relation' => [['family' => [['name' => 'A', 'relation' => 'spouse'], ['name' => 'B', 'relation' => 'neighbour']]], 'onboarding.family.1.relation', 'neighbour'],
    'a date' => [['previous_employment' => [['employer' => 'X', 'from_date' => '01/02/2020']]], 'onboarding.previous_employment.0.from_date', '01/02/2020'],
    'a missing line' => [['address' => [['type' => 'current', 'country_code' => 'IN', 'city' => 'Nowhere']]], 'onboarding.address.0.address_line_1', 'Nowhere'],
    'a fresher who worked' => [['personal' => ['is_fresher' => true], 'previous_employment' => [['employer' => 'Example Systems', 'from_date' => '2020-01-01']]], 'onboarding.previous_employment', 'Example Systems'],
    'too many rows' => [['family' => array_fill(0, 21, ['name' => 'Someone', 'relation' => 'other'])], 'onboarding.family', 'Someone'],
]);

it('takes a marked fresher as answered, and follows when the candidate has worked after all', function () {
    ($this->send)('evt-1', ['onboarding' => ['personal' => ['is_fresher' => true]]]);
    $employee = ($this->joiner)();
    expect($employee->person->is_fresher)->toBeTrue()->and(ProfileSections::filled($employee, 'previous_employment'))->toBeTrue();

    ($this->send)('evt-2', ['onboarding' => ['personal' => ['is_fresher' => false], 'previous_employment' => [['employer' => 'Example Systems', 'from_date' => '2020-01-01']]]], 'candidate.updated');
    expect($employee->person->refresh()->is_fresher)->toBeFalse()->and($employee->person->experiences()->sole()->employer)->toBe('Example Systems');

    ($this->send)('evt-3', ['onboarding' => ['personal' => ['is_fresher' => true]]], 'candidate.updated');
    expect($employee->person->refresh()->is_fresher)->toBeTrue()->and($employee->person->experiences()->count())->toBe(0);
});

it('follows a change from recruitment in place, and an absent section or field clears nothing', function () {
    ($this->send)('evt-1', ['onboarding' => rodDetails()]);
    $person = ($this->joiner)()->person;
    $first = $person->addresses()->orderBy('id')->value('id');

    ($this->send)('evt-2', ['onboarding' => ['personal' => ['marital_status' => 'single'], 'address' => [['type' => 'current', 'address_line_1' => '99 New Street', 'country_code' => 'IN']],
        'education' => [['qualification' => 'MBA', 'year_of_completion' => 2020]]]], 'candidate.updated');

    expect($person->refresh()->only(['marital_status', 'nationality']))->toBe(['marital_status' => 'single', 'nationality' => 'Indian'])
        ->and($person->addresses()->sole()->only(['id', 'address_line_1', 'city']))->toBe(['id' => $first, 'address_line_1' => '99 New Street', 'city' => null])
        ->and($person->qualifications()->sole()->only(['qualification', 'specialisation', 'is_highest']))->toBe(['qualification' => 'MBA', 'specialisation' => null, 'is_highest' => false])
        ->and($person->familyMembers()->count())->toBe(1)->and(($this->statutory)()->pan)->toBe(ROD_PAN);
});

it('never overwrites what HR corrected, however often recruitment repeats itself, until recruitment really changes it', function () {
    ($this->send)('evt-1', ['onboarding' => rodDetails()]);
    $person = ($this->joiner)()->person;
    $person->update(['nationality' => 'Nepali', 'last_name' => 'Verma-Rao']);
    $person->qualifications()->sole()->update(['is_verified' => true]);
    ($this->statutory)()->update(['pan' => 'ZZZZZ9999Z']);

    $event = ($this->send)('evt-2', ['onboarding' => rodDetails(['education' => [['qualification' => 'Diploma']]])]);
    expect($event->status)->toBe('succeeded')->and($event->result['details_kept'])->toBe(['education'])
        ->and($person->refresh()->only(['nationality', 'last_name']))->toBe(['nationality' => 'Nepali', 'last_name' => 'Verma-Rao'])
        ->and(PersonQualification::query()->sole()->qualification)->toBe('B.Tech')
        ->and(($this->statutory)()->pan)->toBe('ZZZZZ9999Z')
        ->and(EmployeeTimelineEntry::query()->where('title', 'Details received from RecruitmentEdge')->latest('id')->value('description'))->toContain('Recorded here already and not changed');

    ($this->send)('evt-3', ['onboarding' => rodDetails(['statutory' => ['pan' => 'FGHIJ5678K']])], 'candidate.updated');
    expect(($this->statutory)()->pan)->toBe('FGHIJ5678K')->and(($this->statutory)()->uan)->toBe('100200300400');
});

it('does not let an older event overwrite a newer one', function () {
    ($this->send)('evt-1', ['onboarding' => rodDetails()]);
    ($this->send)('evt-2', ['onboarding' => ['personal' => ['nationality' => 'Nepali'], 'emergency_contact' => [['name' => 'Old Contact', 'phone' => '+91 98100 00009']]]], 'candidate.updated', '2026-12-17T10:00:00Z');

    $person = ($this->joiner)()->person;
    expect($person->nationality)->toBe('Indian')->and($person->emergencyContacts()->sole()->name)->toBe('Kiran Verma');
});

it('asks HR when the PAN belongs to an earlier employee, and only keeps the details beside their record once linked', function () {
    $earlier = activeEmployee();
    EmployeeStatutoryDetail::create(['employee_id' => $earlier->id, 'pan' => ROD_PAN]);
    forceLifecycle($earlier, LifecycleState::Exited, ['exit_date' => '2026-06-30']);
    $hr = tenantUser($this->tenant, ['integration.view', 'integration.manage']);

    $event = ($this->send)('evt-1', ['onboarding' => rodDetails()]);
    expect($event->status)->toBe('needs_review')->and($event->review[0]['kind'])->toBe('returning_employee')->and(json_encode($event->review))->not->toContain(ROD_PAN);
    // The people who answer it are told that it waits.
    $waiting = NotificationDelivery::query()->where('event', 'employee.recruitment_hand_over_waiting')->where('user_id', $hr->id)->where('channel', 'in_app')->sole();
    expect($waiting->subject)->toBe('Hand-over waiting for an answer: Asha Verma')->and($waiting->body)->toContain('APP-0001')->not->toContain(ROD_PAN);

    app(InboundEvents::class)->answer($event, ['returning' => 'link:'.$earlier->id], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Same person');
    $handOver = RecruitmentHandOver::query()->sole();
    expect($handOver->returning)->toBeTrue()->and($handOver->onboarding['personal']['nationality'])->toBe('Indian')
        ->and($earlier->person->refresh()->nationality)->not->toBe('Indian')->and($earlier->person->addresses()->count())->toBe(0);

    ($this->send)('evt-2', ['onboarding' => ['personal' => ['nationality' => 'Nepali']]], 'candidate.updated');
    expect($handOver->refresh()->onboarding['personal']['nationality'])->toBe('Nepali')->and($earlier->person->addresses()->count())->toBe(0);
});

it('tells the people who bring joiners in, in HumIQ and by e-mail, and nobody who may not see this joiner', function () {
    $hr = tenantUser($this->tenant, ['employee.view', 'employee.lifecycle']);
    $viewer = tenantUser($this->tenant, ['employee.view']);
    $elsewhere = tenantUser($this->tenant, ['employee.view', 'employee.lifecycle']);
    $other = Company::factory()->create(['code' => 'ELSE', 'name' => 'Elsewhere']);
    app(AccessScopes::class)->assign($elsewhere, ['company' => [$other->id]]);
    Shift::create(['name' => 'General', 'code' => 'GEN', 'type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240]);

    ($this->send)('evt-1', ['position' => ['department' => 'Engineering', 'shift' => 'General'], 'onboarding' => rodDetails()]);
    $told = NotificationDelivery::query()->where('event', 'employee.recruitment_handed_over')->get();
    $message = $told->where('user_id', $hr->id)->where('channel', 'in_app')->sole();

    expect($told->pluck('user_id')->unique()->all())->toContain($hr->id)->not->toContain($viewer->id)->not->toContain($elsewhere->id)
        ->and($told->where('user_id', $hr->id)->pluck('channel')->sort()->values()->all())->toBe(['email', 'in_app'])
        ->and($message->subject)->toBe('New joiner handed over: Asha Verma')
        ->and($message->body)->toContain('Department: Engineering')->toContain('Shift: General (09:00–18:00)')->toContain('Details received: ')->toContain('Joining date: 07 Jan 2027')
        ->not->toContain(ROD_PAN)->not->toContain('1200000');

    ($this->send)('evt-2', ['position' => ['department' => 'Engineering', 'shift' => 'General'], 'onboarding' => rodDetails()]);
    expect(NotificationDelivery::query()->where('user_id', $hr->id)->where('channel', 'in_app')->latest('id')->value('subject'))->toBe('Handed over again: Asha Verma');
});

it('names the shift with its hours once, and what was sent only when it differs', function (string $name, string $sent, string $shown) {
    Shift::create(['name' => $name, 'code' => 'GEN', 'type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240]);
    ($this->send)('evt-1', ['position' => ['shift' => $sent, 'codes' => ['shift' => 'GEN']]]);

    expect(app(RecruitmentDetails::class)->employment(RecruitmentHandOver::query()->sole(), null)['Shift'])->toBe($shown);
})->with([
    'hours added' => ['General', 'General', 'General (09:00–18:00)'],
    'hours already in the name' => ['General (09:00–18:00)', 'General', 'General (09:00–18:00)'],
    'sent under another name' => ['General', 'Day', 'General (09:00–18:00) (sent as Day)'],
]);

it('shows everything received in one place, with statutory numbers whole for those who may see them and for nobody else', function () {
    ($this->send)('evt-1', ['onboarding' => rodDetails()]);
    $employee = ($this->joiner)();
    Filament::getPanel('admin')->boot();

    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'employee.lifecycle']));
    Livewire::test(UpcomingJoiners::class)->assertTableActionVisible('detailsFromRecruitment', $employee)->mountTableAction('detailsFromRecruitment', $employee)
        ->assertMountedActionModalSee(['Sample Institute', 'Kiran Verma', 'Karnataka', 'HO-0001', 'Received'])
        ->assertMountedActionModalDontSee(['234F', ROD_AADHAAR, '12,00,000', '1200000']);
    expect(AuditEvent::query()->where('action', AuditAction::View)->where('reason', 'recruitment_details')->count())->toBe(0);

    $this->actingAs(tenantUser($this->tenant, ['employee.*', 'compensation.view', 'integration.view', 'company.view'], ['timezone' => 'Asia/Kolkata']));
    Livewire::test(ViewEmployee::class, ['record' => $employee->id])->mountAction('detailsFromRecruitment')
        ->assertMountedActionModalSee([ROD_PAN, ROD_AADHAAR, '100200300400', '₹12,00,000', '18 Dec 2026, 14:30 IST'])->assertMountedActionModalDontSee('•••');
    expect(AuditEvent::query()->where('action', AuditAction::View)->where('reason', 'recruitment_details')->count())->toBe(1);

    Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->mountAction('handOverDetails', ['handOver' => RecruitmentHandOver::query()->value('id')])
        ->assertMountedActionModalSee('Sample Institute');

    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'integration.view', 'company.view']));
    Livewire::test(ViewEmployee::class, ['record' => $employee->id])->assertActionHidden('detailsFromRecruitment');
});

it('turns the shift into a work schedule on the joining day when only one schedule works it, and drops the copy of the details', function (int $schedules) {
    $shift = Shift::create(['name' => 'General', 'code' => 'GEN', 'type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240]);
    foreach (range(1, $schedules) as $i) {
        WorkSchedule::create(['name' => "Week {$i}", 'code' => "W{$i}", 'effective_from' => '2026-01-05', 'pattern' => [['mon' => $shift->id, 'tue' => $shift->id, 'wed' => null]]]);
    }
    ($this->send)('evt-1', ['position' => ['codes' => ['shift' => 'GEN'], 'shift' => 'Day'], 'onboarding' => rodDetails()]);
    $employee = ($this->joiner)();
    expect(RecruitmentHandOver::query()->sole()->position_ids['shift_id'])->toBe($shift->id)->and(WorkScheduleAssignment::query()->count())->toBe(0);

    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, '2027-01-07', 'Joined');

    $handOver = RecruitmentHandOver::query()->sole();
    expect($handOver->status)->toBe('joined')->and($handOver->onboarding)->toBeNull()->and($handOver->onboarding_records)->toBeNull()
        ->and(($this->statutory)()->pan)->toBe(ROD_PAN);
    if ($schedules === 1) {
        expect(WorkScheduleAssignment::query()->where('employee_id', $employee->id)->sole()->effective_from->toDateString())->toBe('2027-01-07');
    } else {
        expect(WorkScheduleAssignment::query()->count())->toBe(0)
            ->and(EmployeeTimelineEntry::query()->where('title', 'Work schedule to assign')->sole()->description)->toContain('More than one work schedule');
    }
})->with(['one schedule' => 1, 'two schedules' => 2]);

it('leaves the work schedule HR already chose', function () {
    $shift = Shift::create(['name' => 'General', 'code' => 'GEN', 'type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240]);
    $week = fn (string $code, ?int $saturday) => WorkSchedule::create(['name' => $code, 'code' => $code, 'effective_from' => '2026-01-05', 'pattern' => [['mon' => $shift->id, 'sat' => $saturday]]]);
    $chosen = $week('FIVE', null);
    ($this->send)('evt-1', ['position' => ['shift' => 'General']]);
    $employee = ($this->joiner)();
    WorkScheduleAssignment::create(['employee_id' => $employee->id, 'work_schedule_id' => $chosen->id, 'effective_from' => '2027-01-07']);

    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, '2027-01-07', 'Joined');
    expect(WorkScheduleAssignment::query()->sole()->work_schedule_id)->toBe($chosen->id)->and(EmployeeTimelineEntry::query()->where('title', 'like', 'Work schedule%')->count())->toBe(0);
});
