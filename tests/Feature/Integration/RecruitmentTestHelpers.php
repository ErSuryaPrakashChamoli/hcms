<?php

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoinerChecks;
use App\Domain\Enterprise\Models\WebhookEndpoint;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\RecruitmentConnections;
use App\Domain\Integration\Support\Signature;
use App\Support\Tenancy\TenantContext;

/**
 * RMS integration tests: a recruitment connection made the way the Connect wizard makes it, and RMS-shaped events (the
 * envelope and payload RecruitmentEdge's HumiqDelivery / HumiqPayload send).
 *
 * @return array{system: IntegrationSystem, key: string, secret: string, webhook_secret: ?string, endpoint: ?WebhookEndpoint}
 */
function rmsConnection(array $companyIds, string $createOn = 'offer_released', ?string $webhookUrl = 'https://rms.example.test/api/v1/hooks/humiq/hq_abcdefghijklmnopqrstuvwxyz123456', string $code = 'rms'): array
{
    $tenant = app(TenantContext::class)->current();
    $admin = tenantUser($tenant, RecruitmentConnections::PERMISSIONS);
    $made = app(RecruitmentConnections::class)->connect(['code' => $code, 'name' => 'RecruitmentEdge', 'company_ids' => $companyIds, 'create_on' => $createOn,
        'invite_preboarding' => true, 'webhook_url' => $webhookUrl], $admin);

    return ['system' => $made['system'], 'key' => $made['api_key'], 'secret' => $made['signing_secret'], 'webhook_secret' => $made['webhook_secret'], 'endpoint' => $made['endpoint'], 'admin' => $admin];
}

/** RecruitmentEdge's payload (HumiqPayload::data) with overrides merged one level deep. */
function rmsPayload(array $overrides = []): array
{
    $base = [
        'candidate' => ['id' => 'CAN-0001', 'first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Verma', 'date_of_birth' => null, 'gender' => null,
            'personal_email' => 'asha.verma@example.test', 'personal_phone' => '+91 98100 00001'],
        'application_id' => 'APP-0001',
        'requisition_id' => 'REQ-0001',
        'offer' => ['id' => 'OFF-0001', 'status' => 'released', 'released_at' => now()->subDay()->toIso8601String(), 'accepted_at' => null,
            'expected_joining_date' => now()->addDays(20)->toDateString(), 'ctc' => '1200000.00', 'currency' => 'INR', 'salary_template' => null],
        'position' => ['company' => 'Acme India', 'location' => 'Bengaluru', 'department' => 'Engineering', 'designation' => 'Software Engineer', 'grade' => null, 'level' => null, 'employment_type' => 'Full Time'],
        'manager' => null,
        'documents' => [],
    ];
    foreach ($overrides as $key => $value) {
        $base[$key] = is_array($value) && is_array($base[$key] ?? null) && ! array_is_list($value) ? array_replace($base[$key], $value) : $value;
    }

    return $base;
}

/** The envelope RecruitmentEdge posts (HumiqDelivery). */
function rmsBody(string $eventId, string $type, array $data, ?string $occurredAt = null): string
{
    return json_encode(['event_id' => $eventId, 'event_type' => $type, 'occurred_at' => $occurredAt ?? now()->toIso8601String(), 'data' => $data], JSON_UNESCAPED_SLASHES);
}

/** RecruitmentEdge's headers (HumiqClient). */
function rmsHeaders(array $rms, string $body, string $eventId, ?int $timestamp = null): array
{
    $ts = (string) ($timestamp ?? now()->getTimestamp());

    return ['X-Api-Key' => $rms['key'], 'Idempotency-Key' => $eventId, 'X-Correlation-Id' => $eventId, 'X-HumIQ-Timestamp' => $ts,
        'X-HumIQ-Signature' => Signature::sign($rms['secret'], $ts, $body), 'Content-Type' => 'application/json', 'User-Agent' => 'RecruitmentEdge-HumIQ/1'];
}

/** HR has checked every section of a joiner from recruitment (JoinerChecks), which "Mark as joined" waits for. */
function rmsDetailsChecked(Employee $employee): Employee
{
    $seen = array_filter(array_map(fn (array $s) => $s['fingerprint'], app(JoinerChecks::class)->sections($employee)));
    app(JoinerChecks::class)->confirm($employee, $seen, tenantUser(app(TenantContext::class)->current(), ['employee.*']));

    return $employee;
}
