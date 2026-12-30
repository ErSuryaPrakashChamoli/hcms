<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Actions\ChangeEmployeeCodeAction;
use App\Domain\Employment\Actions\ConfirmJoiningAction;
use App\Domain\Employment\Actions\RehireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeCodeSeries;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoinerCodes;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Integration\Models\ExternalReference;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationMapping;
use App\Domain\Integration\Services\InboundEvents;
use App\Domain\Integration\Services\IntegrationMappings;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Models\Location;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/RecruitmentTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/** A second, unrelated candidate (no detail in common with the default one). */
const RAVI = ['id' => 'CAN-0002', 'first_name' => 'Ravi', 'last_name' => 'Iyer', 'personal_email' => 'ravi.iyer@example.test', 'personal_phone' => '+91 98100 00002'];

beforeEach(function () {
    $this->travelTo('2026-12-08 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    $this->location = Location::factory()->create(['code' => 'BLR', 'name' => 'Bengaluru', 'company_id' => $this->company->id]);
    $this->department = Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->sales = Department::factory()->create(['code' => 'SAL', 'name' => 'Sales']);
    $this->designation = Designation::factory()->create(['code' => 'SE', 'name' => 'Software Engineer']);
    $this->type = EmploymentType::factory()->create(['code' => 'FT', 'name' => 'Full Time']);
    $this->rms = rmsConnection([$this->company->id]);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->send = function (string $eventId, string $type, array $data, ?string $occurredAt = null) {
        $body = rmsBody($eventId, $type, $data, $occurredAt);
        actAsTenant(null);
        $response = $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->event = fn (string $eventId) => InboundEvent::query()->where('external_event_id', $eventId)->sole();
    $this->joiner = fn () => Employee::query()->where('source', 'rms')->latest('id')->firstOrFail();
});

// ── Creation ──────────────────────────────────────────────────────────────────────────────────────────────────────────

it('creates an upcoming joiner in preboarding from a released offer, with references and employee.created', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload())->assertStatus(202)->assertJsonPath('data.status', 'received');

    $event = ($this->event)('evt-1');
    expect($event->status)->toBe('succeeded', json_encode($event->review).$event->last_error);
    $employee = ($this->joiner)();
    expect($employee->lifecycle_state)->toBe(LifecycleState::Preboarding)
        ->and($employee->source)->toBe('rms')
        ->and($employee->offer_accepted_at)->toBeNull()
        ->and($employee->employee_code)->not->toBeEmpty()
        ->and($employee->expected_joining_date->toDateString())->toBe('2026-12-28')
        ->and($employee->lifecycle_state->isPayrollEligible())->toBeFalse()
        ->and($employee->person->first_name)->toBe('Asha')
        ->and($employee->person->personal_email)->toBe('asha.verma@example.test')
        ->and($employee->positions()->sole()->only(['company_id', 'location_id', 'department_id', 'designation_id', 'employment_type_id']))
        ->toBe(['company_id' => $this->company->id, 'location_id' => $this->location->id, 'department_id' => $this->department->id, 'designation_id' => $this->designation->id, 'employment_type_id' => $this->type->id])
        ->and(UpcomingJoiners::query()->whereKey($employee->id)->exists())->toBeTrue()
        ->and($event->employee_id)->toBe($employee->id);

    $handOver = RecruitmentHandOver::query()->sole();
    expect($handOver->status)->toBe('upcoming')->and($handOver->employee_id)->toBe($employee->id)->and($handOver->offered_ctc)->toBe('1200000.00')
        ->and($handOver->offer_status)->toBe('released')->and($handOver->offer_accepted_at)->toBeNull();
    expect(ExternalReference::query()->orderBy('external_entity_type')->get(['external_entity_type', 'external_entity_id', 'entity_type'])->map->only(['external_entity_type', 'external_entity_id', 'entity_type'])->all())
        ->toBe([['external_entity_type' => 'application', 'external_entity_id' => 'APP-0001', 'entity_type' => 'employee'],
            ['external_entity_type' => 'candidate', 'external_entity_id' => 'CAN-0001', 'entity_type' => 'person'],
            ['external_entity_type' => 'offer', 'external_entity_id' => 'OFF-0001', 'entity_type' => 'employee']]);

    $delivery = WebhookDelivery::query()->where('event', 'employee.created')->sole();
    expect($delivery->webhook_endpoint_id)->toBe($this->rms['endpoint']->id)
        ->and($delivery->payload['data']['employee_id'])->toBe($employee->id)
        ->and($delivery->payload['data']['employee_code'])->toBe($employee->employee_code)
        ->and($delivery->payload['data']['source'])->toBe('rms')
        ->and($delivery->payload['data']['expected_joining_date'])->toBe('2026-12-28')
        ->and($delivery->payload['data']['external_reference'])->toBe('OFF-0001')
        ->and($delivery->payload['data']['external_references'])->toBe(['candidate' => 'CAN-0001', 'application' => 'APP-0001', 'offer' => 'OFF-0001', 'requisition' => 'REQ-0001'])
        ->and(json_encode($delivery->payload))->not->toContain('1200000');
});

