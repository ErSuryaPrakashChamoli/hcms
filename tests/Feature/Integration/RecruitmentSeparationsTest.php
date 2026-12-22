<?php

use App\Domain\Employment\Models\Employee;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\RecruitmentSeparationRequest;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\RecruitmentSeparations;
use App\Domain\Exit\Services\SeparationDesk;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Experience\Sources\ExitApprovalSource;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Models\Location;

require_once __DIR__.'/RecruitmentTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
 * RMS contract 1.4 (owner, 2026-12-22): a person RMS handed over who has left. RMS raises it; HR approves it here (the
 * exit opens with no notice, the sign-in ends at once, the clearance and the full and final follow) or turns it down with
 * a reason sent back. Every exit of such a person goes back to RMS, whoever opened it.
 */
beforeEach(function () {
    $this->travelTo('2026-12-14 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    Location::factory()->create(['code' => 'BLR', 'name' => 'Bengaluru', 'company_id' => $this->company->id]);
    Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    Designation::factory()->create(['code' => 'SE', 'name' => 'Software Engineer']);
    EmploymentType::factory()->create(['code' => 'FT', 'name' => 'Full Time']);
    $this->rms = rmsConnection([$this->company->id]);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->send = function (string $eventId, string $type, array $data) {
        $body = rmsBody($eventId, $type, $data);
        actAsTenant(null);
        $response = $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->event = fn (string $eventId) => InboundEvent::query()->where('external_event_id', $eventId)->sole();
    $this->sent = fn (string $webhook) => WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->where('event', $webhook)->get();
});

/**
 * RMS's joiner, joined on 8 Dec 2026, with a sign-in of their own.
 */
function separationJoiner(Closure $send): Employee
{
    $send('evt-released', 'offer.released', rmsPayload())->assertStatus(202);
    $employee = Employee::query()->where('source', 'rms')->latest('id')->firstOrFail();
    if ($employee->user_id === null) {
        $employee->forceFill(['user_id' => tenantUser(test()->tenant, ['exit.resign'])->id])->save();
    }
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee->refresh()), LifecycleState::Joined, '2026-12-08', 'Joined');

    return $employee->refresh();
}

/** RecruitmentEdge's separation.raised for the default application (HumiqPayload::separation). */
function separationRaised(Employee $employee, array $separation = []): array
{
    return [
        'candidate' => ['id' => 'CAN-0001', 'first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Verma', 'personal_email' => 'asha.verma@example.test', 'personal_phone' => '+91 98100 00001'],
        'application_id' => 'APP-0001', 'requisition_id' => 'REQ-0001', 'offer' => ['id' => 'OFF-0001'],
        'employee' => ['employee_id' => (string) $employee->id, 'employee_code' => $employee->employee_code],
        'separation' => [
            'reference' => 'SEP-2026-000001', 'status' => 'raised', 'reason' => 'resignation', 'reason_label' => 'Resignation', 'exit_type' => 'resignation',
            'last_working_day' => '2026-12-13', 'joined_on' => '2026-12-08', 'days_served' => 5, 'alert' => 'high', 'remarks' => 'Moved to another city.',
            'raised_by' => ['name' => 'Ravi Kumar', 'email' => 'ravi.kumar@acme.example.com', 'employee_code' => 'EMP00031'], 'raised_at' => '2026-12-14T08:55:00+00:00',
            ...$separation,
        ],
        'documents' => [],
    ];
}

it('keeps a separation from RMS for HR, tells HR in HumIQ and by e-mail, and asks for a decision in the Approval Center', function () {
    $employee = separationJoiner($this->send);

    ($this->send)('evt-sep', 'separation.raised', separationRaised($employee))->assertStatus(202);

    $request = RecruitmentSeparationRequest::query()->sole();
    $item = collect(app(ExitApprovalSource::class)->pending($this->hr))->firstWhere('id', 'recruitment_separation:'.$request->id);
    $told = NotificationDelivery::query()->where('user_id', $this->hr->id)->where('event', 'exit.recruitment_separation_received')->get();

    expect(($this->event)('evt-sep')->status)->toBe('succeeded')
        ->and($request)->status->toBe('pending')->exit_type->toBe('resignation')->alert->toBe('high')->employee_id->toBe($employee->id)
        ->and($request->last_working_day->toDateString())->toBe('2026-12-13')
        ->and($told->pluck('channel')->sort()->values()->all())->toBe(['email', 'in_app'])
        ->and($told->first()->subject)->toBe('High alert: '.$employee->person->display_name.' has left, says RecruitmentEdge')
        ->and($told->first()->body)->toContain('Moved to another city.')->toContain('Raised by Ravi Kumar')
        ->and($item)->not->toBeNull()
        ->and($item->risk)->toBe('high')
        ->and($employee->refresh()->lifecycle_state)->toBe(LifecycleState::Joined)
        ->and(ExitCase::query()->count())->toBe(0);
});

