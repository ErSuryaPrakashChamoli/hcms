<?php

use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Enterprise\Models\WebhookEndpoint;
use App\Domain\Enterprise\Services\Webhooks;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\ApiKey;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationMapping;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Integration\Services\IntegrationSystems;
use App\Domain\Integration\Services\RecruitmentConnections;
use App\Domain\Integration\Support\RecruitmentConnectionKit;
use App\Domain\Integration\Support\Signature;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\People\Services\EmployeePhoto;
use App\Filament\Pages\ConnectRecruitmentSystem;
use App\Filament\Pages\RecruitmentConnection;
use App\Support\Http\HostResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\FakeHostResolver;

require_once __DIR__.'/RecruitmentTestHelpers.php';
require_once __DIR__.'/IntegrationHubTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-08 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->rms = rmsConnection([$this->company->id]);
    $this->post = function (string $body, array $headers, string $code = 'rms') {
        actAsTenant(null);
        $response = $this->call('POST', "/api/v1/integrations/{$code}/events", [], [], [], $this->transformHeadersToServerVars($headers), $body);
        $this->flushHeaders();
        actAsTenant($this->tenant);

        return $response;
    };
    $this->send = function (string $eventId, string $type, array $data, ?string $occurredAt = null) {
        $body = rmsBody($eventId, $type, $data, $occurredAt);

        return ($this->post)($body, rmsHeaders($this->rms, $body, $eventId));
    };
    // Only what this file is about: no location, designation or employment type to place.
    $this->payload = fn (array $overrides = []) => rmsPayload(array_replace_recursive(['position' => ['location' => null, 'designation' => null, 'employment_type' => null]], $overrides));
});

// ── Configuration ─────────────────────────────────────────────────────────────────────────────────────────────────────

it('connects a recruitment system in one step: bound key, signing secret, bound receiver, settings', function () {
    $system = $this->rms['system'];
    $key = ApiKey::query()->find($system->api_key_id);
    $endpoint = $this->rms['endpoint'];

    expect($system->kind)->toBe('recruitment')->and($system->require_signature)->toBeTrue()->and($system->isActive())->toBeTrue()
        ->and($system->allowed_event_types)->toBe(['offer.released', 'offer.accepted', 'offer.revised', 'offer.withdrawn', 'offer.declined', 'joining.date_changed', 'candidate.updated', 'candidate.handed_over',
            'separation.raised', 'separation.withdrawn'])
        ->and($system->settings)->toMatchArray(['company_ids' => [$this->company->id], 'create_on' => 'offer_released', 'invite_preboarding' => true, 'webhook_endpoint_id' => $endpoint->id])
        ->and($key->scopes)->toBe(['integrations.write', 'integrations.read'])
        ->and($key->secret_hash)->toBe(hash('sha256', explode('.', $this->rms['key'], 2)[1]))
        ->and($endpoint->integration_system_id)->toBe($system->id)->and($endpoint->events)->toBe(RecruitmentConnections::WEBHOOK_EVENTS)
        ->and($endpoint->secret)->toBe($this->rms['webhook_secret'])
        // Stored encrypted or hashed, never in clear text.
        ->and(DB::table('integration_systems')->where('id', $system->id)->value('inbound_secret'))->not->toBe($this->rms['secret'])
        ->and(DB::table('webhook_endpoints')->where('id', $endpoint->id)->value('secret'))->not->toBe($this->rms['webhook_secret'])
        ->and($system->toArray())->not->toHaveKey('inbound_secret');
});

it('refuses to connect without the integration, API key and webhook rights, and without a company', function () {
    $user = tenantUser($this->tenant, ['integration.manage']);
    expect(fn () => app(RecruitmentConnections::class)->connect(['code' => 'rms2', 'name' => 'X', 'company_ids' => [$this->company->id], 'create_on' => 'offer_released'], $user))
        ->toThrow(IntegrationRejected::class);
    expect(fn () => app(RecruitmentConnections::class)->connect(['code' => 'rms2', 'name' => 'X', 'company_ids' => [], 'create_on' => 'offer_released'], $this->rms['admin']))
        ->toThrow(IntegrationRejected::class, 'Choose at least one company');
});