it('records the audit trail under the integration and never the offered pay', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();

    expect(AuditEvent::query()->where('entity_type', Employee::class)->where('entity_id', (string) $employee->id)->where('action', 'CREATE')->value('source'))->toBe('integration:rms')
        ->and(AuditEvent::query()->where('request_id', InboundEvent::query()->sole()->correlation_id)->where('action', 'CREATE')->exists())->toBeTrue()
        ->and(json_encode(AuditEvent::query()->with('fieldChanges')->get()->toArray()))->not->toContain('1200000')
        ->and(json_encode(InboundEvent::query()->sole()->result))->not->toContain('1200000')
        ->and(DB::table('recruitment_hand_overs')->value('offered_ctc'))->not->toContain('1200000');
});

it('waits for acceptance when the connection says so, then creates the joiner once with the acceptance', function () {
    $this->rms['system']->update(['settings' => ['create_on' => 'offer_accepted'] + $this->rms['system']->settings]);

    ($this->send)('evt-1', 'offer.released', rmsPayload());
    expect(Employee::query()->where('source', 'rms')->count())->toBe(0)->and(RecruitmentHandOver::query()->sole()->status)->toBe('pending')
        ->and(WebhookDelivery::query()->count())->toBe(0);

    ($this->send)('evt-2', 'offer.accepted', rmsPayload(['offer' => ['status' => 'accepted', 'accepted_at' => now()->toIso8601String()]]));
    $employee = ($this->joiner)();
    expect($employee->offer_accepted_at)->not->toBeNull()->and($employee->lifecycle_state)->toBe(LifecycleState::Preboarding)
        ->and(RecruitmentHandOver::query()->sole()->status)->toBe('upcoming');

    ($this->send)('evt-3', 'offer.accepted', rmsPayload(['offer' => ['status' => 'accepted', 'accepted_at' => now()->toIso8601String()]]));
    expect(Employee::query()->where('source', 'rms')->count())->toBe(1)->and(WebhookDelivery::query()->where('event', 'employee.created')->count())->toBe(1);
});

it('records an acceptance after a released hand-over once, and the same event twice is a duplicate', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $accepted = rmsPayload(['offer' => ['status' => 'accepted', 'accepted_at' => '2026-12-08T09:00:00Z']]);
    ($this->send)('evt-2', 'offer.accepted', $accepted)->assertStatus(202);
    ($this->send)('evt-2', 'offer.accepted', $accepted)->assertOk()->assertJsonPath('data.duplicate', true);

    $employee = ($this->joiner)();
    expect($employee->offer_accepted_at->toIso8601ZuluString())->toBe('2026-12-08T09:00:00Z')
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(1)->and(InboundEvent::query()->count())->toBe(2)
        ->and(RecruitmentHandOver::query()->sole()->offer_status)->toBe('accepted');

    // The same idempotency key with another body is a conflict, not a second hand-over.
    $other = rmsBody('evt-2', 'offer.accepted', rmsPayload(['offer' => ['ctc' => '1']]));
    actAsTenant(null);
    $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $other, 'evt-2')), $other)
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
});

// ── Offer lifecycle ───────────────────────────────────────────────────────────────────────────────────────────────────

it('applies a revision to the upcoming joiner: department, manager and joining date, never a second employee', function () {
    $manager = activeEmployee();
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();

    ($this->send)('evt-2', 'offer.revised', rmsPayload(['position' => ['department' => 'Sales'], 'manager' => ['employee_code' => $manager->employee_code, 'email' => null],
        'offer' => ['expected_joining_date' => '2027-01-11', 'ctc' => '1300000.00']]), now()->addMinute()->toIso8601String());

    expect(($this->event)('evt-2')->status)->toBe('succeeded', (string) ($this->event)('evt-2')->last_error);
    $employee->refresh();
    expect(Employee::query()->where('source', 'rms')->count())->toBe(1)
        ->and($employee->positions()->sole()->department_id)->toBe($this->sales->id)
        ->and($employee->positions()->sole()->effective_from->toDateString())->toBe('2027-01-11')
        ->and($employee->expected_joining_date->toDateString())->toBe('2027-01-11')
        ->and($employee->reportingRelationships()->where('type', 'line')->whereNull('effective_to')->value('manager_id'))->toBe($manager->id)
        ->and(RecruitmentHandOver::query()->sole()->offered_ctc)->toBe('1300000.00')
        ->and(WebhookDelivery::query()->where('event', 'employee.joining_date_changed')->sole()->payload['data'])
        ->toMatchArray(['expected_joining_date' => '2027-01-11', 'previous_expected_joining_date' => '2026-12-28', 'source' => 'rms']);
});

