<?php

use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\Letters;
use App\Domain\Letters\Services\LetterSigning;
use App\Domain\Letters\Support\ESign\RestSignatureDriver;
use App\Domain\Letters\Support\LetterSigningTaskSource;
use App\Filament\Resources\Letters\Pages\ViewLetter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

require_once __DIR__.'/../../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../../Performance/PerformanceTestHelpers.php';

/*
| Documents and letters — the generic external e-sign REST adapter (RestSignatureDriver), tested ONLY with Http::fake: it is
| not verified against any live provider. Inactive without its .env keys; starts a request with the letter, its hash and the
| signers in order; accepts a callback only with a valid, fresh HMAC signature, and then follows the provider's statuses
| up to storing the provider's signed PDF as a new file.
*/

const ESIGN_REST_BASE = 'https://esign.example.com/v1';

const ESIGN_REST_SECRET = 'test-webhook-secret';

beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local', 'humiq.letters.esign.driver' => 'rest',
        'humiq.letters.esign.drivers.rest' => ['base_url' => null, 'api_token' => null, 'webhook_secret' => null, 'timeout' => 5, 'tolerance_seconds' => 300]]);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['letter.issue', 'letter.view', 'employee.view'], ['name' => 'Hema HR']);
    $this->actingAs($this->hr);
    $this->employee = activeEmployee(null, ['document.own', 'employee.self', 'task.view']);
    $this->director = tenantUser($this->tenant, ['task.view'], ['name' => 'Dana Director']);
    $this->letter = esignRestLetter($this->employee, $this->hr);
    $this->signing = app(LetterSigning::class);
});

function esignRestLetter(Employee $employee, User $issuer): Letter
{
    $template = LetterTemplate::create(['name' => 'Offer '.Str::random(4), 'code' => 'ESREST_'.strtoupper(Str::random(5)), 'type' => 'offer', 'format' => LetterTemplate::HTML,
        'subject' => 'Offer for {{ employee.name }}', 'body' => '<p>Dear {{ employee.first_name }}, welcome aboard.</p>', 'requires_approval' => false]);
    $letters = app(Letters::class);

    return $letters->issue($letters->generate($template, $employee, [], $issuer), $issuer);
}

function esignRestConfigure(): void
{
    config(['humiq.letters.esign.drivers.rest.base_url' => ESIGN_REST_BASE, 'humiq.letters.esign.drivers.rest.api_token' => 'test-api-token',
        'humiq.letters.esign.drivers.rest.webhook_secret' => ESIGN_REST_SECRET]);
}

/** Posts a callback to /webhooks/esign/rest the way a provider would, signed unless told otherwise. */
function esignRestCallback(array $payload, ?string $signature = null, ?int $timestamp = null)
{
    $body = json_encode($payload);
    $timestamp ??= now()->timestamp;
    $signature ??= RestSignatureDriver::sign($body, $timestamp, ESIGN_REST_SECRET);

    return test()->call('POST', '/webhooks/esign/rest', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_ESIGN_TIMESTAMP' => (string) $timestamp, 'HTTP_X_ESIGN_SIGNATURE' => $signature], $body);
}

it('stays inactive until all of its keys are set, so e-signing is not offered', function () {
    $driver = app(RestSignatureDriver::class);
    expect($driver->available())->toBeFalse()->and($this->signing->available())->toBeFalse()
        ->and(fn () => $this->signing->start($this->letter, $this->hr, [$this->director->id], false))->toThrow(RuntimeException::class, 'not set up');
    Livewire::test(ViewLetter::class, ['record' => $this->letter->id])->assertActionHidden('esign');

    config(['humiq.letters.esign.drivers.rest.base_url' => ESIGN_REST_BASE, 'humiq.letters.esign.drivers.rest.api_token' => 'test-api-token']);
    expect($driver->available())->toBeFalse();
    config(['humiq.letters.esign.drivers.rest.base_url' => 'http://esign.example.com', 'humiq.letters.esign.drivers.rest.webhook_secret' => ESIGN_REST_SECRET]);
    expect($driver->available())->toBeFalse();
    esignRestConfigure();
    expect($driver->available())->toBeTrue()->and($driver->signsInHumiq())->toBeFalse();

    // Without its keys the callback endpoint answers "unknown" and reads nothing.
    config(['humiq.letters.esign.drivers.rest.webhook_secret' => null]);
    esignRestCallback(['id' => 'x', 'status' => 'completed'])->assertNotFound()->assertJson(['status' => 'unknown_driver']);
});

it('starts a request at the provider with the issued letter, its hash and the signers in order', function () {
    esignRestConfigure();
    Http::fake([ESIGN_REST_BASE.'/signing-requests' => Http::sequence()->push(['id' => 'prov-123'], 201)->push(['error' => 'bad'], 422)]);

    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], true, 10);
    $file = app(Letters::class)->file($this->letter);

    expect($request->driver)->toBe('rest')->and($request->provider_reference)->toBe('prov-123')
        ->and($request->document_sha256)->toBe(hash('sha256', $file['content']));
    Http::assertSent(function (Request $sent) use ($request, $file) {
        $data = $sent->data();

        return $sent->method() === 'POST' && $sent->url() === ESIGN_REST_BASE.'/signing-requests'
            && $sent->hasHeader('Authorization', 'Bearer test-api-token')
            && $sent->hasHeader('Idempotency-Key', "humiq-{$this->tenant->id}-{$request->id}")
            && $data['reference'] === "humiq-{$this->tenant->id}-{$request->id}"
            && $data['document']['sha256'] === $request->document_sha256
            && base64_decode($data['document']['content_base64']) === $file['content']
            && $data['document']['mime'] === 'text/html'
            && array_map(fn (array $s) => [$s['order'], $s['name'], $s['role']], $data['signers']) === [[1, 'Dana Director', 'company'], [2, $request->signers[1]->name, 'employee']]
            && $data['sequential'] === true
            && $data['expires_at'] === $request->expires_at->toIso8601String()
            && str_ends_with($data['callback_url'], '/webhooks/esign/rest');
    });
    // People sign at the provider: nothing waits in HumIQ's task lists.
    expect(app(LetterSigningTaskSource::class)->tasksFor($this->director, null))->toHaveCount(0);

    // A provider that refuses leaves nothing behind.
    $second = esignRestLetter($this->employee, $this->hr);
    expect(fn () => $this->signing->start($second, $this->hr, [$this->director->id], false))->toThrow(RuntimeException::class, 'HTTP 422')
        ->and(LetterSigningRequest::query()->where('letter_id', $second->id)->exists())->toBeFalse();
});

