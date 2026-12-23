<?php

use App\Domain\Attendance\Models\Shift;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Exit\Models\RecruitmentSeparationRequest;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\EmployeeCategory;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Integration/RecruitmentTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
 * Contract 1.3 between RecruitmentEdge (RMS) and HumIQ, checked from HumIQ's side against the fixtures RecruitmentEdge
 * commits (tests/Fixtures/humiq/*.json there; copied byte for byte to tests/Fixtures/rms-contract-1.1/ here). RMS's own
 * tests prove it sends exactly that request and handles exactly those acknowledgements; these prove HumIQ accepts the
 * request as sent (signature included) and sends acknowledgements of the same shape. A change on either side that
 * breaks the other fails one of the two suites.
 */

function rmsFixture(string $name): array
{
    return json_decode((string) file_get_contents(base_path("tests/Fixtures/rms-contract-1.1/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The keys of an acknowledgement, nested, without values: what RMS's receiver reads. The top-level `subject` is left out:
 * the contract makes it an object or null (null when an event is parked or refused before any hand-over is recorded),
 * RMS's receiver does not read it, and the tests check it on its own.
 */
function ackShape(array $payload, bool $top = true): array
{
    if ($top) {
        unset($payload['subject']);
    }
    $shape = [];
    foreach ($payload as $key => $value) {
        $shape[$key] = is_array($value) && $value !== [] && ! array_is_list($value) ? ackShape($value, false) : (is_array($value) && array_is_list($value) && is_array($value[0] ?? null) ? [ackShape($value[0], false)] : true);
    }
    ksort($shape);

    return $shape;
}

beforeEach(function () {
    $this->travelTo('2026-12-14 09:00:30');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACMEH', 'name' => 'Acme Hiring']);
    Location::factory()->create(['company_id' => $this->company->id, 'code' => 'BLR', 'name' => 'Bengaluru']);
    Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    Designation::factory()->create(['code' => 'SWE', 'name' => 'Software Engineer']);
    EmploymentType::factory()->create(['code' => 'PERM', 'name' => 'Permanent']);
    $this->grade = Grade::factory()->create(['code' => 'G1', 'name' => 'Grade 1']);
    $this->category = EmployeeCategory::factory()->create(['code' => 'STAFF', 'name' => 'Staff']);
    $this->shift = Shift::create(['name' => 'General', 'code' => 'GEN', 'type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240]);
    // RMS names the manager by HumIQ employee code.
    Employee::query()->whereKey(employeeWithUser()->id)->update(['employee_code' => 'EMP00012', 'work_email' => 'manager@acme.example.com']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->handedOver = rmsFixture('candidate.handed_over');
    // The fixture is signed with a fixed secret: give the connection that secret instead of the one it was issued.
    $this->rms['system']->forceFill(['inbound_secret' => $this->handedOver['signing_secret']])->save();
    $this->post = function (string $body, array $headers) {
        actAsTenant(null);
        $response = $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars($headers + ['X-Api-Key' => $this->rms['key']]), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->deliveries = fn (string $event) => WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->where('event', $event)->get();
});

it('accepts RecruitmentEdge\'s committed candidate.handed_over request exactly as sent, signature included, as an upcoming joiner only', function () {
    Storage::fake(config('humiq.documents.disk'));
    Http::fake(['https://rms.example.com/*' => Http::response('not the fixture file', 200, ['Content-Type' => 'application/pdf'])]);
    ['body' => $body, 'headers' => $headers] = $this->handedOver['request'];
    expect(json_decode($body, true))->toBe($this->handedOver['envelope']);

    ($this->post)($body, $headers)->assertStatus(202);
    ($this->post)($body, $headers)->assertOk()->assertJsonPath('data.duplicate', true);

    $joiner = Employee::query()->where('source', 'rms')->sole();
    $handOver = RecruitmentHandOver::query()->sole();
    expect($joiner->lifecycle_state)->toBe(LifecycleState::Preboarding)
        ->and($joiner->person->first_name)->toBe('Asha')
        ->and($handOver->handover_reference)->toBe('HO-2026-000001')
        ->and($handOver->status)->toBe('upcoming')
        // What the salary is worked out from: the CTC, the salary structure and the grade chosen in RMS from HumIQ's lists.
        ->and($handOver->offered_ctc)->toBe('1200000.00')
        ->and($handOver->salary_structure_id)->toBe(SalaryStructure::query()->where('code', 'STANDARD')->sole()->id)
        ->and($handOver->position_ids)->toMatchArray(['grade_id' => $this->grade->id, 'employee_category_id' => $this->category->id, 'shift_id' => $this->shift->id])
        // Contract 1.3: what the candidate filled in through RMS's preboarding link is on the joiner's profile.
        ->and(collect(['personal', 'address', 'emergency_contact', 'family', 'education', 'previous_employment', 'statutory'])->reject(fn (string $section) => ProfileSections::filled($joiner, $section))->all())->toBe([])
        ->and($joiner->person->date_of_birth->toDateString())->toBe('1996-04-18')
        ->and(EmployeeStatutoryDetail::query()->where('employee_id', $joiner->id)->sole()->only(['pan', 'aadhaar_reference', 'uan']))->toBe(['pan' => 'ABCPV1234F', 'aadhaar_reference' => '123412341234', 'uan' => '100200300400'])
        ->and(($this->deliveries)('employee.created'))->toHaveCount(1)
        // A file whose bytes do not match the sender's SHA-256 is never stored.
        ->and(EmployeeDocument::query()->count())->toBe(0)
        ->and($handOver->documents[0])->toMatchArray(['id' => 'DOC-C48E3F15D1F7B4112CF58C11', 'source_status' => 'verified']);
});

it('refuses the committed request when one byte of the body changes', function () {
    ['body' => $body, 'headers' => $headers] = $this->handedOver['request'];

    ($this->post)(str_replace('Asha', 'Asho', $body), $headers)->assertStatus(401);
    expect(Employee::query()->where('source', 'rms')->count())->toBe(0);
});

it('sends handover.on_hold and handover.rejected in the shape RecruitmentEdge\'s committed fixtures expect', function () {
    $envelope = $this->handedOver['envelope'];
    $send = function (string $eventId, array $data) use ($envelope) {
        $body = rmsBody($eventId, 'candidate.handed_over', $data, $envelope['occurred_at']);

        return ($this->post)($body, rmsHeaders(['key' => $this->rms['key'], 'secret' => $this->handedOver['signing_secret']], $body, $eventId));
    };

    // An organisation value HumIQ does not know: parked, HR matches it.
    $send('evt-hold', array_replace_recursive($envelope['data'], ['position' => ['department' => 'Research', 'codes' => ['department' => 'RES']], 'documents' => []]))->assertStatus(202);
    // No hand-over reference: refused.
    $data = $envelope['data'];
    unset($data['handover']);
    $data['application_id'] = 'APP-2026-000102';
    $send('evt-reject', $data)->assertStatus(202);

    $hold = ($this->deliveries)('handover.on_hold')->sole()->payload;
    $reject = ($this->deliveries)('handover.rejected')->sole()->payload;
    expect(ackShape($hold))->toBe(ackShape(rmsFixture('handover.on_hold')))
        ->and(ackShape($reject))->toBe(ackShape(rmsFixture('handover.rejected')))
        ->and($hold['data']['reasons'][0])->toMatchArray(['code' => 'mapping', 'action_by' => 'humiq'])
        // Parked and refused before any hand-over was recorded: no subject, as the contract allows.
        ->and($hold['subject'])->toBeNull()
        ->and($reject['subject'])->toBeNull();
});

it('sends document.correction_requested in the shape RecruitmentEdge\'s committed fixture expects', function () {
    Storage::fake(config('humiq.documents.disk'));
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake(['https://rms.example.com/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf'])]);
    $envelope = $this->handedOver['envelope'];
    $data = $envelope['data'];
    $data['documents'][0] = ['sha256' => hash('sha256', $pdf), 'size_bytes' => strlen($pdf)] + $data['documents'][0];
    $body = rmsBody('evt-doc', 'candidate.handed_over', $data, $envelope['occurred_at']);
    ($this->post)($body, rmsHeaders(['key' => $this->rms['key'], 'secret' => $this->handedOver['signing_secret']], $body, 'evt-doc'))->assertStatus(202);

    $this->actingAs(tenantUser($this->tenant, ['*']));
    app(Documents::class)->review(EmployeeDocument::query()->sole(), false, 'The scan cuts off the date of birth.');

    $ack = ($this->deliveries)('document.correction_requested')->sole()->payload;
    expect(ackShape($ack))->toBe(ackShape(rmsFixture('document.correction_requested')))
        ->and($ack['data']['document']['id'])->toBe('DOC-C48E3F15D1F7B4112CF58C11')
        ->and(array_keys($ack['subject']))->toBe(array_keys(rmsFixture('document.correction_requested')['subject']));
});

it('accepts RecruitmentEdge\'s committed separation.raised request exactly as sent, for the person it handed over (contract 1.4)', function () {
    Storage::fake(config('humiq.documents.disk'));
    Http::fake(['https://rms.example.com/*' => Http::response('not the fixture file', 200, ['Content-Type' => 'application/pdf'])]);
    ['body' => $body, 'headers' => $headers] = $this->handedOver['request'];
    ($this->post)($body, $headers)->assertStatus(202);
    // The person joined on 4 Jan 2027 as ACM00421, the code the fixture names (HumIQ's series gives another one here).
    $joiner = Employee::query()->where('source', 'rms')->sole();
    $joiner->forceFill(['employee_code' => 'ACM00421'])->save();
    $this->travelTo('2027-01-08 09:00:10');
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($joiner->refresh()), LifecycleState::Joined, '2027-01-04', 'Joined');
    $separation = rmsFixture('separation.raised');
    expect(json_decode($separation['request']['body'], true))->toBe($separation['envelope']);

    ($this->post)($separation['request']['body'], $separation['request']['headers'])->assertStatus(202);

    expect(RecruitmentSeparationRequest::query()->sole())
        ->employee_id->toBe($joiner->id)->status->toBe('pending')->rms_reference->toBe('SEP-2027-000001')->exit_type->toBe('absconding')
        ->alert->toBe('high')->days_served->toBe(4)->raised_by_name->toBe('Ravi Kumar')->remarks->toBe('Has not come in since Monday; phone switched off.');
});