it('never lets an older event overwrite a newer value', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload(), '2026-12-08T09:00:00Z');
    ($this->send)('evt-2', 'joining.date_changed', rmsPayload(['offer' => ['expected_joining_date' => '2027-02-01']]), '2026-12-08T09:30:00Z');
    // A revision made in RMS before the date change, delivered late.
    ($this->send)('evt-3', 'offer.revised', rmsPayload(['offer' => ['expected_joining_date' => '2027-01-15'], 'position' => ['department' => 'Sales']]), '2026-12-08T09:10:00Z');

    $employee = ($this->joiner)();
    expect(($this->event)('evt-3')->status)->toBe('succeeded')
        ->and($employee->expected_joining_date->toDateString())->toBe('2027-02-01')
        ->and($employee->positions()->sole()->department_id)->toBe($this->sales->id);
});

it('marks the joiner as not joining when the offer is withdrawn, and tells RMS with the reason and references', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'offer.withdrawn', rmsPayload(['offer' => ['status' => 'withdrawn']]));

    $employee = ($this->joiner)();
    expect($employee->lifecycle_state)->toBe(LifecycleState::NotJoined)
        ->and(app(UpcomingJoiners::class)->notJoining($employee)['code'])->toBe('offer_withdrawn')
        ->and(RecruitmentHandOver::query()->sole()->only(['status', 'not_joined_reason']))->toBe(['status' => 'not_joined', 'not_joined_reason' => 'offer_withdrawn']);
    $data = WebhookDelivery::query()->where('event', 'employee.not_joined')->where('webhook_endpoint_id', $this->rms['endpoint']->id)->sole()->payload['data'];
    expect($data)->toMatchArray(['employee_id' => $employee->id, 'employee_code' => $employee->employee_code, 'not_joined_reason' => 'offer_withdrawn', 'source' => 'rms'])
        ->and($data['external_references']['application'])->toBe('APP-0001')->and($data)->toHaveKey('not_joined_at');
});

it('uses the candidate\'s reason when the offer is declined, else "candidate declined"', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'offer.declined', rmsPayload(['offer' => ['status' => 'declined'], 'reason' => 'accepted_other_offer']));
    expect(app(UpcomingJoiners::class)->notJoining(($this->joiner)())['code'])->toBe('accepted_other_offer');

    ($this->send)('evt-3', 'offer.released', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));
    ($this->send)('evt-4', 'offer.declined', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002', 'status' => 'declined']]));
    expect(app(UpcomingJoiners::class)->notJoining(($this->joiner)())['code'])->toBe('candidate_declined');
});

it('never closes someone who has joined', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, now(), 'Joined');

    ($this->send)('evt-2', 'offer.withdrawn', rmsPayload(['offer' => ['status' => 'withdrawn']]));
    $event = ($this->event)('evt-2');
    expect($event->status)->toBe('failed')->and($event->result['rejected'])->toBe('already_joined')
        ->and($employee->refresh()->lifecycle_state)->toBe(LifecycleState::Joined);

    ($this->send)('evt-3', 'candidate.updated', rmsPayload(['candidate' => ['first_name' => 'Changed']]));
    expect(($this->event)('evt-3')->result['rejected'])->toBe('already_joined')->and($employee->person->refresh()->first_name)->toBe('Asha');
});

it('closes a hand-over withdrawn before any joiner existed', function () {
    $this->rms['system']->update(['settings' => ['create_on' => 'offer_accepted'] + $this->rms['system']->settings]);
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'offer.withdrawn', rmsPayload(['offer' => ['status' => 'withdrawn']]));

    expect(RecruitmentHandOver::query()->sole()->status)->toBe('closed')->and(Employee::query()->where('source', 'rms')->count())->toBe(0)
        ->and(($this->event)('evt-2')->status)->toBe('succeeded');
});

