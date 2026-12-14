<?php

use App\Domain\Employment\Models\Employee;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use Illuminate\Support\Facades\Log;

/*
 * HCM programme (API policy, docs/api/versioning-and-deprecation.md): a deprecated route works as before and says so
 * (Deprecation, Sunset, Link to its successor); other routes carry none of it. Calls are logged with the key's prefix only.
 */

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    Company::factory()->create(['code' => 'ACME']);
    Department::factory()->create(['code' => 'ENG']);
    Designation::factory()->create(['code' => 'SE']);
    Employee::factory()->create(['employee_code' => 'EMP00001']);
    $this->key = app(ApiKeys::class)->issue('RMS', ['rms.write', 'rms.read', 'employees.read']);
    auth()->logout();
    actAsTenant(null);
});

it('marks the legacy pre-employee intake deprecated, with its sunset and successor, and still serves it', function () {
    config(['humiq.api.deprecation_policy_url' => 'https://docs.example.test/api/deprecation']);
    Log::spy();
    $payload = [
        'person' => ['first_name' => 'Kiran', 'last_name' => 'Rao', 'personal_email' => 'kiran@example.test'],
        'offer' => ['external_reference' => 'OFFER-7', 'expected_joining_date' => now()->addDays(10)->toDateString(), 'accepted_at' => now()->toDateString()],
        'position' => ['company_code' => 'ACME', 'department_code' => 'ENG', 'designation_code' => 'SE'],
    ];

    $response = $this->withHeader('X-Api-Key', $this->key['plaintext'])->postJson('/api/v1/pre-employees', $payload)->assertCreated();

    expect($response->headers->get('Deprecation'))->toBe('@'.strtotime('2026-12-14 00:00:00 UTC'))
        ->and($response->headers->get('Sunset'))->toBe('Fri, 31 Dec 2027 23:59:59 GMT')
        ->and($response->headers->get('Link'))->toContain('rel="successor-version"')->toContain('/api/v1/integrations/{system}/events')
        ->toContain('<https://docs.example.test/api/deprecation>; rel="deprecation"');
    $prefix = strstr($this->key['plaintext'], '.', true);
    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => $message === 'Deprecated API route called'
        && $context['key'] === $prefix && ! str_contains(json_encode($context), $this->key['plaintext']));
});

it('adds nothing to routes that are not deprecated', function () {
    $response = $this->withHeader('X-Api-Key', $this->key['plaintext'])->getJson('/api/v1/employees')->assertOk();

    expect($response->headers->has('Deprecation'))->toBeFalse()->and($response->headers->has('Sunset'))->toBeFalse();
});

it('answers 410 Gone after the sunset, naming the successor, and creates nothing', function () {
    $this->travelTo('2028-01-01 00:00:01');

    $this->withHeader('X-Api-Key', $this->key['plaintext'])->postJson('/api/v1/pre-employees', ['person' => ['first_name' => 'Late']])
        ->assertStatus(410)->assertJsonPath('code', 'gone')->assertJsonPath('message', 'This endpoint was retired on 2027-12-31. Use /api/v1/integrations/{system}/events.');

    actAsTenant($this->tenant);
    expect(Employee::query()->where('employee_code', '!=', 'EMP00001')->count())->toBe(0);
});
