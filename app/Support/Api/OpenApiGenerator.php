<?php

namespace App\Support\Api;

use App\Domain\Employment\Requirements\EmploymentRequirements;
use App\Domain\Employment\Services\RecruitmentDocuments;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Services\RecruitmentConnections;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * Phase 14: builds the OpenAPI 3.1 description of the public API from the registered routes, so
 * the contract cannot drift from the code (OpenApiTest regenerates it and compares).
 *
 * Every `/api/v1` and `/api/scim/v2` operation is described with:
 * - its method and path, and its required API-key scope (from the `api.key:<scope>` middleware);
 * - its audience and data classification (`x-audience`, `x-data-classification`);
 * - path parameters; pagination and sorting for list endpoints;
 * - the shared response and error envelopes;
 * - curated summaries and request bodies where they exist.
 *
 * Audiences: today every operation is an integration (machine-to-machine) API authenticated with a
 * tenant API key. Employee self-service, manager, HR and administrator user APIs are not offered —
 * people use the HumIQ application — and are listed as deferred surface in `info.description`.
 */
final class OpenApiGenerator
{
    /** Routes whose list output can be sorted: route name => sortable fields. */
    public const SORTABLE = [
        'api.v1.employees.index' => ['employee_code', 'joining_date', 'updated_at'],
        'api.v1.service-desk.requests' => ['created_at', 'status', 'priority'],
        'api.v1.communications.index' => ['published_at', 'title'],
        'api.v1.engagement.surveys' => ['code', 'name', 'created_at'],
    ];

    /** Curated summaries (anything else is derived from the route name). */
    public const SUMMARIES = [
        'api.v1.integrations.events.store' => 'Post a signed event to an integration (idempotent, processed asynchronously)',
        'api.v1.integrations.events.show' => 'Status of an inbound event by its external event id',
        'api.v1.bgv.checks.store' => 'Report background-verification results (signed by the bound bgv integration; replay-safe and idempotent)',
        'api.v1.integrations.references.show' => 'Resolve this integration\'s external id to the HumIQ record',
        'api.v1.integrations.handovers.show' => 'Where a recruitment hand-over stands: status, joiner code and lifecycle state, joining requirements (keys) and documents',
        'api.v1.integrations.masters.show' => 'The companies, organisation records and salary structures a recruitment connection may hire with, by code (no pay, no personal data)',
        'api.v1.employees.index' => 'List employees (sensitive fields never included in lists)',
        'api.v1.employees.show' => 'One employee (sensitive block only with ?include=sensitive and employees.sensitive.read; audited)',
        'api.v1.employees.store' => 'Hire an employee (Idempotency-Key honoured)',
        'api.v1.pre-employees.store' => 'Recruitment hand-over: create a pre-employee (idempotent on offer.external_reference)',
        'api.v1.leave.requests.store' => 'Submit a leave request on behalf of an employee (Idempotency-Key)',
    ];

    /**
     * Query parameters an operation takes besides paging and sorting: route name => [name, required, schema, description].
     * A required one missing answers 422 `validation_failed` naming it; an unknown employee is 404.
     */
    public const QUERY = [
        'api.v1.leave.calendar' => [
            ['from', true, ['type' => 'string', 'format' => 'date'], 'First day of the window (YYYY-MM-DD).'],
            ['to', true, ['type' => 'string', 'format' => 'date'], 'Last day of the window (YYYY-MM-DD), on or after `from`.'],
        ],
        'api.v1.career.gaps' => [
            ['employee_code', true, ['type' => 'string', 'maxLength' => 32], 'The employee whose readiness is compared.'],
            ['designation_code', true, ['type' => 'string'], 'The designation they are compared against.'],
        ],
        'api.v1.career.movements' => [
            ['employee_code', true, ['type' => 'string', 'maxLength' => 32], 'The employee whose career movements are listed.'],
        ],
        'api.v1.engagement.my-surveys' => [
            ['employee', true, ['type' => 'string', 'maxLength' => 32], 'Employee code of the participant. Participation is disclosed only for identified surveys.'],
        ],
        'api.v1.communications.preferences' => [
            ['employee', true, ['type' => 'string', 'maxLength' => 32], 'Employee code whose communication preferences are read.'],
        ],
    ];