it('opens the exit on approval with no notice on RMS\'s last day, ends the sign-in at once and tells RMS', function () {
    $employee = separationJoiner($this->send);
    ($this->send)('evt-sep', 'separation.raised', separationRaised($employee))->assertStatus(202);
    $request = RecruitmentSeparationRequest::query()->sole();

    app(ApprovalCenter::class)->forget($this->hr);
    app(ApprovalDecisions::class)->decide($this->hr, 'recruitment_separation:'.$request->id, 'approve', 'Checked with the manager.');

    $case = ExitCase::query()->sole();
    $started = ($this->sent)('employee.separation_started')->sole()->payload['data'];

    expect($request->refresh())->status->toBe('approved')->exit_case_id->toBe($case->id)->decided_by->toBe($this->hr->id)->decision_note->toBe('Checked with the manager.')
        ->and($case)->type->toBe('resignation')->notice_days->toBe(0)
        ->and($case->last_working_day->toDateString())->toBe('2026-12-13')
        ->and($case->clearances()->count())->toBeGreaterThan(0)
        ->and($case->access_ended_at)->not->toBeNull()
        ->and($employee->refresh()->lifecycle_state)->toBe(LifecycleState::NoticePeriod)
        ->and($employee->user()->first()->status)->not->toBe(UserStatus::Active)
        ->and($started['employee_code'])->toBe($employee->employee_code)
        ->and($started['external_references']['application'])->toBe('APP-0001')
        ->and($started['separation'])->toMatchArray(['exit_number' => $case->number, 'rms_reference' => 'SEP-2026-000001', 'origin' => 'rms', 'type' => 'resignation', 'last_working_day' => '2026-12-13'])
        ->and(app(ExitApprovalSource::class)->pending($this->hr))->toBe([]);
});

it('sends RMS the reason when HR turns the separation down, and a reason is needed', function () {
    $employee = separationJoiner($this->send);
    ($this->send)('evt-sep', 'separation.raised', separationRaised($employee))->assertStatus(202);
    $request = RecruitmentSeparationRequest::query()->sole();
    $separations = app(RecruitmentSeparations::class);

    expect(fn () => $separations->reject($request, $this->hr, ' '))->toThrow(RuntimeException::class, 'Give the reason');

    $separations->reject($request, $this->hr, 'She is on approved leave, not gone.');

    expect($request->refresh()->status)->toBe('rejected')
        ->and(($this->sent)('employee.separation_rejected')->sole()->payload['data']['separation'])->toMatchArray(['rms_reference' => 'SEP-2026-000001', 'status' => 'rejected', 'note' => 'She is on approved leave, not gone.'])
        ->and(ExitCase::query()->count())->toBe(0)
        ->and($employee->refresh()->lifecycle_state)->toBe(LifecycleState::Joined);
});

it('approves a waiting separation when HR opens the exit for that employee themselves', function () {
    $employee = separationJoiner($this->send);
    ($this->send)('evt-sep', 'separation.raised', separationRaised($employee))->assertStatus(202);

    $case = app(Exits::class)->initiate($employee, 'termination', 'Absent without leave', null, null, null, $this->hr);

    expect(RecruitmentSeparationRequest::query()->sole())->status->toBe('approved')->exit_case_id->toBe($case->id)
        ->and(($this->sent)('employee.separation_started')->sole()->payload['data']['separation'])->toMatchArray(['rms_reference' => 'SEP-2026-000001', 'origin' => 'rms', 'type' => 'termination']);
});