it('moves the joining date through Upcoming joiners, to a past date too', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'joining.date_changed', rmsPayload(['offer' => ['expected_joining_date' => '2027-01-04']]));
    $employee = ($this->joiner)();
    expect($employee->expected_joining_date->toDateString())->toBe('2027-01-04')
        ->and($employee->positions()->sole()->effective_from->toDateString())->toBe('2027-01-04')
        ->and(WebhookDelivery::query()->where('event', 'employee.joining_date_changed')->sole()->payload['data']['external_references']['offer'])->toBe('OFF-0001');

    ($this->send)('evt-3', 'joining.date_changed', rmsPayload(['offer' => ['expected_joining_date' => '2026-12-01']]));
    expect(($this->event)('evt-3')->status)->toBe('succeeded')->and($employee->refresh()->expected_joining_date->toDateString())->toBe('2026-12-01')
        ->and($employee->positions()->sole()->effective_from->toDateString())->toBe('2026-12-01');

    // HR moving the date by hand still gives one from today on.
    expect(fn () => app(UpcomingJoiners::class)->changeJoiningDate($employee, '2026-11-20', 'Typed wrongly', null))->toThrow(RuntimeException::class, 'cannot be earlier than today');
});

it('keeps the joining date HR moved here when RMS later repeats its own date, and follows a real change from RMS', function () {
    // Seen with RecruitmentEdge itself: after HumIQ tells RMS the new date, the candidate's acceptance in RMS still carries
    // the offer's original date.
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();
    app(UpcomingJoiners::class)->changeJoiningDate($employee, '2027-01-11', 'Candidate asked for a later date', $this->hr);

    $this->travel(1)->minutes();
    ($this->send)('evt-2', 'offer.accepted', rmsPayload(['offer' => ['status' => 'accepted', 'accepted_at' => now()->toIso8601String()]]));
    expect(($this->event)('evt-2')->status)->toBe('succeeded')
        ->and($employee->refresh()->expected_joining_date->toDateString())->toBe('2027-01-11')
        ->and($employee->offer_accepted_at)->not->toBeNull();

    $this->travel(1)->minutes();
    ($this->send)('evt-3', 'joining.date_changed', rmsPayload(['offer' => ['expected_joining_date' => '2027-01-18']]));
    expect($employee->refresh()->expected_joining_date->toDateString())->toBe('2027-01-18');
});

it('updates only the candidate fields RMS sends, never clearing one with an empty value', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'candidate.updated', rmsPayload(['candidate' => ['last_name' => 'Verma-Rao', 'personal_email' => null, 'personal_phone' => '', 'gender' => 'F', 'date_of_birth' => '1996-04-02']]));

    $person = ($this->joiner)()->person;
    expect($person->last_name)->toBe('Verma-Rao')->and($person->personal_email)->toBe('asha.verma@example.test')->and($person->personal_phone)->toBe('+91 98100 00001')
        ->and($person->gender?->value ?? $person->gender)->toBe('female')->and($person->date_of_birth->toDateString())->toBe('1996-04-02');

    // An update made earlier in RMS but delivered late does not win.
    ($this->send)('evt-3', 'candidate.updated', rmsPayload(['candidate' => ['last_name' => 'Old']]), now()->subHour()->toIso8601String());
    expect($person->refresh()->last_name)->toBe('Verma-Rao');

    ($this->send)('evt-4', 'candidate.updated', rmsPayload(['candidate' => ['date_of_birth' => '2999-01-01']]));
    expect(($this->event)('evt-4')->result['rejected'])->toBe('invalid_payload');
});

it('applies the events of one application in order: a later event waits for a parked one', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['department' => 'Research']]));
    ($this->send)('evt-2', 'joining.date_changed', rmsPayload(['offer' => ['expected_joining_date' => '2027-01-20']]));

    expect(($this->event)('evt-1')->status)->toBe('needs_review')->and(($this->event)('evt-2')->status)->toBe('needs_review')
        ->and(($this->event)('evt-2')->review[0]['kind'])->toBe('waiting');

    app(IntegrationMappings::class)->remember($this->rms['system'], 'department', 'Research', $this->department);
    app(InboundEvents::class)->reprocess(($this->event)('evt-1'), $this->rms['admin'], 'Mapped');

    expect(($this->event)('evt-1')->status)->toBe('succeeded')->and(($this->event)('evt-2')->status)->toBe('succeeded')
        ->and(($this->joiner)()->expected_joining_date->toDateString())->toBe('2027-01-20');
});