it('runs the Connect wizard and shows the credentials once', function () {
    $this->actingAs($this->rms['admin']);
    Livewire::test(ConnectRecruitmentSystem::class)
        ->set('data.name', 'Second RMS')->set('data.code', 'rms-two')->set('data.company_ids', [$this->company->id])
        ->set('data.create_on', 'offer_accepted')->set('data.webhook_url', 'https://rms2.example.test/api/v1/hooks/humiq/hq_abcdefghijklmnopqrstuvwxyz123456')
        ->call('connect')
        ->assertHasNoErrors()
        ->assertSee('Enter these in the recruitment system')
        ->assertSet('credentials.code', 'rms-two');

    $system = IntegrationSystem::query()->where('code', 'rms-two')->sole();
    expect($system->createsJoinerOnAcceptance())->toBeTrue();
});

it('changes the companies and the trigger, pauses and resumes', function () {
    $other = Company::factory()->create(['name' => 'Other Co']);
    $connections = app(RecruitmentConnections::class);
    $connections->updateSettings($this->rms['system'], ['company_ids' => [$this->company->id, $other->id], 'create_on' => 'offer_accepted'], $this->rms['admin']);
    expect($this->rms['system']->refresh()->permittedCompanyIds())->toBe([$this->company->id, $other->id])->and($this->rms['system']->createsJoinerOnAcceptance())->toBeTrue()
        ->and($this->rms['system']->setting('webhook_endpoint_id'))->toBe($this->rms['endpoint']->id);

    $connections->setActive($this->rms['system'], false, $this->rms['admin']);
    ($this->send)('evt-1', 'offer.released', ($this->payload)())->assertStatus(409)->assertJsonPath('code', 'integration_inactive');
    expect($this->rms['endpoint']->refresh()->status)->toBe('paused');
    $connections->setActive($this->rms['system'], true, $this->rms['admin']);
    ($this->send)('evt-1', 'offer.released', ($this->payload)())->assertStatus(202);
});

it('rotates the API key and the signing secret: the old ones stop at once', function () {
    $oldKey = $this->rms['key'];
    $newKey = app(RecruitmentConnections::class)->rotateApiKey($this->rms['system'], $this->rms['admin'], 'Leaked in a log');
    ($this->send)('evt-1', 'offer.released', ($this->payload)())->assertStatus(401);
    $this->rms['key'] = $newKey;
    ($this->send)('evt-1', 'offer.released', ($this->payload)())->assertStatus(202);

    $newSecret = app(IntegrationSystems::class)->rotateSecret($this->rms['system']->refresh(), $this->rms['admin']);
    ($this->send)('evt-2', 'offer.revised', ($this->payload)())->assertStatus(401)->assertJsonPath('code', 'invalid_signature');
    $this->rms['secret'] = $newSecret;
    ($this->send)('evt-2', 'offer.revised', ($this->payload)())->assertStatus(202);
    expect($oldKey)->not->toBe($newKey);
});

it('gives each organisation its own connection: the same code elsewhere is another connection', function () {
    $other = provisionTenant();
    actAsTenant($other);
    $company = Company::factory()->create();
    $theirs = rmsConnection([$company->id]);
    actAsTenant($this->tenant);

    // Our key cannot post to their connection, and theirs cannot reach ours: the key decides the organisation.
    $body = rmsBody('evt-x', 'offer.released', ($this->payload)());
    ($this->post)($body, rmsHeaders(['key' => $theirs['key'], 'secret' => $this->rms['secret']], $body, 'evt-x'))->assertStatus(401)->assertJsonPath('code', 'invalid_signature');
    ($this->post)($body, rmsHeaders($theirs, $body, 'evt-x'))->assertStatus(202);
    expect(InboundEvent::query()->count())->toBe(0);
    actAsTenant($other);
    expect(InboundEvent::query()->count())->toBe(1);
});