it('applies only callbacks with a valid, fresh signature, then stores the provider\'s signed PDF as a new file', function () {
    esignRestConfigure();
    $pdf = "%PDF-1.4\n% signed at the provider\n";
    Http::fake([
        ESIGN_REST_BASE.'/signing-requests' => Http::response(['id' => 'prov-777'], 201),
        ESIGN_REST_BASE.'/signing-requests/prov-777/signed-document' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
    ]);
    $request = $this->signing->start($this->letter, $this->hr, [$this->director->id], true);
    $firstSigned = ['id' => 'prov-777', 'status' => 'pending', 'event_id' => 'evt-1', 'signers' => [['order' => 1, 'status' => 'signed', 'signed_at' => '2026-09-21T09:30:00+00:00'], ['order' => 2, 'status' => 'pending']]];

    // Refused before anything is read: a wrong signature, a stale timestamp, no signature at all.
    esignRestCallback($firstSigned, 'sha256='.str_repeat('0', 64))->assertUnauthorized()->assertJson(['status' => 'bad_signature']);
    esignRestCallback($firstSigned, null, now()->subMinutes(10)->timestamp)->assertUnauthorized()->assertJson(['status' => 'stale']);
    test()->call('POST', '/webhooks/esign/rest', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($firstSigned))->assertUnauthorized()->assertJson(['status' => 'unsigned']);
    esignRestCallback(['id' => 'unknown-ref', 'status' => 'pending'])->assertNotFound()->assertJson(['status' => 'unknown_request']);
    expect(LetterSigner::query()->where('letter_signing_request_id', $request->id)->where('status', 'signed')->count())->toBe(0);

    // Callbacks carry no tenant: the request is found by the provider's reference and updated in its own tenant.
    app(TenantContext::class)->clear();
    esignRestCallback($firstSigned)->assertOk()->assertJson(['status' => 'applied']);
    esignRestCallback($firstSigned)->assertOk();
    actAsTenant($this->tenant);
    $director = LetterSigner::query()->where('letter_signing_request_id', $request->id)->where('position', 1)->sole();
    expect($director->status)->toBe('signed')->and($director->signed_at->toIso8601String())->toBe('2026-09-21T09:30:00+00:00')
        ->and($request->refresh()->status)->toBe('pending');

    app(TenantContext::class)->clear();
    esignRestCallback(['id' => 'prov-777', 'status' => 'completed', 'event_id' => 'evt-2', 'signers' => [['order' => 1, 'status' => 'signed'], ['order' => 2, 'status' => 'signed', 'signed_at' => '2026-09-21T10:00:00+00:00']]])->assertOk();
    actAsTenant($this->tenant);

    $request->refresh();
    expect($request->status)->toBe('completed')->and($request->signed_sha256)->toBe(hash('sha256', $pdf))
        ->and(Storage::disk('local')->get($request->signed_file_path))->toBe($pdf)
        ->and(EmployeeDocument::query()->findOrFail($request->signed_document_id)->sha256)->toBe(hash('sha256', $pdf))
        ->and(EmployeeDocument::query()->findOrFail($this->letter->document_id)->status)->not->toBe('archived');
    Http::assertSent(fn (Request $sent) => $sent->url() === ESIGN_REST_BASE.'/signing-requests/prov-777/signed-document' && $sent->hasHeader('Authorization', 'Bearer test-api-token'));

    // A closed request ignores later reports.
    esignRestCallback(['id' => 'prov-777', 'status' => 'cancelled'])->assertOk();
    expect($request->refresh()->status)->toBe('completed');
});

it('closes the request when the provider reports a decline, and cancels at the provider from HumIQ', function () {
    esignRestConfigure();
    Http::fake([
        ESIGN_REST_BASE.'/signing-requests' => Http::sequence()->push(['id' => 'prov-a'], 201)->push(['id' => 'prov-b'], 201),
        ESIGN_REST_BASE.'/signing-requests/prov-b/cancel' => Http::response(['status' => 'cancelled'], 200),
    ]);
    $declined = $this->signing->start($this->letter, $this->hr, [$this->director->id], false);
    esignRestCallback(['id' => 'prov-a', 'status' => 'declined', 'signers' => [['order' => 1, 'status' => 'declined', 'declined_at' => '2026-09-21T09:10:00+00:00', 'reason' => 'Wrong grade']]])->assertOk();
    expect($declined->refresh()->status)->toBe('declined')->and($declined->close_reason)->toBe('Wrong grade');

    $cancelled = $this->signing->start($this->letter, $this->hr, [$this->director->id], false);
    $this->signing->cancel($cancelled, $this->hr, 'Sent by mistake');
    expect($cancelled->refresh()->status)->toBe('cancelled');
    Http::assertSent(fn (Request $sent) => $sent->url() === ESIGN_REST_BASE.'/signing-requests/prov-b/cancel' && $sent['reason'] === 'Sent by mistake');
});