it('tells RMS of an exit raised in HumIQ for a person it handed over, of its new last day and of its withdrawal, and of nobody else\'s', function () {
    $employee = separationJoiner($this->send);
    $other = employeeWithUser(null, ['exit.resign']);
    forceLifecycle($other, LifecycleState::Active);

    $case = app(Exits::class)->initiate($employee, 'resignation', 'Higher studies', '2026-12-14', '2027-01-13', 30, $this->hr);
    app(SeparationDesk::class)->changeLastWorkingDay($case, '2027-01-20', 'Handover takes longer', $this->hr);
    app(Exits::class)->withdraw($case->refresh(), 'Stays after all', $this->hr);
    app(Exits::class)->initiate($other, 'resignation', 'Elsewhere', null, null, null, $this->hr);

    $started = ($this->sent)('employee.separation_started')->sole()->payload['data']['separation'];
    $moved = ($this->sent)('employee.separation_date_changed')->sole()->payload['data']['separation'];

    expect($started)->toMatchArray(['exit_number' => $case->number, 'rms_reference' => null, 'origin' => 'humiq', 'type' => 'resignation', 'last_working_day' => '2027-01-13', 'raised_by' => $this->hr->name])
        ->and($moved)->toMatchArray(['last_working_day' => '2027-01-20', 'previous_last_working_day' => '2027-01-13'])
        ->and(($this->sent)('employee.separation_withdrawn')->sole()->payload['data']['separation']['exit_number'])->toBe($case->number)
        ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->where('event', 'like', 'employee.separation_%')->count())->toBe(3)
        ->and(json_encode(($this->sent)('employee.separation_started')->sole()->payload))->not->toContain('Higher studies');
});

it('refuses a separation for someone it has no employee for or who has not joined, and says so to RMS', function (string $application, bool $joined, string $reason) {
    ($this->send)('evt-released', 'offer.released', rmsPayload())->assertStatus(202);
    $employee = Employee::query()->where('source', 'rms')->latest('id')->firstOrFail();
    if ($joined) {
        app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, '2026-12-08', 'Joined');
    }

    ($this->send)('evt-sep', 'separation.raised', ['application_id' => $application] + separationRaised($employee->refresh()))->assertStatus(202);

    $refused = ($this->sent)('handover.rejected')->sole()->payload['data'];

    expect(($this->event)('evt-sep'))->status->toBe('failed')
        ->and(($this->event)('evt-sep')->result['rejected'])->toBe($reason)
        ->and($refused)->toMatchArray(['event_id' => 'evt-sep', 'event_type' => 'separation.raised', 'reason' => $reason])
        ->and(RecruitmentSeparationRequest::query()->count())->toBe(0);
})->with([
    'an application HumIQ has no employee for' => ['APP-9999', true, 'unknown_employee'],
    'an upcoming joiner' => ['APP-0001', false, 'not_employed'],
]);

it('lets RMS withdraw a separation HR has not decided, and refuses once the exit is open', function () {
    $employee = separationJoiner($this->send);
    $withdrawn = fn (string $reference) => separationRaised($employee, ['reference' => $reference, 'status' => 'withdrawn', 'withdrawal_reason' => 'Raised for the wrong person.']);
    ($this->send)('evt-sep-1', 'separation.raised', separationRaised($employee))->assertStatus(202);

    ($this->send)('evt-wd-1', 'separation.withdrawn', $withdrawn('SEP-2026-000001'))->assertStatus(202);
    expect(RecruitmentSeparationRequest::query()->sole())->status->toBe('withdrawn')->withdrawal_reason->toBe('Raised for the wrong person.')
        ->and(NotificationDelivery::query()->where('user_id', $this->hr->id)->where('event', 'exit.recruitment_separation_withdrawn')->exists())->toBeTrue()
        ->and(app(ExitApprovalSource::class)->pending($this->hr))->toBe([]);

    ($this->send)('evt-sep-2', 'separation.raised', separationRaised($employee, ['reference' => 'SEP-2026-000002']))->assertStatus(202);
    app(RecruitmentSeparations::class)->approve(RecruitmentSeparationRequest::query()->where('rms_reference', 'SEP-2026-000002')->sole(), $this->hr);
    ($this->send)('evt-wd-2', 'separation.withdrawn', $withdrawn('SEP-2026-000002'))->assertStatus(202);

    expect(($this->event)('evt-wd-2')->result['rejected'])->toBe('already_approved')
        ->and(ExitCase::query()->sole()->isOpen())->toBeTrue();
});