it('issues the webhook secret before the receiver URL is known, and holds webhooks until it is entered', function () {
    // RecruitmentEdge saves its connection only with all three secrets and shows its receiver URL afterwards.
    $rms = rmsConnection([$this->company->id], webhookUrl: null, code: 'rms2');
    expect($rms['webhook_secret'])->toStartWith('whsec_')->and($rms['endpoint']->awaitingUrl())->toBeTrue()
        ->and(app(RecruitmentConnections::class)->health($rms['system'])['state'])->toBe('receiver_missing');

    Http::fake(['*' => Http::response('', 202)]);
    $body = rmsBody('evt-9', 'offer.released', ($this->payload)());
    ($this->post)($body, rmsHeaders($rms, $body, 'evt-9'), 'rms2')->assertStatus(202);
    $delivery = WebhookDelivery::query()->where('webhook_endpoint_id', $rms['endpoint']->id)->sole();
    $webhooks = app(Webhooks::class);
    expect($webhooks->deliver($delivery->id))->toBe('skipped')
        ->and($delivery->refresh()->only(['status', 'attempts']))->toBe(['status' => 'pending', 'attempts' => 0])
        ->and(fn () => $webhooks->sendTest($rms['endpoint']->refresh()))->toThrow(RuntimeException::class, 'receiver URL');
    Http::assertNothingSent();

    app(RecruitmentConnections::class)->setWebhook($rms['system'], 'https://rms.example.test/api/v1/hooks/humiq/hq_receiveraddedlater0000000000000', $rms['admin']);
    expect($webhooks->deliverDue()['delivered'])->toBe(1)
        ->and(app(RecruitmentConnections::class)->health($rms['system']->refresh())['state'])->toBe('connected');
    Http::assertSent(fn ($request) => $request->header('X-HumIQ-Signature')[0] === Signature::sign($rms['webhook_secret'], $request->header('X-HumIQ-Timestamp')[0], $request->body()));
});

// ── Connection test ───────────────────────────────────────────────────────────────────────────────────────────────────

it('answers a signed connection test with 200, stores nothing and sends no webhook', function () {
    $body = rmsBody('ping-1', 'connection.test', ['source' => 'rms']);
    ($this->post)($body, rmsHeaders($this->rms, $body, 'ping-1'))->assertOk()
        ->assertJsonPath('data.status', 'connected')->assertJsonPath('data.test', true)->assertJsonPath('data.integration.code', 'rms')->assertJsonPath('data.integration.kind', 'recruitment');

    expect(InboundEvent::query()->count())->toBe(0)->and(WebhookDelivery::query()->count())->toBe(0)
        ->and($this->rms['system']->refresh()->last_tested_at)->not->toBeNull();
});

it('refuses a connection test with a bad signature, an old timestamp, a wrong key or a paused connection', function () {
    $body = rmsBody('ping-1', 'connection.test', ['source' => 'rms']);
    ($this->post)($body, rmsHeaders(['key' => $this->rms['key'], 'secret' => 'whsec_wrong'], $body, 'ping-1'))->assertStatus(401)->assertJsonPath('code', 'invalid_signature');
    ($this->post)($body, rmsHeaders($this->rms, $body, 'ping-1', now()->subMinutes(20)->getTimestamp()))->assertStatus(401)->assertJsonPath('code', 'stale_timestamp');

    $stranger = app(ApiKeys::class)->issue('Other', ['integrations.write']);
    ($this->post)($body, rmsHeaders(['key' => $stranger['plaintext'], 'secret' => $this->rms['secret']], $body, 'ping-1'))->assertStatus(403)->assertJsonPath('code', 'forbidden');
    ($this->post)($body, ['X-Api-Key' => 'pk_nope.nope'] + rmsHeaders($this->rms, $body, 'ping-1'))->assertStatus(401);

    $this->rms['system']->update(['status' => 'paused']);
    ($this->post)($body, rmsHeaders($this->rms, $body, 'ping-1'))->assertStatus(409);
    expect($this->rms['system']->refresh()->last_tested_at)->toBeNull();
});

// ── Security ──────────────────────────────────────────────────────────────────────────────────────────────────────────

it('takes recruitment events only from a recruitment integration', function () {
    $erp = hubIntegration('erp');
    $body = hubEvent('evt-1', 'offer.released', ($this->payload)());
    actAsTenant(null);
    $this->call('POST', '/api/v1/integrations/erp/events', [], [], [], $this->transformHeadersToServerVars(hubHeaders($erp['secret'], $body, $erp['key'])), $body)
        ->assertStatus(403)->assertJsonPath('code', 'forbidden');
    actAsTenant($this->tenant);
    expect(InboundEvent::query()->count())->toBe(0);
});

it('reports the event status with the joiner over the API, for the same organisation only', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)());
    $employee = Employee::query()->where('source', 'rms')->sole();
    actAsTenant(null);
    $this->withHeader('X-Api-Key', $this->rms['key'])->getJson('/api/v1/integrations/rms/events/evt-1')->assertOk()
        ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.employee.code', $employee->employee_code)->assertJsonPath('data.error_code', null);
});