it('makes the employee code when HR marks the joiner as joined, and tells RMS with employee.joined', function () {
    $series = EmployeeCodeSeries::query()->create(['company_id' => $this->company->id, 'prefix' => 'FA', 'digits' => 4, 'next_number' => 635]);
    EmployeeCodeSeries::query()->create(['company_id' => $this->company->id, 'purpose' => EmployeeCodeSeries::TEMPORARY, 'prefix' => 'TF', 'digits' => 4]);
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'offer.released', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));
    [$first, $second] = Employee::query()->where('source', 'rms')->orderBy('id')->get()->all();

    expect([$first->employee_code, $second->employee_code])->toBe(['TF0001', 'TF0002'])
        ->and($second->code_is_temporary)->toBeTrue()
        ->and($series->fresh()->next_number)->toBe(635);

    // The first never comes: no number is used up.
    app(UpcomingJoiners::class)->markNotJoining($first, 'compensation', null, $this->hr);
    app(ConfirmJoiningAction::class)->handle(rmsDetailsChecked($second), today(), 'Joined');

    expect($second->fresh())->employee_code->toBe('FA0635')->code_is_temporary->toBeFalse()->device_user_id->toBeNull()
        ->and(WebhookDelivery::query()->where('event', 'employee.joined')->where('webhook_endpoint_id', $this->rms['endpoint']->id)->sole()->payload['data'])
        ->toMatchArray(['employee_id' => $second->id, 'employee_code' => 'FA0635'])
        ->and($series->fresh()->next_number)->toBe(636);
});

it('follows the company\'s series when it names another employment type and codes were uploaded after it was set up', function () {
    EmployeeCodeSeries::query()->create(['company_id' => $this->company->id, 'employment_type_id' => EmploymentType::factory()->create(['name' => 'Series type'])->id, 'prefix' => 'ME', 'digits' => 4]);
    Employee::factory()->create(['employee_code' => 'ME0301']);
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();
    expect($employee->employee_code)->toStartWith('TEMP-');

    app(ConfirmJoiningAction::class)->handle(rmsDetailsChecked($employee), today(), 'Joined');

    expect($employee->fresh()->employee_code)->toBe('ME0302');
});

it('numbers temporary IDs by the series of the company handed over into, else the default one, else the hand-over', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    expect(($this->joiner)())->employee_code->toMatch('/^TEMP-\d{5}$/')->code_is_temporary->toBeTrue();

    $other = Company::factory()->create(['name' => 'Markedge']);
    EmployeeCodeSeries::query()->create(['company_id' => $other->id, 'purpose' => EmployeeCodeSeries::TEMPORARY, 'prefix' => 'TM', 'digits' => 4]);
    EmployeeCodeSeries::query()->create(['company_id' => null, 'purpose' => EmployeeCodeSeries::TEMPORARY, 'prefix' => 'T-', 'digits' => 3]);
    ($this->send)('evt-2', 'offer.released', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));

    expect(($this->joiner)()->employee_code)->toBe('T-001')
        ->and(app(JoinerCodes::class)->temporary(RecruitmentHandOver::query()->latest('id')->first(), $other->id, null))->toBe('TM0001');
});

it('keeps an employee code HR typed before the joiner joined', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();
    app(ChangeEmployeeCodeAction::class)->handle($employee, 'FA0700', $this->hr, 'Chosen by HR');

    app(ConfirmJoiningAction::class)->handle(rmsDetailsChecked($employee->refresh()), today(), 'Joined');

    expect($employee->fresh())->employee_code->toBe('FA0700')->code_is_temporary->toBeFalse()->device_user_id->toBeNull();
});

it('follows HR: marked as joined or as not joining in HumIQ, RMS hears it', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $employee = ($this->joiner)();
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, '2026-12-28', 'Joined');

    expect(RecruitmentHandOver::query()->sole()->status)->toBe('joined');
    $joined = WebhookDelivery::query()->where('event', 'employee.joined')->where('webhook_endpoint_id', $this->rms['endpoint']->id)->sole()->payload['data'];
    expect($joined)->toMatchArray(['employee_code' => $employee->employee_code, 'effective_date' => '2026-12-28', 'joining_date' => '2026-12-28', 'source' => 'rms']);

    ($this->send)('evt-2', 'offer.released', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));
    $second = ($this->joiner)();
    app(UpcomingJoiners::class)->markNotJoining($second, 'compensation', null, $this->hr);
    expect(RecruitmentHandOver::query()->where('application_reference', 'APP-0002')->value('status'))->toBe('not_joined')
        ->and(WebhookDelivery::query()->where('event', 'employee.not_joined')->where('webhook_endpoint_id', $this->rms['endpoint']->id)->sole()->payload['data']['not_joined_reason'])->toBe('compensation');
});

