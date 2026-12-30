<?php

use App\Domain\Analytics\Services\ReportLibrary;
use App\Domain\Analytics\Services\ReportRunner;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Jobs\TransferRecruitmentDocuments;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Employment\Services\RecruitmentDocuments;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Integration\Services\RecruitmentConnections;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\RecruitmentConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Integration/RecruitmentTestHelpers.php';

/*
 * Employee intake, channel C (docs/api/rms-handover-contract.md): the recruitment system's formal hand-over creates the
 * pre-hire case (an upcoming joiner); HumIQ acknowledges what it could not apply, asks for corrected documents, and answers
 * where a hand-over stands. A hand-over is never an employee by itself.
 */

beforeEach(function () {
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->send = function (string $eventId, string $type, array $data) {
        $body = rmsBody($eventId, $type, $data);
        actAsTenant(null);
        $response = $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    // Only what this file is about: no location, designation or employment type to place.
    $this->payload = fn (array $overrides = []) => rmsPayload(array_replace_recursive(['position' => ['location' => null, 'designation' => null, 'employment_type' => null]], $overrides));
    $this->handOver = ['handover' => ['reference' => 'HO-0001', 'handed_over_at' => '2026-12-14T09:00:00Z', 'preboarding_completed_at' => '2026-12-13T17:00:00Z']];
    $this->deliveries = fn (string $event) => WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->where('event', $event)->get();
});

it('waits for the formal hand-over on a hand-over connection, then creates the upcoming joiner from it', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)())->assertStatus(202);
    ($this->send)('evt-2', 'offer.accepted', ($this->payload)(['offer' => ['status' => 'accepted', 'accepted_at' => '2026-12-12T08:00:00Z']]))->assertStatus(202);

    expect(Employee::query()->where('source', 'rms')->count())->toBe(0)
        ->and(InboundEvent::query()->where('external_event_id', 'evt-2')->value('result'))->toMatchArray(['waiting_for' => 'candidate.handed_over'])
        ->and(RecruitmentHandOver::query()->sole()->status)->toBe('pending');

    ($this->send)('evt-3', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);

    $joiner = Employee::query()->where('source', 'rms')->sole();
    $handOver = RecruitmentHandOver::query()->sole();
    expect($joiner->lifecycle_state)->toBe(LifecycleState::Preboarding)
        ->and($handOver->status)->toBe('upcoming')
        ->and($handOver->handover_reference)->toBe('HO-0001')
        ->and($handOver->handed_over_at->toIso8601String())->toBe('2026-12-14T09:00:00+00:00')
        ->and($handOver->preboarding_completed_at->toIso8601String())->toBe('2026-12-13T17:00:00+00:00')
        ->and($handOver->offer_accepted_at)->not->toBeNull()
        ->and(($this->deliveries)('employee.created'))->toHaveCount(1);

    $this->actingAs(tenantUser($this->tenant, ['integration.view']));
    Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->assertOk()->assertSee('Handed over 14 Dec 2026');
});

it('creates the joiner from a hand-over alone, once, however often it is sent', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver))->assertOk()->assertJsonPath('data.duplicate', true);
    ($this->send)('evt-2', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);

    expect(Employee::query()->where('source', 'rms')->count())->toBe(1)
        ->and(RecruitmentHandOver::query()->count())->toBe(1)
        ->and(InboundEvent::query()->where('external_event_id', 'evt-2')->value('status'))->toBe('succeeded');
});

it('refuses a hand-over without its reference and tells the recruitment system, even before any joiner exists', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)())->assertStatus(202);

    $event = InboundEvent::query()->sole();
    $ack = ($this->deliveries)('handover.rejected')->sole();
    expect($event->status)->toBe('failed')
        ->and(Employee::query()->where('source', 'rms')->count())->toBe(0)
        ->and($ack->payload['data'])->toMatchArray(['event_id' => 'evt-1', 'event_type' => 'candidate.handed_over', 'application_id' => 'APP-0001', 'status' => 'rejected', 'reason' => 'invalid_payload'])
        ->and($ack->payload['data']['message'])->toContain('handover.reference is required');
});