it('shows a data-scoped reader only the hand-overs and joiner codes inside their access scope', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)());
    $employee = Employee::query()->where('source', 'rms')->sole();
    $other = Company::factory()->create(['code' => 'OTHER']);
    $scoped = tenantUser($this->tenant, ['integration.view']);
    app(AccessScopes::class)->assign($scoped, ['company' => [$other->id]], 'Other company only');

    $this->actingAs($scoped);
    expect(RecruitmentHandOver::query()->count())->toBe(0)
        // The integration's own lookups are system decisions and still see the hand-over.
        ->and(RecruitmentHandOver::forEmployee($employee))->not->toBeNull();
    Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->assertOk()->assertDontSee($employee->employee_code);

    $this->actingAs(tenantUser($this->tenant, ['integration.view']));
    expect(RecruitmentHandOver::query()->count())->toBe(1);
    Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->assertOk()->assertSee($employee->employee_code);
});

// ── Webhooks ──────────────────────────────────────────────────────────────────────────────────────────────────────────

it('signs the webhook with the connection\'s webhook secret and keeps the delivery id stable across retries', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)());
    $delivery = WebhookDelivery::query()->where('event', 'employee.created')->sole();
    Http::fake(['https://rms.example.test/*' => Http::sequence()->push('', 503)->push('{"status":"accepted"}', 202)]);

    $webhooks = app(Webhooks::class);
    expect($webhooks->deliver($delivery->id))->toBe('retrying');
    $this->travel(3)->minutes();
    expect($webhooks->deliver($delivery->id))->toBe('delivered');

    $requests = Http::recorded()->map(fn ($pair) => $pair[0]);
    expect($requests)->toHaveCount(2);
    foreach ($requests as $request) {
        $body = json_decode($request->body(), true);
        expect($request->header('X-HumIQ-Delivery')[0])->toBe($delivery->event_id)->and($body['id'])->toBe($delivery->event_id)
            ->and($request->header('X-HumIQ-Event')[0])->toBe('employee.created')
            ->and(Webhooks::verify($this->rms['webhook_secret'], $request->header('X-HumIQ-Timestamp')[0], $request->body(), $request->header('X-HumIQ-Signature')[0]))->toBeTrue();
    }
});

it('sends an integration-bound receiver only the joiners its integration handed over; other endpoints keep their payload', function () {
    $general = WebhookEndpoint::create(['name' => 'ERP', 'url' => 'https://erp.example.test/hook', 'secret' => 'whsec_erp', 'events' => ['employee.created'], 'status' => 'active']);
    employeeWithUser(); // hired by HR: employee.created through HireEmployeeAction
    expect(WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->count())->toBe(0)
        ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $general->id)->count())->toBe(1);

    ($this->send)('evt-1', 'offer.released', ($this->payload)());
    $general = WebhookDelivery::query()->where('webhook_endpoint_id', $general->id)->latest('id')->first()->payload['data'];
    expect($general)->toHaveKeys(['employee_id', 'employee_code', 'expected_joining_date', 'source', 'external_references'])
        ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->count())->toBe(1);
});

it('delivers the events about one joiner in order, and a failure never undoes HumIQ\'s change', function () {
    $rmsAnswers = 500;
    Http::fake(['https://rms.example.test/*' => function () use (&$rmsAnswers) {
        return Http::response('', $rmsAnswers);
    }]);
    ($this->send)('evt-1', 'offer.released', ($this->payload)());
    ($this->send)('evt-2', 'joining.date_changed', ($this->payload)(['offer' => ['expected_joining_date' => '2027-01-11']]));
    $employee = Employee::query()->where('source', 'rms')->sole();
    expect($employee->expected_joining_date->toDateString())->toBe('2027-01-11');

    [$created, $moved] = WebhookDelivery::query()->where('webhook_endpoint_id', $this->rms['endpoint']->id)->orderBy('id')->get()->all();
    $webhooks = app(Webhooks::class);
    $created->update(['attempts' => 4]);
    expect($webhooks->deliver($created->id))->toBe('dead_letter')
        ->and($webhooks->deliver($moved->id))->toBe('skipped')->and($moved->refresh()->attempts)->toBe(0)
        ->and($webhooks->waitsBehind($moved))->toBeTrue();

    $rmsAnswers = 202;
    $webhooks->replay($created->refresh()->load('endpoint'), $this->rms['admin']);
    expect($webhooks->deliver($created->id))->toBe('delivered');
    $this->travel(2)->minutes();
    expect($webhooks->deliver($moved->id))->toBe('delivered')->and($employee->refresh()->expected_joining_date->toDateString())->toBe('2027-01-11');
});