// ── Mapping ───────────────────────────────────────────────────────────────────────────────────────────────────────────

it('parks an unknown value for HR, never creates a master, and remembers HR\'s mapping for later events', function () {
    $departments = Department::query()->count();
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['department' => 'Business Development']]));

    $event = ($this->event)('evt-1');
    expect($event->status)->toBe('needs_review')->and($event->review[0])->toMatchArray(['kind' => 'mapping', 'dimension' => 'department', 'value' => 'Business Development'])
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(0)->and(Department::query()->count())->toBe($departments);

    app(IntegrationMappings::class)->remember($this->rms['system'], 'department', 'Business Development', $this->sales);
    app(InboundEvents::class)->reprocess($event, $this->rms['admin'], 'Mapped');
    expect(($this->joiner)()->positions()->sole()->department_id)->toBe($this->sales->id);

    ($this->send)('evt-2', 'offer.released', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002'], 'position' => ['department' => 'business development']]));
    expect(($this->event)('evt-2')->status)->toBe('succeeded')->and(IntegrationMapping::query()->count())->toBe(1)->and(Department::query()->count())->toBe($departments);
});

it('resolves the values RMS sends as codes as well as names', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['company' => 'ACME', 'location' => 'BLR', 'department' => 'ENG', 'designation' => 'SE', 'employment_type' => 'FT']]));

    $event = ($this->event)('evt-1');
    expect($event->status)->toBe('succeeded', json_encode($event->review))
        ->and(($this->joiner)()->positions()->sole()->only(['company_id', 'location_id', 'department_id', 'designation_id', 'employment_type_id']))
        ->toBe(['company_id' => $this->company->id, 'location_id' => $this->location->id, 'department_id' => $this->department->id, 'designation_id' => $this->designation->id, 'employment_type_id' => $this->type->id]);
});

it('lets HR leave an optional value blank for one joiner', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['designation' => 'Wizard']]));
    $event = ($this->event)('evt-1');
    app(InboundEvents::class)->answer($event, ['skip.designation' => 1], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Blank');

    expect(($this->event)('evt-1')->status)->toBe('succeeded')->and(($this->joiner)()->positions()->sole()->designation_id)->toBeNull();
});

it('refuses a company the connection may not hire into, and uses its only company when RMS names none', function () {
    $other = Company::factory()->create(['code' => 'OTH', 'name' => 'Other Co']);
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['company' => 'Other Co']]));
    expect(($this->event)('evt-1')->status)->toBe('failed')->and(($this->event)('evt-1')->result)->toMatchArray(['rejected' => 'company_not_permitted', 'http_status' => 403]);

    ($this->send)('evt-2', 'offer.released', rmsPayload(['application_id' => 'APP-0009', 'position' => ['company' => null]]));
    expect(($this->event)('evt-2')->status)->toBe('succeeded')->and(($this->joiner)()->positions()->sole()->company_id)->toBe($this->company->id);
    expect($other->exists)->toBeTrue();
});

it('asks HR for the company when the connection hires into several and RMS names none', function () {
    $second = Company::factory()->create(['code' => 'TWO', 'name' => 'Acme Two']);
    $this->rms['system']->update(['settings' => ['company_ids' => [$this->company->id, $second->id]] + $this->rms['system']->settings]);
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['company' => null, 'location' => null]]));

    $event = ($this->event)('evt-1');
    expect($event->review[0])->toMatchArray(['kind' => 'mapping', 'dimension' => 'company']);
    app(InboundEvents::class)->answer($event, ['company' => $second->id], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Company chosen');
    expect(($this->joiner)()->positions()->sole()->company_id)->toBe($second->id);
});

it('checks that a location applies to the hire\'s company', function () {
    Location::factory()->create(['code' => 'PNQ', 'name' => 'Pune', 'company_id' => Company::factory()->create()->id]);
    ($this->send)('evt-1', 'offer.released', rmsPayload(['position' => ['location' => 'Pune']]));

    expect(($this->event)('evt-1')->review[0])->toMatchArray(['dimension' => 'location', 'status' => 'not_applicable']);
});

