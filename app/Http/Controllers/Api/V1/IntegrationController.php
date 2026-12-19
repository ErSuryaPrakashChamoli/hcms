<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Employment\Services\RecruitmentCatalogue;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\ExternalReferences;
use App\Domain\Integration\Services\InboundEvents;
use App\Domain\Integration\Support\LinkableEntities;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 14 Integration Hub API (`/api/v1/integrations/{system}/*`).
 *
 * Inbound events (scope integrations.write) are:
 * - signed: HMAC over "timestamp.body" with the integration's own secret, within the timestamp window;
 * - idempotent: `Idempotency-Key` header, else the event_id;
 * - processed asynchronously.
 *
 * Lookups (scope integrations.read) return HumIQ codes and ids for the integration's own references
 * only. A system of another tenant does not exist here (404).
 *
 * RMS integration: `event_type: connection.test` is authenticated like any event and answered 200
 * `{data: {status: connected, integration{code, name, kind, status}}}` without storing anything.
 */
class IntegrationController extends Controller
{
    public function receive(Request $request, string $system, InboundEvents $events): JsonResponse
    {
        $integration = $this->system($system);
        try {
            $result = $events->receive($integration, $request->attributes->get('api_key'), $request->getContent(), [
                'x-humiq-timestamp' => $request->header('X-HumIQ-Timestamp'), 'x-humiq-signature' => $request->header('X-HumIQ-Signature'),
                'idempotency-key' => $request->header('Idempotency-Key'), 'x-correlation-id' => $request->header('X-Correlation-Id'),
            ]);
        } catch (IntegrationRejected $e) {
            return $this->error($e);
        }
        if (($result['test'] ?? false) === true) {
            // connection.test: the key, the integration, its tenant, the signature and the timestamp all passed; nothing was stored.
            return response()->json(['data' => [
                'status' => 'connected', 'test' => true, 'duplicate' => false, 'event_id' => $this->eventId($request),
                'integration' => ['code' => $integration->code, 'name' => $integration->name, 'kind' => $integration->kind, 'status' => $integration->status],
                'checked_at' => now()->toIso8601String(),
            ]]);
        }
        $event = $result['event'];

        return response()->json(['data' => $this->summary($event) + ['duplicate' => $result['duplicate']]], $result['duplicate'] ? 200 : 202)
            ->header('X-Correlation-Id', $event->correlation_id);
    }

    public function event(Request $request, string $system, string $eventId): JsonResponse
    {
        $integration = $this->readable($request, $system);
        $event = InboundEvent::query()->where('integration_system_id', $integration->id)->where('external_event_id', $eventId)->latest('id')->first();
        abort_if($event === null, 404);

        return response()->json(['data' => $this->summary($event)]);
    }

    public function reference(Request $request, string $system, ExternalReferences $references, LinkableEntities $entities): JsonResponse
    {
        $integration = $this->readable($request, $system);
        try {
            $entity = $references->resolve($integration, (string) $request->query('external_entity_type', ''), (string) $request->query('external_entity_id', ''));
        } catch (IntegrationRejected $e) {
            return $this->error($e);
        }
        abort_if($entity === null, 404);
        $alias = $entities->aliasFor($entity);
        $codeColumn = LinkableEntities::TYPES[$alias][1];

        return response()->json(['data' => ['entity_type' => $alias, 'humiq_id' => $entity->getKey(), 'humiq_code' => $codeColumn ? $entity->getAttribute($codeColumn) : null]]);
    }