// ── Compensation and payroll ─────────────────────────────────────────────────────────────────────────────────────────

it('keeps the offered pay for HR only: the joiner is not in payroll, and HR drafts the salary', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)());
    $employee = Employee::query()->where('source', 'rms')->sole();
    expect($employee->lifecycle_state->isPayrollEligible())->toBeFalse()
        ->and(CompensationChange::query()->count())->toBe(0)
        ->and(EmployeeSalaryAssignment::query()->where('employee_id', $employee->id)->count())->toBe(0);

    $this->actingAs($hr = tenantUser($this->tenant, ['*']));
    $structure = SalaryStructure::query()->first();
    $handOver = RecruitmentHandOver::query()->sole();
    $page = Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])->assertOk()->assertSee($employee->employee_code);
    expect($structure)->not->toBeNull();
    $page->callAction('draftSalary', ['salary_structure_id' => $structure->id, 'ctc_annual' => 1200000, 'effective_from' => '2026-12-28', 'submit' => false], ['handOver' => $handOver->id]);
    expect(CompensationChange::query()->where('employee_id', $employee->id)->value('status'))->toBe('draft');
});

// ── Documents ─────────────────────────────────────────────────────────────────────────────────────────────────────────

it('fetches the documents in the background, checks their fingerprint and files them for HR to verify', function () {
    Storage::fake(config('humiq.documents.disk'));
    DocumentType::query()->firstOrCreate(['code' => 'OFFER'], ['name' => 'Signed offer letter', 'category' => 'employment', 'status' => 'active']);
    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
    Http::fake([
        'https://files.rms.example.test/offer*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
        'https://files.rms.example.test/tampered*' => Http::response($pdf.'x', 200),
    ]);
    ($this->send)('evt-1', 'offer.released', ($this->payload)(['documents' => [
        ['type' => 'offer_letter', 'file_name' => 'offer.pdf', 'url' => 'https://files.rms.example.test/offer?sig=abc', 'sha256' => hash('sha256', $pdf)],
        ['type' => 'experience_letter', 'file_name' => 'exp.pdf', 'url' => 'https://files.rms.example.test/tampered?sig=abc', 'sha256' => hash('sha256', $pdf.'y')],
        ['type' => 'salary_slip', 'file_name' => 'slip.pdf', 'url' => 'https://files.rms.example.test/offer?sig=x', 'sha256' => str_repeat('a', 64)],
        ['type' => 'resume', 'file_name' => 'cv.pdf', 'url' => 'not a url', 'sha256' => 'x'],
    ]]));

    $employee = Employee::query()->where('source', 'rms')->sole();
    $docs = collect(RecruitmentHandOver::query()->sole()->documents)->keyBy('type');
    expect($docs['offer_letter']['status'])->toBe('stored')
        ->and($docs['experience_letter']['status'])->toBe('failed')->and($docs['experience_letter']['problem'])->toContain('SHA-256')
        ->and($docs['salary_slip']['status'])->toBe('refused')
        ->and($docs['resume']['status'])->toBe('refused')
        ->and(json_encode($docs))->not->toContain('sig=abc');
    $stored = EmployeeDocument::query()->with('type')->where('employee_id', $employee->id)->sole();
    expect($stored->status)->toBe('pending')->and($stored->type?->code)->toBe('OFFER')
        ->and($employee->lifecycle_state)->toBe(LifecycleState::Preboarding);
});