it('finds the manager by employee code or work e-mail, and asks when it cannot', function () {
    $manager = activeEmployee();
    ($this->send)('evt-1', 'offer.released', rmsPayload(['manager' => ['employee_code' => null, 'email' => strtoupper($manager->work_email)]]));
    expect(($this->joiner)()->reportingRelationships()->value('manager_id'))->toBe($manager->id);

    ($this->send)('evt-2', 'offer.released', rmsPayload(['candidate' => RAVI, 'application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002'], 'manager' => ['employee_code' => 'NOPE', 'email' => null]]));
    $event = ($this->event)('evt-2');
    expect($event->review[0])->toMatchArray(['dimension' => 'employee', 'value' => 'NOPE']);
    app(InboundEvents::class)->answer($event, ['manager' => 'none'], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'No manager yet');
    expect(($this->event)('evt-2')->status)->toBe('succeeded')->and(($this->joiner)()->reportingRelationships()->count())->toBe(0);
});

it('creates the joiner from a hand-over sent after the day they joined, and HR marks them as joined on that day', function () {
    ($this->send)('evt-1', 'candidate.handed_over', rmsPayload(['offer' => ['status' => 'accepted', 'expected_joining_date' => '2026-11-30'], 'handover' => ['reference' => 'HO-1']]));
    $employee = ($this->joiner)();
    expect(($this->event)('evt-1')->status)->toBe('succeeded')
        ->and($employee->lifecycle_state)->toBe(LifecycleState::Preboarding)
        ->and($employee->expected_joining_date->toDateString())->toBe('2026-11-30')
        ->and($employee->positions()->sole()->effective_from->toDateString())->toBe('2026-11-30');

    app(ConfirmJoiningAction::class)->handle(rmsDetailsChecked($employee), '2026-11-30', 'Joined');
    expect($employee->refresh()->joining_date->toDateString())->toBe('2026-11-30')->and($employee->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('asks for a joining date when RMS sends none, and takes a past one from HR', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload(['offer' => ['expected_joining_date' => null]]));
    $event = ($this->event)('evt-1');
    expect($event->review[0])->toMatchArray(['kind' => 'missing', 'field' => 'expected_joining_date']);

    app(InboundEvents::class)->answer($event, ['expected_joining_date' => '2026-11-28'], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Date given');
    expect(($this->joiner)()->expected_joining_date->toDateString())->toBe('2026-11-28');
});

// ── Returning employees and duplicates ───────────────────────────────────────────────────────────────────────────────

it('parks a candidate who matches an earlier employee, and links them when HR says so (no new employee)', function () {
    $earlier = activeEmployee();
    $earlier->person->update(['personal_email' => 'asha.verma@example.test']);
    forceLifecycle($earlier, LifecycleState::Exited, ['exit_date' => '2026-06-30']);
    $count = Employee::query()->count();

    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $event = ($this->event)('evt-1');
    expect($event->status)->toBe('needs_review')->and($event->review[0]['kind'])->toBe('returning_employee')
        ->and($event->review[0]['matches'][0]['employee_id'])->toBe($earlier->id)
        ->and(json_encode($event->review))->not->toContain('asha.verma');

    app(InboundEvents::class)->answer($event, ['returning' => 'link:'.$earlier->id], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Same person');

    $handOver = RecruitmentHandOver::query()->sole();
    expect(Employee::query()->count())->toBe($count)->and($handOver->returning)->toBeTrue()->and($handOver->employee_id)->toBe($earlier->id)
        ->and($earlier->refresh()->lifecycle_state)->toBe(LifecycleState::Exited);
    $created = WebhookDelivery::query()->where('event', 'employee.created')->sole();
    expect($created->webhook_endpoint_id)->toBe($this->rms['endpoint']->id)->and($created->payload['data'])->toMatchArray(['employee_code' => $earlier->employee_code, 'returning' => true]);

    // HR re-employs them on the day: the hand-over is joined and RMS hears employee.joined.
    app(RehireEmployeeAction::class)->handle($earlier->refresh(), ['company_id' => $this->company->id], '2026-12-28', reason: 'Rehired');
    expect($handOver->refresh()->status)->toBe('joined')
        ->and(WebhookDelivery::query()->where('event', 'employee.joined')->where('webhook_endpoint_id', $this->rms['endpoint']->id)->sole()->payload['data']['employee_code'])->toBe($earlier->employee_code);
});

it('creates a new person when HR says the match is someone else', function () {
    $earlier = activeEmployee();
    $earlier->person->update(['personal_email' => 'asha.verma@example.test']);
    forceLifecycle($earlier, LifecycleState::Alumni);

    ($this->send)('evt-1', 'offer.released', rmsPayload());
    app(InboundEvents::class)->answer(($this->event)('evt-1'), ['returning' => 'new'], $this->rms['admin']);
    app(InboundEvents::class)->reprocess(($this->event)('evt-1'), $this->rms['admin'], 'Different person');

    expect(($this->joiner)()->person_id)->not->toBe($earlier->person_id)->and(RecruitmentHandOver::query()->sole()->returning)->toBeFalse();
});

it('links a known candidate who left and may be rehired without asking, but asks when they may not', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $first = ($this->joiner)();
    forceLifecycle($first, LifecycleState::Exited, ['exit_date' => '2026-12-01']);
    RecruitmentHandOver::query()->update(['status' => 'joined']);

    ($this->send)('evt-2', 'offer.released', rmsPayload(['application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));
    expect(($this->event)('evt-2')->status)->toBe('succeeded')->and(RecruitmentHandOver::query()->where('application_reference', 'APP-0002')->value('employee_id'))->toBe($first->id);

    ExitCase::query()->create(['number' => 'EXIT-RMS-1', 'employee_id' => $first->id, 'type' => 'resignation', 'status' => 'completed', 'initiated_on' => '2026-11-01',
        'last_working_day' => '2026-12-01', 'notice_days' => 0, 'is_rehire_eligible' => false]);
    RecruitmentHandOver::query()->where('application_reference', 'APP-0002')->update(['status' => 'closed']);
    ($this->send)('evt-3', 'offer.released', rmsPayload(['application_id' => 'APP-0003', 'offer' => ['id' => 'OFF-0003']]));
    expect(($this->event)('evt-3')->status)->toBe('needs_review')->and(($this->event)('evt-3')->review[0]['matches'][0]['not_eligible'])->toBeTrue();
});

it('asks before creating someone who matches a person already employed, and creates them when HR confirms', function () {
    $current = activeEmployee();
    $current->person->update(['personal_phone' => '+91 98100 00001']);

    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $event = ($this->event)('evt-1');
    expect($event->review[0]['kind'])->toBe('possible_duplicate');

    app(InboundEvents::class)->answer($event, ['duplicate' => 'new'], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Shared family phone');
    expect(($this->joiner)()->person_id)->not->toBe($current->person_id);
});

it('gives a candidate who did not join a fresh joiner on a new application, and refuses the same application', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'offer.declined', rmsPayload(['offer' => ['status' => 'declined']]));
    $first = ($this->joiner)();

    ($this->send)('evt-3', 'offer.released', rmsPayload(['offer' => ['id' => 'OFF-0001B']]));
    expect(($this->event)('evt-3')->result['rejected'])->toBe('not_joined');

    ($this->send)('evt-4', 'offer.released', rmsPayload(['application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));
    $second = ($this->joiner)();
    expect(($this->event)('evt-4')->status)->toBe('succeeded')->and($second->id)->not->toBe($first->id)
        ->and($second->lifecycle_state)->toBe(LifecycleState::Preboarding)->and($first->refresh()->lifecycle_state)->toBe(LifecycleState::NotJoined)
        ->and(ExternalReference::query()->where('external_entity_type', 'candidate')->count())->toBe(1);
});

it('refuses a second upcoming joiner for one candidate', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    ($this->send)('evt-2', 'offer.released', rmsPayload(['application_id' => 'APP-0002', 'offer' => ['id' => 'OFF-0002']]));

    expect(($this->event)('evt-2')->result['rejected'])->toBe('candidate_already_upcoming')->and(Employee::query()->where('source', 'rms')->count())->toBe(1);
});

it('never links one employee to two candidates', function () {
    ($this->send)('evt-1', 'offer.released', rmsPayload());
    $first = ($this->joiner)();
    forceLifecycle($first, LifecycleState::Exited, ['exit_date' => '2026-12-01']);
    RecruitmentHandOver::query()->update(['status' => 'joined']);

    ($this->send)('evt-2', 'offer.released', rmsPayload(['candidate' => ['id' => 'CAN-0777'], 'application_id' => 'APP-0777', 'offer' => ['id' => 'OFF-0777']]));
    $event = ($this->event)('evt-2');
    expect($event->review[0]['kind'])->toBe('returning_employee');
    app(InboundEvents::class)->answer($event, ['returning' => 'link:'.$first->id], $this->rms['admin']);
    app(InboundEvents::class)->reprocess($event->refresh(), $this->rms['admin'], 'Link');

    expect(($this->event)('evt-2')->result['rejected'])->toBe('employee_linked_to_other_candidate');
});