    /**
     * Employee intake (docs/api/rms-handover-contract.md §7): where one hand-over stands, for the recruitment system's own
     * reconciliation — its references, HumIQ's status, the joiner's code and lifecycle state, whether the joining
     * requirements are met (keys only), and each document's transfer and HumIQ verification status. No personal data
     * beyond what the sender gave; no offered pay.
     */
    public function handOver(Request $request, string $system, string $application, JoiningReadiness $readiness): JsonResponse
    {
        $integration = $this->readable($request, $system);
        abort_unless($integration->kind === 'recruitment', 404);
        $handOver = AccessScope::withoutScoping(fn () => RecruitmentHandOver::query()->where('integration_system_id', $integration->id)
            ->where('application_reference', mb_substr($application, 0, 191))->with('employee')->first());
        abort_if($handOver === null, 404);
        $employee = $handOver->employee;
        $documentIds = collect((array) ($handOver->documents ?? []))->pluck('document_id')->filter()->map(fn ($id) => (int) $id)->all();
        $stored = $documentIds === [] ? collect() : AccessScope::withoutScoping(fn () => EmployeeDocument::query()->whereIn('id', $documentIds)->get()->keyBy('id'));
        $requirements = $employee !== null && in_array($employee->lifecycle_state, JoiningReadiness::FROM, true)
            ? AccessScope::withoutScoping(fn () => $readiness->requirements($employee)) : null;

        return response()->json(['data' => [
            'application_id' => $handOver->application_reference, 'candidate_id' => $handOver->candidate_reference, 'offer_id' => $handOver->offer_reference,
            'requisition_id' => $handOver->requisition_reference, 'handover_reference' => $handOver->handover_reference,
            'status' => $handOver->status, 'returning' => (bool) $handOver->returning, 'not_joined_reason' => $handOver->not_joined_reason,
            'offer_accepted_at' => $handOver->offer_accepted_at?->toIso8601String(), 'handed_over_at' => $handOver->handed_over_at?->toIso8601String(),
            'expected_joining_date' => $handOver->expected_joining_date?->toDateString(),
            'employee' => $employee === null ? null : ['employee_code' => $employee->employee_code, 'lifecycle_state' => $employee->lifecycle_state->value,
                'joining_date' => $employee->joining_date?->toDateString()],
            'readiness' => $requirements === null ? null : ['ready' => collect($requirements)->every(fn (array $r) => $r['met']),
                'requirements' => array_map(fn (array $r) => ['key' => $r['key'], 'met' => $r['met']], $requirements)],
            'documents' => array_values(array_map(function ($entry) use ($stored) {
                $document = isset($entry['document_id']) ? $stored->get((int) $entry['document_id']) : null;

                return array_filter(['id' => $entry['id'] ?? null, 'type' => $entry['type'] ?? null, 'file_name' => $entry['file_name'] ?? null, 'sha256' => $entry['sha256'] ?? null,
                    'transfer' => $entry['status'] ?? null, 'problem' => $entry['problem'] ?? null, 'humiq_status' => $document?->status,
                    'correction' => $document?->status === 'rejected' ? $document->review_note : null], fn ($v) => $v !== null);
            }, array_filter((array) ($handOver->documents ?? []), 'is_array'))),
            'last_event' => ['type' => $handOver->last_event_type, 'at' => $handOver->last_event_at?->toIso8601String()],
        ]]);
    }

    /**
     * Hand-over contract 1.2 (docs/api/rms-handover-contract.md §7a): the companies, organisation records and salary
     * structures this connection may hire with, by code. Names and codes only: no pay, no formula, no personal data.
     */
    public function masters(Request $request, string $system, RecruitmentCatalogue $catalogue): JsonResponse
    {
        $integration = $this->readable($request, $system);
        abort_unless($integration->kind === 'recruitment', 404);

        return response()->json(['data' => ['generated_at' => now()->toIso8601String()] + $catalogue->for($integration)]);
    }

    /** An integration this API key may read: a key bound to one integration reads only that one (403 otherwise). */
    private function readable(Request $request, string $code): IntegrationSystem
    {
        $integration = $this->system($code);
        $key = $request->attributes->get('api_key');
        abort_if($integration->api_key_id !== null && (int) $integration->api_key_id !== (int) ($key?->id ?? 0), 403, 'This API key may not read this integration.');

        return $integration;
    }

    private function eventId(Request $request): ?string
    {
        $id = json_decode($request->getContent(), true)['event_id'] ?? null;

        return is_scalar($id) ? mb_substr((string) $id, 0, 191) : null;
    }

    private function system(string $code): IntegrationSystem
    {
        return IntegrationSystem::query()->where('code', strtolower($code))->firstOrFail();
    }

    private function summary(InboundEvent $event): array
    {
        return [
            'id' => $event->id, 'event_id' => $event->external_event_id, 'event_type' => $event->event_type, 'status' => $event->status,
            'idempotency_key' => $event->idempotency_key, 'correlation_id' => $event->correlation_id, 'attempts' => $event->attempts,
            'received_at' => $event->received_at?->toIso8601String(), 'processed_at' => $event->processed_at?->toIso8601String(),
            'error' => in_array($event->status, ['failed', 'dead_letter', 'retrying', 'needs_review'], true) ? $event->last_error : null,
            'error_code' => in_array($event->status, ['failed', 'dead_letter'], true) ? ($event->result['rejected'] ?? ($event->status === 'dead_letter' ? 'dead_letter' : null)) : ($event->status === 'needs_review' ? 'needs_review' : null),
        ] + ($event->employee_id !== null ? ['employee' => ['id' => (int) $event->employee_id,
            'code' => Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($event->employee_id)->value('employee_code')]] : []);
    }

    private function error(IntegrationRejected $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], $e->status);
    }
}