it('keeps the candidate\'s photo from the recruitment system as their passport-size photograph, shown beside their name', function () {
    Storage::fake(config('humiq.documents.disk'));
    $photo = UploadedFile::fake()->image('photo.jpg', 40, 40)->getContent();
    Http::fake(['https://files.rms.example.test/photo*' => Http::response($photo, 200, ['Content-Type' => 'image/jpeg'])]);
    ($this->send)('evt-1', 'offer.released', ($this->payload)(['documents' => [
        ['type' => 'photo', 'file_name' => 'photo.jpg', 'url' => 'https://files.rms.example.test/photo?sig=abc', 'sha256' => hash('sha256', $photo)],
    ]]));

    $employee = Employee::query()->where('source', 'rms')->sole();
    $stored = EmployeeDocument::query()->with('type')->where('employee_id', $employee->id)->sole();
    expect(collect(RecruitmentHandOver::query()->sole()->documents)->sole()['status'])->toBe('stored')
        ->and($stored->type?->code)->toBe('PHOTOGRAPH')->and($stored->status)->toBe('pending');

    $this->actingAs(tenantUser($this->tenant, ['employee.view', 'document.view']));
    $this->get(app(EmployeePhoto::class)->url($employee->fresh()))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

it('never fetches a document from a private address', function () {
    Storage::fake(config('humiq.documents.disk'));
    $this->app->instance(HostResolver::class, new FakeHostResolver(['internal.rms.test' => ['10.0.0.5']]));
    Http::fake();
    ($this->send)('evt-1', 'offer.released', ($this->payload)(['documents' => [
        ['type' => 'offer_letter', 'file_name' => 'offer.pdf', 'url' => 'https://internal.rms.test/offer', 'sha256' => str_repeat('b', 64)],
    ]]));

    $doc = RecruitmentHandOver::query()->sole()->documents[0];
    expect($doc['status'])->toBe('failed')->and($doc['problem'])->toContain('Blocked')
        ->and(EmployeeDocument::query()->count())->toBe(0)->and(Employee::query()->where('source', 'rms')->count())->toBe(1);
    Http::assertNothingSent();
});

// ── Monitoring page ───────────────────────────────────────────────────────────────────────────────────────────────────

it('shows the connection\'s health, events and needs-review answers to HR without secrets', function () {
    ($this->send)('evt-1', 'offer.released', ($this->payload)(['position' => ['department' => 'Research']]));
    $event = InboundEvent::query()->sole();
    $this->actingAs($this->rms['admin']->fresh());
    $admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($admin);

    $health = app(RecruitmentConnections::class)->health($this->rms['system']);
    expect($health['state'])->toBe('connected')->and($health['counts'])->toMatchArray(['total' => 1, 'needs_review' => 1])
        ->and(json_encode($health))->not->toContain($this->rms['secret']);

    $engineering = Department::query()->where('code', 'ENG')->sole();
    Livewire::test(RecruitmentConnection::class, ['system' => $this->rms['system']->id])
        ->assertOk()->assertSee('APP-0001')->assertDontSee($this->rms['secret'])->assertDontSee($this->rms['webhook_secret'])->assertDontSee('asha.verma')
        ->callTableAction('answer', $event, ['map_0' => $engineering->id]);

    expect($event->refresh()->status)->toBe('succeeded')
        ->and(IntegrationMapping::query()->where('external_value', 'Research')->value('humiq_id'))->toBe($engineering->id);
});

it('refuses the connection page for another organisation\'s or a non-recruitment integration', function () {
    $erp = hubIntegration('erp');
    $this->actingAs(tenantUser($this->tenant, ['integration.view']));
    $this->get(RecruitmentConnection::getUrl(['system' => $erp['system']->id]))->assertNotFound();
    $this->get(RecruitmentConnection::getUrl(['system' => $this->rms['system']->id]))->assertOk();
    $this->actingAs(tenantUser($this->tenant, ['employee.view']));
    $this->get(RecruitmentConnection::getUrl(['system' => $this->rms['system']->id]))->assertForbidden();
});

it('writes a connection kit from the implemented contract, without secrets', function () {
    $kit = RecruitmentConnectionKit::markdown($this->rms['system'], $this->rms['endpoint']->url);
    expect($kit)->toContain('/api/v1/integrations/rms/events')->toContain('connection.test')->toContain('X-HumIQ-Signature')
        ->toContain('employee.not_joined')->toContain('company_not_permitted')->toContain('hash_hmac')->toContain('createHmac')
        ->not->toContain($this->rms['secret'])->not->toContain($this->rms['key'])->not->toContain((string) $this->rms['webhook_secret'])
        ->not->toContain('hq_abcdefghijklmnopqrstuvwxyz123456');
});

it('keeps the published connection kit and the OpenAPI description in step with the code', function () {
    $this->artisan('humiq:rms-kit --check')->assertSuccessful();
    $this->artisan('humiq:openapi --check')->assertSuccessful();
});