it('puts a hand-over on hold with reasons that say who acts, and never sends personal data', function () {
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver + ['position' => ['department' => 'Research']]))->assertStatus(202);

    $ack = ($this->deliveries)('handover.on_hold')->sole();
    expect(InboundEvent::query()->sole()->status)->toBe('needs_review')
        ->and($ack->payload['data']['reasons'])->toBe([['code' => 'mapping', 'action_by' => 'humiq', 'message' => 'An organisation value is not known in HumIQ yet: HR is matching it.']])
        ->and($ack->payload['data'])->toMatchArray(['application_id' => 'APP-0001', 'candidate_id' => 'CAN-0001', 'handover_reference' => 'HO-0001'])
        ->and(json_encode($ack->payload))->not->toContain('asha.verma')->not->toContain('1200000')->not->toContain('Research');
});

it('files handed-over documents with their origin and fingerprint, never trusting the sender\'s verification, and asks for a correction when HR rejects one', function () {
    Storage::fake(config('humiq.documents.disk'));
    DocumentType::query()->firstOrCreate(['code' => 'OFFER'], ['name' => 'Signed offer letter', 'category' => 'employment', 'status' => 'active']);
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake(['https://files.rms.example.test/offer*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf'])]);

    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver + ['documents' => [
        ['id' => 'DOC-77', 'type' => 'offer_letter', 'file_name' => 'offer.pdf', 'url' => 'https://files.rms.example.test/offer?sig=abc', 'sha256' => hash('sha256', $pdf),
            'mime_type' => 'application/pdf', 'size_bytes' => strlen($pdf), 'verified' => true],
    ]]))->assertStatus(202);

    $entry = RecruitmentHandOver::query()->sole()->documents[0];
    $stored = EmployeeDocument::query()->sole();
    expect($entry)->toMatchArray(['id' => 'DOC-77', 'source_status' => 'verified', 'status' => 'stored', 'mime_type' => 'application/pdf'])
        ->and($stored->status)->toBe('pending')
        ->and($stored->source)->toBe('rms')->and($stored->source_reference)->toBe('DOC-77')
        ->and($stored->sha256)->toBe(hash('sha256', $pdf));

    $this->actingAs(tenantUser($this->tenant, ['*']));
    app(Documents::class)->review($stored, false, 'The signature page is missing.');

    $ack = ($this->deliveries)('document.correction_requested')->sole();
    expect($ack->payload['data']['document'])->toMatchArray(['id' => 'DOC-77', 'type' => 'offer_letter', 'sha256' => hash('sha256', $pdf)])
        ->and($ack->payload['data']['correction'])->toBe('The signature page is missing.')
        ->and($ack->payload['data']['employee_code'])->toBe(Employee::query()->where('source', 'rms')->value('employee_code'));
});

it('still takes the letter the candidate signed once they have joined, and changes nothing else', function () {
    Storage::fake(config('humiq.documents.disk'));
    DocumentType::query()->where('code', 'OFFER')->delete();
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake(['https://files.rms.example.test/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf'])]);
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);
    $employee = Employee::query()->where('source', 'rms')->sole();
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, now(), 'Joined');

    ($this->send)('evt-2', 'candidate.handed_over', ($this->payload)($this->handOver + ['candidate' => ['first_name' => 'Changed'], 'documents' => [
        ['id' => 'DOC-90', 'type' => 'offer_letter', 'file_name' => 'signed-offer-letter.pdf', 'url' => 'https://files.rms.example.test/signed?sig=abc', 'sha256' => hash('sha256', $pdf)],
        ['id' => 'DOC-91', 'type' => 'resume', 'file_name' => 'resume.pdf', 'url' => 'https://files.rms.example.test/resume?sig=abc', 'sha256' => str_repeat('a', 64)],
    ]]))->assertStatus(202);

    $stored = EmployeeDocument::query()->with('type')->where('employee_id', $employee->id)->sole();
    expect($stored->original_name)->toBe('signed-offer-letter.pdf')->and($stored->status)->toBe('pending')->and($stored->type?->code)->toBe('OFFER')
        ->and(InboundEvent::query()->where('external_event_id', 'evt-2')->sole()->status)->toBe('succeeded')
        ->and(RecruitmentHandOver::query()->sole()->documents)->toHaveCount(1)
        ->and($employee->refresh()->lifecycle_state)->toBe(LifecycleState::Joined)
        ->and($employee->person->first_name)->toBe('Asha');
});