    /** List-looking operations that answer one object (`record`) or a plain array without paging (`list`), not a page. */
    public const UNPAGED = [
        'api.v1.career.gaps' => 'record',
        'api.v1.career.movements' => 'list',
        'api.v1.engagement.my-surveys' => 'list',
        'api.v1.communications.preferences' => 'record',
        'api.v1.integrations.masters.show' => 'record',
    ];

    /** Operations that check the employment data requirements (master relationships R2) and may answer warnings. */
    public const HIRES = ['api.v1.employees.store', 'api.v1.pre-employees.store'];

    private const SENSITIVE_SCOPES = ['employees.sensitive.read', 'payroll.read', 'compensation.sensitive', 'learning.costs', 'workforce.costs', 'compliance.read'];

    public function __construct(private readonly Router $router) {}

    /** @return array<string, mixed> */
    public function generate(): array
    {
        $paths = [];
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/') && ! str_starts_with($uri, 'api/scim/v2')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $paths['/'.$uri][strtolower($method)] = $this->operation($route, strtolower($method));
            }
        }
        ksort($paths);
        foreach ($paths as &$operations) {
            ksort($operations);
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'HumIQ API',
                'version' => 'v1',
                'description' => implode("\n\n", [
                    'Tenant-bound integration API of Markedge HumIQ. Generated from the route table by `php artisan humiq:openapi`; do not edit by hand.',
                    'Authentication: a tenant API key in `X-Api-Key` (or `Authorization: Bearer`). The key binds the tenant before any lookup. Each operation needs the scope named in `x-scope`. Records of another tenant are 404.',
                    'Conventions (ADR-0014):'
                    .' lists return `{data, meta}` with `page` / `per_page` (≤200);'
                    .' errors return `{message, code, request_id, errors?}`;'
                    .' writes honour an `Idempotency-Key` header (24 h replay);'
                    .' `X-Correlation-Id` / `X-Request-Id` are accepted and echoed;'
                    .' 120 requests per minute per verified key unless the key sets its own limit; requests with a missing, invalid or unverified key share a per-IP limit (SaaS.8).'
                    .' A key may be limited to IP addresses or CIDR blocks: from anywhere else it is refused with 403 `ip_not_allowed` (CA-11).',
                    'Audiences: every operation here is an integration (machine-to-machine) API (`x-audience: integration`). Employee self-service, manager, HR and administrator user APIs are NOT part of this contract. People act in the HumIQ application, where the full security chain (tenant → permission → organisation scope → relationship scope → field security) applies. A user-token API is deferred surface.',
                    'Sensitive data appears only behind the sensitive scopes listed in `x-data-classification: sensitive` operations and is audited.',
                ]),
            ],
            'servers' => [['url' => '/', 'description' => 'This HumIQ installation']],
            'security' => [['ApiKey' => []]],
            'paths' => $paths,
            'webhooks' => $this->webhooks(),
            'components' => $this->components(),
        ];
    }

    /** @return array<string, mixed> */
    private function operation(Route $route, string $method): array
    {
        $name = (string) $route->getName();
        $scope = $this->scope($route);
        $isScim = str_starts_with($route->uri(), 'api/scim');
        $segments = explode('/', $route->uri());
        $tag = $isScim ? 'scim' : ($segments[2] ?? 'api');
        $parameters = [];
        preg_match_all('/\{(\w+)\??\}/', $route->uri(), $m);
        foreach ($m[1] as $param) {
            $parameters[] = ['name' => $param, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
        }
        $isList = $method === 'get' && ! str_ends_with($route->uri(), '}') && ! $isScim && ! isset(self::UNPAGED[$name]);
        if ($isList) {
            $parameters[] = ['$ref' => '#/components/parameters/Page'];
            $parameters[] = ['$ref' => '#/components/parameters/PerPage'];
        }
        foreach (self::QUERY[$name] ?? [] as [$query, $required, $schema, $description]) {
            $parameters[] = ['name' => $query, 'in' => 'query', 'required' => $required, 'description' => $description, 'schema' => $schema];
        }
        if (isset(self::SORTABLE[$name])) {
            $parameters[] = ['name' => 'sort', 'in' => 'query', 'required' => false, 'description' => 'Comma-separated; prefix - for descending. Allowed: id, '.implode(', ', self::SORTABLE[$name]), 'schema' => ['type' => 'string']];
        }
        $isWrite = in_array($method, ['post', 'put', 'patch', 'delete'], true);
        $signed = in_array($name, ['api.v1.integrations.events.store', 'api.v1.bgv.checks.store'], true);
        if ($isWrite && ! $isScim && ! $signed) {
            $parameters[] = ['$ref' => '#/components/parameters/IdempotencyKey'];
        }
        $parameters[] = ['$ref' => '#/components/parameters/CorrelationId'];

        $operation = [
            'operationId' => $name !== '' ? $name : $method.'_'.Str::slug($route->uri(), '_'),
            'tags' => [$tag],
            'summary' => self::SUMMARIES[$name] ?? $this->summary($name, $method, $route->uri()),
            'x-scope' => $scope,
            'x-audience' => 'integration',
            'x-data-classification' => in_array($scope, self::SENSITIVE_SCOPES, true) ? 'sensitive' : 'internal',
            'parameters' => $parameters,
            'responses' => $this->responses($method, $isList, $name),
        ];
        if ($name === 'api.v1.bgv.checks.store') {
            $operation['parameters'][] = ['name' => 'X-HumIQ-Timestamp', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Unix seconds; must be within the bound bgv integration\'s window (default ±300 s).'];
            $operation['parameters'][] = ['name' => 'X-HumIQ-Signature', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'sha256=<hex HMAC-SHA256(integration secret, "timestamp.body")>; verified before the body is read.'];
            $operation['parameters'][] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'maxLength' => 191], 'description' => 'Else X-HumIQ-Event-Id, else a digest of the signed timestamp and body. A repeat returns the stored outcome (Idempotent-Replayed: true).'];
            $operation['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['checks'], 'properties' => ['checks' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'required' => ['type', 'status'], 'properties' => ['type' => ['type' => 'string'], 'status' => ['type' => 'string'], 'notes' => ['type' => 'string', 'maxLength' => 2000]]]]]]]]];
        } elseif ($name === 'api.v1.integrations.events.store') {
            $operation['parameters'][] = ['name' => 'X-HumIQ-Timestamp', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Unix seconds; must be within the integration\'s window (default ±300 s).'];
            $operation['parameters'][] = ['name' => 'X-HumIQ-Signature', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'sha256=<hex HMAC-SHA256(secret, "timestamp.body")>'];
            $operation['parameters'][] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'maxLength' => 191], 'description' => 'Defaults to event_id.'];
            $operation['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/InboundEvent']]]];
            // RMS integration: the recruitment hand-over (docs/architecture/rms-integration.md) and the connection test.
            $operation['description'] = 'A recruitment integration (kind `recruitment`) posts the recruitment events '.implode(', ', array_map(fn ($t) => '`'.$t.'`', RecruitmentHandOvers::EVENT_TYPES))
                .' with `data` as RecruitmentOffer; any other kind is refused (403 forbidden). `event_type: connection.test` is authenticated like any event (key, integration, tenant, signature, timestamp) and answered 200 ConnectionTest; nothing is stored, processed or published.';
        } elseif ($isWrite) {
            $operation['requestBody'] = ['required' => $method !== 'delete', 'content' => [$isScim ? 'application/scim+json' : 'application/json' => ['schema' => ['type' => 'object']]]];
        }

        return $operation;
    }

    /** @return array<string, mixed> */
    private function responses(string $method, bool $isList, string $name): array
    {
        $ok = match (true) {
            in_array($name, self::HIRES, true) => [
                '201' => ['description' => 'Created. When the employment data requirements found gaps on Warn, `meta` lists them; without warnings there is no `meta`.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/RecordWithRequirementWarnings']]]],
            ] + ($name === 'api.v1.pre-employees.store' ? ['200' => ['description' => 'An idempotent replay of the same offer.external_reference', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/RecordWithRequirementWarnings']]]]] : []),
            $name === 'api.v1.integrations.masters.show' => ['200' => ['description' => 'The codes the connection may send, and the details HumIQ needs (hand-over contract 1.3)', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/RecruitmentMasters']]]]],
            ($name !== '' && isset(self::UNPAGED[$name])) => ['200' => ['description' => self::UNPAGED[$name] === 'list' ? 'A list (not paged)' : 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.(self::UNPAGED[$name] === 'list' ? 'List' : 'Record')]]]]],
            $name === 'api.v1.integrations.events.store' => [
                '202' => ['description' => 'Received; applied asynchronously (read the outcome at events.show)', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/InboundEventStatus']]]],
                '200' => ['description' => 'A duplicate delivery (data.duplicate = true), or a connection test (ConnectionTest)', 'content' => ['application/json' => ['schema' => ['oneOf' => [['$ref' => '#/components/schemas/InboundEventStatus'], ['$ref' => '#/components/schemas/ConnectionTest']]]]]],
            ],
            $name === 'api.v1.integrations.events.show' => ['200' => ['description' => 'The event\'s status', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/InboundEventStatus']]]]],
            $method === 'post' => ['200' => ['description' => 'Done, or an idempotent replay', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Record']]]], '201' => ['description' => 'Created']],
            $isList => ['200' => ['description' => 'A page', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Page']]]]],
            default => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Record']]]]],
        };
        $errors = [];
        foreach (['401' => 'Missing, invalid or expired key (or bad signature)', '403' => 'Key lacks the scope, is used from an address outside its IP allowlist (ip_not_allowed), or tenant refused', '404' => 'Unknown record (including another tenant\'s)', '422' => 'Validation or business rule', '429' => 'Rate limited'] as $code => $description) {
            $errors[$code] = ['description' => $description, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
        }

        if (in_array($name, self::HIRES, true)) {
            $errors['422'] = ['description' => 'Refused; nothing is written. `code` says why: `validation_failed` (the body; `errors` names the fields), `employment_requirements` (a rule of the employment data requirements on Block; `requirements` lists each failed rule), `master_not_applicable` (a master that does not apply to the company), or `unprocessable` (another business rule, e.g. an unknown code or a duplicate person).', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/RequirementsRefusal']]]];
        }
        if ($name === 'api.v1.integrations.events.store') {
            $errors['401']['description'] = 'unauthenticated (key), invalid_signature or stale_timestamp';
            $errors['403']['description'] = 'forbidden: the key is not the one bound to the integration, lacks integrations.write, or the event type is for another kind of integration';
            $errors['409'] = ['description' => 'integration_inactive (paused) or idempotency_conflict (the key was used with another body)', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];
            $errors['422']['description'] = 'invalid_payload (envelope) or unsupported_event_type';
        }
        if (isset(self::QUERY[$name])) {
            $errors['404']['description'] = 'Unknown employee or designation code (including another tenant\'s)';
            $errors['422']['description'] = 'A required query parameter is missing or invalid (`validation_failed`; `errors` names it)';
        }

        return $ok + $errors;
    }

    private function scope(Route $route): ?string
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'api.key:')) {
                return substr($middleware, strlen('api.key:'));
            }
        }

        return null;
    }

    private function summary(string $name, string $method, string $uri): string
    {
        $base = $name !== '' ? Str::of($name)->after('api.v1.')->after('scim.')->replace(['.', '-', '_'], ' ')->toString() : $uri;

        return ucfirst(trim(($method === 'get' ? '' : strtoupper($method).' ').$base));
    }

    /** @return array<string, mixed> */
    private function webhooks(): array
    {
        return ['humiqEvent' => ['post' => [
            'summary' => 'Outbound webhook (signed, retried with backoff, dead-lettered after the maximum attempts)',
            'description' => 'Headers: X-HumIQ-Event, X-HumIQ-Delivery (event id; dedupe on it), X-HumIQ-Timestamp, X-HumIQ-Signature (sha256=HMAC(secret, "timestamp.body")), X-Correlation-Id. Reject stale timestamps; expect retries. While a rotated secret is in its grace period, X-HumIQ-Signature-Previous carries the same signature made with the previous secret; accept either.',
            'requestBody' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/WebhookEnvelope']]]],
            'responses' => ['2XX' => ['description' => 'Accepted by the subscriber']],
        ]], 'recruitmentJoiner' => ['post' => [
            'summary' => 'RMS integration: what a recruitment system\'s receiver gets ('.implode(', ', RecruitmentConnections::WEBHOOK_EVENTS).')',
            'description' => 'Sent to the endpoint bound to the recruitment integration, only about the joiners it handed over, in order per employee (a later delivery waits while an earlier one is pending or dead-lettered). Same envelope, headers and signature as humiqEvent, signed with the connection\'s webhook secret. The delivery id (X-HumIQ-Delivery = body id) is stable across retries.',
            'requestBody' => ['content' => ['application/json' => ['schema' => ['allOf' => [['$ref' => '#/components/schemas/WebhookEnvelope'], ['type' => 'object', 'properties' => ['data' => ['$ref' => '#/components/schemas/RecruitmentJoinerData']]]]]]]],
            'responses' => ['2XX' => ['description' => 'Accepted by the recruitment system']],
        ]]];
    }

    /** @return array<string, mixed> */
    private function components(): array
    {
        return [
            'securitySchemes' => [
                'ApiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key', 'description' => '<prefix>.<secret>, tenant-bound, scoped, expiring'],
                'Bearer' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'The same API key as a bearer token (SCIM clients)'],
            ],
            'parameters' => [
                'Page' => ['name' => 'page', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1]],
                'PerPage' => ['name' => 'per_page', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50]],
                'IdempotencyKey' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'maxLength' => 191], 'description' => 'Same key + same request replays the stored response for 24 h; same key + another body is 422; a concurrent duplicate is 409.'],
                'CorrelationId' => ['name' => 'X-Correlation-Id', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9._:-]{8,64}$'], 'description' => 'Echoed back; stored on every audit event the request causes.'],
            ],
            'schemas' => [
                'Error' => ['type' => 'object', 'required' => ['message', 'code', 'request_id'], 'properties' => [
                    'message' => ['type' => 'string'], 'code' => ['type' => 'string', 'examples' => ['not_found', 'forbidden', 'validation_failed', 'unprocessable', 'employment_requirements', 'master_not_applicable', 'idempotency_key_reused', 'invalid_signature']],
                    'request_id' => ['type' => 'string'], 'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ]],
                'PageMeta' => ['type' => 'object', 'properties' => ['page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'], 'total' => ['type' => 'integer'], 'last_page' => ['type' => 'integer']]],
                'Page' => ['type' => 'object', 'required' => ['data', 'meta'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object']], 'meta' => ['$ref' => '#/components/schemas/PageMeta']]],
                'Record' => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'object']]],
                'List' => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'array', 'items' => ['type' => 'object']]]],
                'RequirementProblem' => ['type' => 'object', 'required' => ['rule', 'field', 'mode', 'message'], 'description' => 'One finding of the employment data requirements.', 'properties' => [
                    'rule' => ['type' => 'string', 'enum' => ['required', ...array_keys(EmploymentRequirements::CHECKS)], 'description' => '`required` (a field the hire or change must carry) or one of the consistency checks.'],
                    'field' => ['type' => ['string', 'null'], 'description' => 'The position field concerned (e.g. grade_id), or null for a check about the whole position.'],
                    'mode' => ['type' => 'string', 'enum' => [EmploymentRequirements::WARN, EmploymentRequirements::BLOCK]],
                    'message' => ['type' => 'string', 'description' => 'What is missing and why it matters, naming the policy and version.'],
                ]],
                'RecordWithRequirementWarnings' => ['type' => 'object', 'required' => ['data'], 'properties' => [
                    'data' => ['type' => 'object'],
                    'meta' => ['type' => 'object', 'description' => 'Present only when the employment data requirements found gaps on Warn. Additive: clients that ignore it are unaffected.', 'properties' => [
                        'requirement_warnings' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The warning messages.'],
                        'requirement_warning_details' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/RequirementProblem'], 'description' => 'The same warnings with their rule and field (mode is always warn).'],
                    ]],
                ]],
                'RequirementsRefusal' => ['allOf' => [['$ref' => '#/components/schemas/Error'], ['type' => 'object', 'properties' => [
                    'requirements' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/RequirementProblem'], 'description' => 'With code employment_requirements: each rule on Block the hire fails (mode is always block).'],
                ]]]],
                'InboundEvent' => ['type' => 'object', 'required' => ['event_id', 'event_type', 'data'], 'properties' => [
                    'event_id' => ['type' => 'string', 'maxLength' => 191], 'event_type' => ['type' => 'string', 'pattern' => '^[a-z0-9_.-]{1,64}$', 'examples' => array_keys(config('humiq.integration.handlers', []))],
                    'correlation_id' => ['type' => 'string'], 'occurred_at' => ['type' => 'string', 'format' => 'date-time'], 'data' => ['type' => 'object'],
                ]],
                'InboundEventStatus' => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'], 'event_id' => ['type' => 'string'], 'event_type' => ['type' => 'string'],
                    'status' => ['type' => 'string', 'enum' => array_keys(InboundEvent::STATUSES)], 'idempotency_key' => ['type' => 'string'], 'correlation_id' => ['type' => 'string'],
                    'attempts' => ['type' => 'integer'], 'received_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'processed_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                    'error' => ['type' => ['string', 'null']], 'error_code' => ['type' => ['string', 'null'], 'examples' => ['company_not_permitted', 'already_joined', 'not_joined', 'candidate_already_upcoming', 'invalid_payload', 'needs_review']],
                    'duplicate' => ['type' => 'boolean'],
                    'employee' => ['type' => 'object', 'description' => 'RMS integration: the joiner the event created or changed (present once it succeeded).', 'properties' => ['id' => ['type' => 'integer'], 'code' => ['type' => 'string']]],
                ]]]],
                'ConnectionTest' => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'object', 'properties' => [
                    'status' => ['type' => 'string', 'enum' => ['connected']], 'test' => ['type' => 'boolean', 'enum' => [true]], 'duplicate' => ['type' => 'boolean'], 'event_id' => ['type' => ['string', 'null']],
                    'integration' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string'], 'name' => ['type' => 'string'], 'kind' => ['type' => 'string'], 'status' => ['type' => 'string']]],
                    'checked_at' => ['type' => 'string', 'format' => 'date-time'],
                ]]]],
                'RecruitmentOffer' => ['type' => 'object', 'description' => 'RMS integration: the `data` of a recruitment event. References are the recruitment system\'s business codes. An absent or null candidate field never clears a HumIQ value. Position values are names or codes as the recruitment system shows them (mapped by HumIQ; an unknown value is parked for HR, except a shift).',
                    'required' => ['candidate', 'application_id'], 'properties' => [
                        'candidate' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string'], 'first_name' => ['type' => ['string', 'null']], 'middle_name' => ['type' => ['string', 'null']], 'last_name' => ['type' => ['string', 'null']],
                            'date_of_birth' => ['type' => ['string', 'null'], 'format' => 'date'], 'gender' => ['type' => ['string', 'null']], 'personal_email' => ['type' => ['string', 'null'], 'format' => 'email'], 'personal_phone' => ['type' => ['string', 'null']]]],
                        'application_id' => ['type' => 'string'], 'requisition_id' => ['type' => ['string', 'null']],
                        'offer' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'status' => ['type' => ['string', 'null']], 'released_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'accepted_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                            'expected_joining_date' => ['type' => ['string', 'null'], 'format' => 'date'], 'ctc' => ['type' => ['string', 'null'], 'description' => 'The cost to company of one year.'],
                            'variable_pay' => ['type' => ['string', 'null'], 'description' => 'The part of `ctc` that is variable, for one year (never more than `ctc`).'],
                            'joining_bonus' => ['type' => ['string', 'null'], 'description' => 'Paid once; not part of `ctc`.'],
                            'currency' => ['type' => ['string', 'null']], 'salary_template' => ['type' => ['string', 'null'], 'description' => 'The code (or name) of the HumIQ salary structure the pay is split by.']]],
                        'position' => ['type' => 'object', 'properties' => array_fill_keys(RecruitmentOffer::POSITION_FIELDS, ['type' => ['string', 'null']])
                            + ['codes' => ['type' => ['object', 'null'], 'description' => 'The HumIQ codes of the same values, from GET …/masters: tried before the names.', 'properties' => array_fill_keys(RecruitmentOffer::POSITION_FIELDS, ['type' => ['string', 'null']])]]],
                        'manager' => ['type' => ['object', 'null'], 'properties' => ['employee_code' => ['type' => ['string', 'null']], 'email' => ['type' => ['string', 'null']]]],
                        'documents' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['type', 'file_name', 'url', 'sha256'], 'properties' => ['type' => ['type' => 'string', 'enum' => array_keys(RecruitmentDocuments::TYPES)],
                            'file_name' => ['type' => 'string'], 'url' => ['type' => 'string', 'format' => 'uri'], 'sha256' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$']]]],
                        'onboarding' => ['type' => ['object', 'null'], 'description' => 'The candidate\'s own details (hand-over contract 1.3 §4a): filed on the joiner\'s profile, unverified. Absent clears nothing; bank details are never part of it.',
                            'properties' => collect(OnboardingDetails::FIELDS)->map(function (array $fields, string $section) {
                                $type = fn (string $f) => match (true) {
                                    str_starts_with($f, 'is_') => ['type' => ['boolean', 'null']], str_starts_with($f, 'year_') => ['type' => ['integer', 'null']],
                                    str_ends_with($f, '_date') || $f === 'date_of_birth' => ['type' => ['string', 'null'], 'format' => 'date'], default => ['type' => ['string', 'null']],
                                };
                                $object = ['type' => 'object', 'properties' => collect($fields)->mapWithKeys(fn (string $f) => [$f => $type($f)])->all()];

                                return in_array($section, OnboardingDetails::SINGLE, true) ? $object : ['type' => 'array', 'maxItems' => OnboardingDetails::MAX_ROWS, 'items' => $object];
                            })->all()],
                        'reason' => ['type' => ['string', 'null'], 'description' => 'offer.declined: a HumIQ not-joining reason code (else candidate_declined).'],
                    ]],
                'RecruitmentMasters' => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'object', 'properties' => [
                    'generated_at' => ['type' => 'string', 'format' => 'date-time'],
                    ...array_fill_keys([...RecruitmentOffer::POSITION_FIELDS], ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/RecruitmentMaster']]),
                    'shift' => ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/RecruitmentMaster'], ['type' => 'object', 'properties' => ['type' => ['type' => 'string'],
                        'start_time' => ['type' => ['string', 'null'], 'description' => 'HH:MM'], 'end_time' => ['type' => ['string', 'null'], 'description' => 'HH:MM'], 'full_day_minutes' => ['type' => 'integer']]]]]],
                    'onboarding' => ['type' => 'object', 'description' => 'What HumIQ needs of a hire before they may join, and the values the coded fields take.', 'properties' => [
                        'required' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => OnboardingDetails::SECTIONS]], 'required_position' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'options' => ['type' => 'object', 'description' => 'Field => its codes and labels (plain values for blood_group and qualification).']]],
                    'salary_structure' => ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/RecruitmentMaster'], ['type' => 'object', 'properties' => ['versions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'effective_from' => ['type' => 'string', 'format' => 'date'], 'effective_to' => ['type' => ['string', 'null'], 'format' => 'date'], 'currency' => ['type' => 'string'],
                        'company' => ['type' => ['string', 'null'], 'description' => 'The only company it is for (its code), or null.'],
                        'applies_to' => ['type' => 'object', 'description' => 'Position field => the codes it is for. Every field listed must match.', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        'other_conditions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The other details it is also narrowed by (business unit, team, …): HR checks them.'],
                    ]]]]]]]],
                ]]]],
                'RecruitmentMaster' => ['type' => 'object', 'required' => ['code', 'name'], 'properties' => ['code' => ['type' => 'string'], 'name' => ['type' => 'string'],
                    'legal_name' => ['type' => ['string', 'null'], 'description' => 'Companies only.'],
                    'companies' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Codes of the permitted companies it applies to; null = all of them. Not on companies.'],
                    'aliases' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Your own values HR already mapped to this record.'],
                ]],
                'RecruitmentJoinerData' => ['type' => 'object', 'properties' => [
                    'employee_id' => ['type' => 'integer'], 'employee_code' => ['type' => 'string'], 'source' => ['type' => 'string', 'enum' => ['rms']], 'integration' => ['type' => 'string'],
                    'external_references' => ['type' => 'object', 'properties' => ['candidate' => ['type' => 'string'], 'application' => ['type' => 'string'], 'offer' => ['type' => 'string'], 'requisition' => ['type' => 'string']]],
                    'external_reference' => ['type' => 'string'], 'returning' => ['type' => 'boolean'],
                    'expected_joining_date' => ['type' => 'string', 'format' => 'date'], 'previous_expected_joining_date' => ['type' => ['string', 'null'], 'format' => 'date'],
                    'effective_date' => ['type' => 'string', 'format' => 'date'], 'joining_date' => ['type' => 'string', 'format' => 'date'],
                    'not_joined_reason' => ['type' => 'string'], 'not_joined_reason_label' => ['type' => 'string'], 'not_joined_at' => ['type' => 'string', 'format' => 'date-time'],
                ]],
                'WebhookEnvelope' => ['type' => 'object', 'required' => ['id', 'event', 'occurred_at', 'data'], 'properties' => [
                    'id' => ['type' => 'string'], 'event' => ['type' => 'string'], 'occurred_at' => ['type' => 'string', 'format' => 'date-time'], 'tenant' => ['type' => ['string', 'null']],
                    'correlation_id' => ['type' => 'string'], 'subject' => ['type' => ['object', 'null']], 'data' => ['type' => 'object'],
                ]],
            ],
        ];
    }
}