// RMS owner, 2026-12-30: candidates' experience letters were verified in RMS but never reached HR here.
it('still takes an experience letter once they have joined and tells HR, but not a photo, a résumé or bank papers', function () {
    Storage::fake(config('humiq.documents.disk'));
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake(['https://files.rms.example.test/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf'])]);
    $hr = tenantUser($this->tenant, ['employee.view', 'employee.lifecycle', 'employee.view.all']);
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);
    $employee = Employee::query()->where('source', 'rms')->sole();
    app(LifecycleEngine::class)->transition(rmsDetailsChecked($employee), LifecycleState::Joined, now(), 'Joined');
    $document = fn (string $type) => ['id' => 'DOC-'.$type, 'type' => $type, 'file_name' => $type.'.pdf', 'url' => 'https://files.rms.example.test/'.$type, 'sha256' => hash('sha256', $pdf)];

    ($this->send)('evt-2', 'candidate.handed_over', ($this->payload)($this->handOver + ['documents' => array_map($document, ['experience_letter', 'photo', 'resume', 'bank_statement'])]))->assertStatus(202);

    $stored = EmployeeDocument::query()->with('type')->where('employee_id', $employee->id)->sole();
    expect($stored->type?->code)->toBe('EXPERIENCE_LETTER')->and($stored->status)->toBe('pending')
        ->and(NotificationDelivery::query()->where('event', 'employee.recruitment_documents_late')->where('user_id', $hr->id)->exists())->toBeTrue();
});

it('keeps one scan sent as two kinds of document under both, each fetched by its own link and never twice', function () {
    Storage::fake(config('humiq.documents.disk'));
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake(['https://files.rms.example.test/*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf'])]);
    $document = fn (string $id, string $type) => ['id' => $id, 'type' => $type, 'file_name' => $type.'.pdf', 'url' => 'https://files.rms.example.test/'.$id, 'sha256' => hash('sha256', $pdf)];
    $documents = ['documents' => [$document('DOC-1', 'experience_letter'), $document('DOC-2', 'relieving_letter'), $document('DOC-3', 'relieving_letter')]];

    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver + $documents))->assertStatus(202);
    ($this->send)('evt-2', 'candidate.handed_over', ($this->payload)($this->handOver + $documents))->assertStatus(202);

    expect(EmployeeDocument::query()->with('type')->orderBy('id')->get()->map(fn (EmployeeDocument $d) => [$d->type?->code, $d->source_reference])->all())
        ->toBe([['EXPERIENCE_LETTER', 'DOC-1'], ['RELIEVING', 'DOC-2']]);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->url() === 'https://files.rms.example.test/DOC-2');
});

it('tries a document again while RMS cannot be reached, and lists it for HR only as not received', function () {
    Storage::fake(config('humiq.documents.disk'));
    Http::fake(['https://files.rms.example.test/*' => Http::sequence()->push('', 503)->push('', 503)->push('', 404)]);
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver + ['documents' => [
        ['id' => 'DOC-1', 'type' => 'experience_letter', 'file_name' => 'letter.pdf', 'url' => 'https://files.rms.example.test/letter', 'sha256' => str_repeat('a', 64)],
    ]]))->assertStatus(202);
    $handOver = RecruitmentHandOver::query()->sole();
    $documents = app(RecruitmentDocuments::class);
    // The test queue runs at once and cannot wait, so this was the last try.
    expect($handOver->documents[0]['status'])->toBe('failed');

    $handOver->forceFill(['documents' => [['status' => 'queued'] + $handOver->documents[0]]])->save();
    expect($documents->transfer($handOver, isLastTry: false))->toBe(['stored' => 0, 'failed' => 0, 'again' => 1])
        ->and($documents->notReceived($handOver->refresh())[0])->toMatchArray(['document' => 'Experience letter', 'fetchable' => false]);

    // A link that is not valid is not worth another try.
    expect($documents->transfer($handOver, isLastTry: false))->toBe(['stored' => 0, 'failed' => 1, 'again' => 0])
        ->and($documents->notReceived($handOver->refresh())[0]['fetchable'])->toBeTrue();
});

it('waits longer before each new try, and gives the document up after the last', function (int $attempt, ?int $wait) {
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);
    $handOver = RecruitmentHandOver::query()->sole();
    $handOver->forceFill(['documents' => [['type' => 'experience_letter', 'file_name' => 'letter.pdf', 'sha256' => str_repeat('a', 64), 'event_id' => $handOver->last_inbound_event_id, 'status' => 'queued']]])->save();
    InboundEvent::query()->whereKey($handOver->last_inbound_event_id)->sole()->forceFill(['payload' => ['documents' => [['url' => 'https://files.rms.example.test/letter', 'sha256' => str_repeat('a', 64)]]]])->save();
    Http::fake(['https://files.rms.example.test/*' => Http::response('', 503)]);
    $job = (new TransferRecruitmentDocuments((int) $this->tenant->id, (int) $handOver->id))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    $job->handle(app(RecruitmentDocuments::class));

    $wait === null ? $job->assertNotReleased() : $job->assertReleased($wait);
    expect($handOver->refresh()->documents[0]['status'])->toBe($wait === null ? 'failed' : 'queued');
})->with([[1, 60], [2, 300], [3, 900], [4, null]]);

it('fetches a document again through a re-sent hand-over when its first link had expired, and never takes it twice', function () {
    // Integration closure 2026-12-16, live rehearsal finding D1: the same file in a later event was skipped as known, so a
    // document whose link expired stayed failed although the recruitment system had sent a fresh link.
    Storage::fake(config('humiq.documents.disk'));
    DocumentType::query()->firstOrCreate(['code' => 'OFFER'], ['name' => 'Signed offer letter', 'category' => 'employment', 'status' => 'active']);
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake([
        'https://files.rms.example.test/old*' => Http::response(['error' => 'expired'], 403),
        'https://files.rms.example.test/new*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
    ]);
    $documents = fn (string $link) => ['documents' => [['id' => 'DOC-77', 'type' => 'offer_letter', 'file_name' => 'offer.pdf', 'url' => "https://files.rms.example.test/{$link}?sig=x",
        'sha256' => hash('sha256', $pdf), 'mime_type' => 'application/pdf', 'size_bytes' => strlen($pdf)]]];

    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver + $documents('old')))->assertStatus(202);
    expect(RecruitmentHandOver::query()->sole()->documents[0])->toMatchArray(['status' => 'failed'])
        ->and(RecruitmentHandOver::query()->sole()->documents[0]['problem'])->toContain('HTTP 403')
        ->and(EmployeeDocument::query()->count())->toBe(0);

    ($this->send)('evt-2', 'candidate.handed_over', ($this->payload)($this->handOver + $documents('new')))->assertStatus(202);
    $entries = RecruitmentHandOver::query()->sole()->documents;
    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toMatchArray(['status' => 'stored', 'id' => 'DOC-77', 'event_id' => InboundEvent::query()->where('external_event_id', 'evt-2')->value('id')])
        ->and(EmployeeDocument::query()->sole()->sha256)->toBe(hash('sha256', $pdf));

    ($this->send)('evt-3', 'candidate.handed_over', ($this->payload)($this->handOver + $documents('new')))->assertStatus(202);
    expect(EmployeeDocument::query()->count())->toBe(1)
        ->and(RecruitmentHandOver::query()->sole()->documents)->toHaveCount(1);
    Http::assertSentCount(2);
});

it('answers where a hand-over stands, to its own connection\'s key only', function () {
    app(SettingsRepository::class)->set(JoiningReadiness::SETTING_VERIFIED, true, 'Verified documents first');
    ($this->send)('evt-1', 'candidate.handed_over', ($this->payload)($this->handOver))->assertStatus(202);
    $joiner = Employee::query()->where('source', 'rms')->sole();
    $other = rmsConnection([$this->company->id], 'handed_over', code: 'rms2');
    $unbound = app(ApiKeys::class)->issue('reader', ['integrations.read'])['plaintext'];
    actAsTenant(null);

    $this->withHeader('X-Api-Key', $this->rms['key'])->getJson('/api/v1/integrations/rms/handovers/APP-0001')->assertOk()
        ->assertJsonPath('data.status', 'upcoming')->assertJsonPath('data.handover_reference', 'HO-0001')
        ->assertJsonPath('data.employee.employee_code', $joiner->employee_code)->assertJsonPath('data.employee.lifecycle_state', 'preboarding')
        ->assertJsonPath('data.readiness.requirements.0.key', 'verified')
        ->assertJsonMissingPath('data.offered_ctc');
    $this->withHeader('X-Api-Key', $this->rms['key'])->getJson('/api/v1/integrations/rms/handovers/APP-9999')->assertNotFound();
    $this->withHeader('X-Api-Key', $other['key'])->getJson('/api/v1/integrations/rms/handovers/APP-0001')->assertForbidden();
    $this->withHeader('X-Api-Key', $other['key'])->getJson('/api/v1/integrations/rms/events/evt-1')->assertForbidden();
    $this->withHeader('X-Api-Key', $unbound)->getJson('/api/v1/integrations/rms/handovers/APP-0001')->assertForbidden();

    // Another organisation's key never finds it.
    $tenantB = provisionTenant('B');
    actAsTenant($tenantB);
    $keyB = app(ApiKeys::class)->issue('B', ['integrations.read'])['plaintext'];
    actAsTenant(null);
    $this->withHeader('X-Api-Key', $keyB)->getJson('/api/v1/integrations/rms/handovers/APP-0001')->assertNotFound();
});

it('lets a connection made before the hand-over existed switch to it', function () {
    $old = rmsConnection([$this->company->id], 'offer_released', code: 'rmsold');
    $old['system']->update(['allowed_event_types' => ['offer.released', 'offer.accepted']]);
    app(RecruitmentConnections::class)->updateSettings($old['system'], ['company_ids' => [$this->company->id], 'create_on' => 'handed_over'], $old['admin']);

    expect($old['system']->refresh()->createsJoinerOnHandOver())->toBeTrue()
        ->and($old['system']->accepts('candidate.handed_over'))->toBeTrue();
});

it('keeps the earlier triggers working for connections that use them', function () {
    $released = rmsConnection([$this->company->id], 'offer_released', code: 'rmsold');
    $body = rmsBody('old-1', 'offer.released', ($this->payload)(['application_id' => 'APP-OLD', 'candidate' => ['id' => 'CAN-OLD', 'personal_email' => 'old@example.test', 'personal_phone' => '+91 98100 00099']]));
    actAsTenant(null);
    $this->call('POST', '/api/v1/integrations/rmsold/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($released, $body, 'old-1')), $body)->assertStatus(202);
    actAsTenant($this->tenant);

    expect(RecruitmentHandOver::query()->where('application_reference', 'APP-OLD')->value('status'))->toBe('upcoming');
});

it('reports the hand-over pipeline: where each stands and how long each step took, never the offered pay', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)(['offer' => ['released_at' => '2026-12-01T09:00:00Z']]))->assertStatus(202);
    ($this->send)('evt-2', 'candidate.handed_over', ($this->payload)($this->handOver + ['offer' => ['status' => 'accepted', 'released_at' => '2026-12-01T09:00:00Z', 'accepted_at' => '2026-12-10T08:00:00Z']]))->assertStatus(202);
    $hr = tenantUser($this->tenant, ['onboarding.view']);

    $rows = app(ReportRunner::class)->execute('recruitment_hand_overs', [], $hr)->rows;
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['application' => 'APP-0001', 'handover_reference' => 'HO-0001', 'status' => 'Upcoming joiner', 'offer_released_on' => '2026-12-01',
            'offer_accepted_on' => '2026-12-10', 'handed_over_on' => '2026-12-14', 'days_release_to_acceptance' => 9, 'days_acceptance_to_hand_over' => 4, 'joined_on' => null,
            'employee_code' => Employee::query()->where('source', 'rms')->value('employee_code')])
        ->and(json_encode($rows))->not->toContain('1200000');

    $open = app(ReportLibrary::class)->find('recruitment_hand_overs_open');
    expect(app(ReportRunner::class)->execute($open['dataset'], $open['definition'], $hr)->total)->toBe(1);
    $byMonth = app(ReportLibrary::class)->find('recruitment_hand_overs_by_month');
    expect(app(ReportRunner::class)->execute($byMonth['dataset'], $byMonth['definition'], $hr)->rows[0]['month'])->toBe('2026-12');
});
