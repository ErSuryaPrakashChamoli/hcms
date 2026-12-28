<?php

namespace App\Domain\Integration\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Integration\Contracts\InboundEventHandler;
use App\Domain\Integration\Contracts\ReferencesSubject;
use App\Domain\Integration\Contracts\ReportsOutcome;
use App\Domain\Integration\Contracts\RestrictsSystemKinds;
use App\Domain\Integration\Exceptions\IntegrationNeedsReview;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Jobs\ProcessInboundEvent;
use App\Domain\Integration\Models\ApiKey;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Support\PayloadGuard;
use App\Domain\Integration\Support\Signature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Phase 14 (ADR-0012): the inbound side of the Integration Hub.
 *
 * Receive:
 * - Authenticate: the API key binds the tenant; the system belongs to that tenant and, when it names
 *   one, to that key.
 * - Verify the HMAC signature and the timestamp window (replay protection).
 * - Validate the envelope, then store the event once per (tenant, system, idempotency key). A repeat
 *   delivery returns the stored event and never repeats the business action. The same key with a
 *   different body is a conflict.
 * - Processing is queued after the commit, never run inside the receiving request.
 *
 * Process:
 * - Claim the event with a conditional update (leased, so two workers never both run it).
 * - Run its handler inside one transaction together with the "succeeded" state, so the business
 *   effect and the outcome commit or roll back together.
 * - A refusal is final (failed); any other error retries with backoff up to the limit, then dead letter.
 * - The correlation id becomes the request id of everything the handler writes, so the audit trail
 *   and outbound webhooks carry it.
 *
 * RMS integration additions:
 * - `connection.test` (CONNECTION_TEST): authenticated exactly like an event (key, binding, signature, timestamp), then
 *   answered at once; nothing is stored or processed (only the system's last_tested_at).
 * - Handlers may restrict the integration kinds that send their events (refused at receipt, 403) and name the subject
 *   (an application reference) each event is about.
 * - needs_review: a handler that needs a person's answer parks the event (IntegrationNeedsReview); answer() stores the
 *   answers, reprocess() applies it again, dismiss() closes it. An event of a subject whose earlier event is parked waits
 *   behind it, and is released when that one succeeds or is dismissed.
 */
final class InboundEvents
{
    /** RMS integration: the signed connection test any integration may send; never stored. */
    public const CONNECTION_TEST = 'connection.test';

    public function __construct(private readonly AuditRecorder $audit) {}

    /**
     * @param  array<string, string|null>  $headers  lower-cased header => value
     * @return array{duplicate: bool, event: InboundEvent|null, test?: bool}
     */
    public function receive(IntegrationSystem $system, ApiKey $key, string $rawBody, array $headers): array
    {
        $this->authenticate($system, $key, $rawBody, $headers);
        $envelope = json_decode($rawBody, true);
        if (! is_array($envelope)) {
            throw new IntegrationRejected('The body must be a JSON object.', 'invalid_payload');
        }
        $eventId = is_scalar($envelope['event_id'] ?? null) ? trim((string) $envelope['event_id']) : '';
        $type = is_string($envelope['event_type'] ?? null) ? strtolower(trim($envelope['event_type'])) : '';
        $data = $envelope['data'] ?? null;
        if ($eventId === '' || mb_strlen($eventId) > 191 || ! preg_match('/^[a-z0-9_.-]{1,64}$/', $type) || ! is_array($data)) {
            throw new IntegrationRejected('The event needs event_id (≤191), event_type (letters, digits, _ . -) and a data object.', 'invalid_payload');
        }
        if ($type === self::CONNECTION_TEST) {
            // Authenticated above; nothing is stored, processed, audited or published for a test.
            IntegrationSystem::query()->whereKey($system->id)->update(['last_tested_at' => now()]);

            return ['duplicate' => false, 'event' => null, 'test' => true];
        }

        return $this->record($system, $type, $eventId, trim((string) ($headers['idempotency-key'] ?? $eventId)), $data, $rawBody,
            $headers['x-correlation-id'] ?? ($envelope['correlation_id'] ?? null), $this->occurredAt($envelope['occurred_at'] ?? null));
    }

    /**
     * Integration identity, key binding, and the HMAC signature within the timestamp window. Nothing is
     * read from the body before this passes. $forceSignature verifies the signature even when the system
     * does not require one (the BGV callback always does).
     */
    public function authenticate(IntegrationSystem $system, ApiKey $key, string $rawBody, array $headers, bool $forceSignature = false): void
    {
        if (! $system->isActive()) {
            throw new IntegrationRejected('This integration is not active.', 'integration_inactive', 409);
        }
        if ($system->api_key_id !== null && (int) $system->api_key_id !== (int) $key->id) {
            throw new IntegrationRejected('This API key may not post events for this integration.', 'forbidden', 403);
        }
        if ($system->require_signature || $forceSignature) {
            $check = Signature::check((string) $system->inbound_secret, $headers['x-humiq-timestamp'] ?? null, $rawBody, $headers['x-humiq-signature'] ?? null, (int) $system->signature_tolerance_seconds);
            if ($check !== 'valid') {
                $this->audit->record(AuditAction::IntegrationSignatureRejected, 'integration', $system, [], null, metadata: ['reason' => $check, 'api_key_id' => $key->id]);
                throw new IntegrationRejected($check === 'stale_timestamp' ? 'The request timestamp is outside the allowed window.' : 'The request signature is not valid.', $check, 401);
            }
        }
    }

    /**
     * Store an authenticated event once per (tenant, system, idempotency key) and queue its processing
     * after commit. A repeat returns the stored event; the same key with a different body is a conflict.
     *
     * @return array{duplicate: bool, event: InboundEvent}
     */
    public function record(IntegrationSystem $system, string $type, string $eventId, string $idempotencyKey, array $data, string $rawBody, mixed $correlation = null, ?string $occurredAt = null): array
    {
        if (! $system->accepts($type) || ! array_key_exists($type, config('humiq.integration.handlers', []))) {
            throw new IntegrationRejected("This integration does not accept [{$type}] events.", 'unsupported_event_type');
        }
        $handlerClass = config('humiq.integration.handlers', [])[$type];
        if (is_subclass_of($handlerClass, RestrictsSystemKinds::class) && ! in_array($system->kind, $handlerClass::systemKinds(), true)) {
            throw new IntegrationRejected("Only a {$this->kinds($handlerClass::systemKinds())} integration may send [{$type}] events.", 'forbidden', 403);
        }
        $subject = is_subclass_of($handlerClass, ReferencesSubject::class) ? $handlerClass::subjectReference($data) : null;
        $subject = $subject !== null && trim($subject) !== '' ? mb_substr(trim($subject), 0, 191) : null;
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 191) {
            throw new IntegrationRejected('The idempotency key must be 1–191 characters.', 'invalid_payload');
        }
        $correlation = $this->correlationId($correlation);
        $sha = hash('sha256', $rawBody);

        try {
            $event = DB::transaction(function () use ($system, $type, $eventId, $idempotencyKey, $correlation, $sha, $rawBody, $data, $subject, $occurredAt) {
                $event = InboundEvent::query()->create([
                    'integration_system_id' => $system->id, 'event_type' => $type, 'external_event_id' => $eventId, 'idempotency_key' => $idempotencyKey,
                    'correlation_id' => $correlation, 'subject_reference' => $subject, 'status' => 'received', 'payload' => $data, 'payload_sha256' => $sha, 'payload_size' => strlen($rawBody),
                    'payload_metadata' => ['keys' => PayloadGuard::keys($data)] + ($occurredAt !== null ? ['occurred_at' => $occurredAt] : []), 'received_at' => now(), 'next_attempt_at' => now(),
                ]);
                $this->audit->record(AuditAction::IntegrationEventReceived, 'integration', $event, [], null, metadata: ['system' => $system->code, 'event_type' => $type, 'correlation_id' => $correlation]);

                return $event;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = InboundEvent::query()->where('integration_system_id', $system->id)->where('idempotency_key', $idempotencyKey)->firstOrFail();
            if (! hash_equals($existing->payload_sha256, $sha)) {
                throw new IntegrationRejected('This idempotency key was already used with a different body.', 'idempotency_conflict', 409);
            }

            return ['duplicate' => true, 'event' => $existing];
        }

        DB::afterCommit(fn () => ProcessInboundEvent::dispatch((int) $event->tenant_id, (int) $event->id));

        return ['duplicate' => false, 'event' => $event];
    }

    /** @return 'succeeded'|'failed'|'retrying'|'needs_review'|'dead_letter'|'skipped' */
    public function process(InboundEvent $event): string
    {
        if (! $this->claim($event)) {
            return 'skipped';
        }
        $event->refresh();
        $system = $event->system()->firstOrFail();
        $previousRequestId = Context::get('request_id');
        $previousSource = Context::get('audit.source');
        Context::add('request_id', $event->correlation_id);
        // What the handler writes is attributed to the integration in the audit trail (source "integration:<code>").
        Context::add('audit.source', mb_substr('integration:'.$system->code, 0, 64));

        try {
            $result = DB::transaction(function () use ($event, $system) {
                $current = InboundEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                if ($current->status !== 'processing' || (int) $current->attempts !== (int) $event->attempts) {
                    return null; // lease lost to another worker
                }
                if ($current->payload === null) {
                    throw new IntegrationRejected('The payload was purged; the event cannot be applied.', 'payload_purged');
                }
                $handler = $this->handler($current->event_type);
                $result = $handler->handle($current, $system, $current->payload);
                $current->update(['status' => 'succeeded', 'processed_at' => now(), 'last_error' => null, 'result' => PayloadGuard::clean($result), 'next_attempt_at' => null, 'review' => null]
                    + (is_int($result['employee_id'] ?? null) ? ['employee_id' => $result['employee_id']] : []));
                $this->audit->record(AuditAction::IntegrationEventProcessed, 'integration', $current, [['field' => 'status', 'before' => 'processing', 'after' => 'succeeded']], null,
                    metadata: ['system' => $system->code, 'event_type' => $current->event_type, 'correlation_id' => $current->correlation_id, 'attempt' => $current->attempts]);

                return 'succeeded';
            });

            if ($result === 'succeeded') {
                $this->releaseWaiting($event);
            }

            return $result ?? 'skipped';
        } catch (IntegrationNeedsReview $e) {
            $outcome = $this->finish($event, 'needs_review', $e->getMessage(), AuditAction::IntegrationEventParked,
                result: ['needs_review' => array_values(array_unique(array_map(fn (array $q) => (string) ($q['kind'] ?? 'review'), $e->questions)))],
                extra: ['review' => $e->questions] + ($e->subjectReference !== null ? ['subject_reference' => mb_substr($e->subjectReference, 0, 191)] : []));
            $this->reportOutcome($event, $system, $outcome, ['message' => $e->getMessage(), 'questions' => $e->questions]);

            return $outcome;
        } catch (IntegrationRejected $e) {
            $outcome = $this->finish($event, 'failed', $e->getMessage(), AuditAction::IntegrationEventFailed, result: ['rejected' => $e->reason, 'http_status' => $e->status]);
            $this->releaseWaiting($event);
            $this->reportOutcome($event, $system, $outcome, ['reason' => $e->reason, 'http_status' => $e->status, 'message' => $e->getMessage()]);

            return $outcome;
        } catch (Throwable $e) {
            report($e);
            $max = (int) config('humiq.integration.max_attempts', 5);
            if ($event->attempts >= $max) {
                $outcome = $this->finish($event, 'dead_letter', $e->getMessage(), AuditAction::IntegrationEventDeadLettered);
                $this->releaseWaiting($event);
                // The exception text stays in HumIQ (it may name internals); the sender hears only that it was given up.
                $this->reportOutcome($event, $system, $outcome, ['reason' => 'processing_failed']);

                return $outcome;
            }

            return $this->finish($event, 'retrying', $e->getMessage(), null, now()->addMinutes(min(60, 2 ** $event->attempts)));
        } finally {
            $previousRequestId === null ? Context::forget('request_id') : Context::add('request_id', $previousRequestId);
            $previousSource === null ? Context::forget('audit.source') : Context::add('audit.source', $previousSource);
        }
    }

    /** Failed, dead-lettered or parked (needs review) → received again (explicit, audited, needs the payload). */
    public function reprocess(InboundEvent $event, User $actor, string $reason): InboundEvent
    {
        $this->authoriseManage($actor);
        if (trim($reason) === '') {
            throw new IntegrationRejected('Reprocessing needs a reason.');
        }

        $event = DB::transaction(function () use ($event, $actor, $reason) {
            $current = InboundEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! in_array($current->status, ['failed', 'dead_letter', 'needs_review'], true)) {
                throw new IntegrationRejected('Only failed, dead-lettered or parked events are reprocessed.', 'not_reprocessable', 409);
            }
            if ($current->payload_purged_at !== null) {
                throw new IntegrationRejected('The payload was purged; ask the source system to send the event again with a new key.', 'payload_purged', 409);
            }
            $before = $current->status;
            $current->update(['status' => 'received', 'attempts' => 0, 'reprocess_count' => $current->reprocess_count + 1, 'next_attempt_at' => now()]);
            $this->audit->record(AuditAction::IntegrationEventReprocessed, 'integration', $current, [['field' => 'status', 'before' => $before, 'after' => 'received']], $reason, actor: $actor,
                metadata: ['correlation_id' => $current->correlation_id]);

            return $current;
        });
        DB::afterCommit(fn () => ProcessInboundEvent::dispatch((int) $event->tenant_id, (int) $event->id));

        return $event;
    }

    /**
     * RMS integration: stores a person's answers to a parked event's questions (merged over earlier answers; null removes
     * one). Applied on the next reprocess. Audited (answer keys only).
     *
     * @param  array<string, scalar|null>  $answers
     */
    public function answer(InboundEvent $event, array $answers, User $actor): InboundEvent
    {
        $this->authoriseManage($actor);

        return DB::transaction(function () use ($event, $answers, $actor) {
            $current = InboundEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! $current->needsReview()) {
                throw new IntegrationRejected('Only an event that needs review takes answers.', 'not_reprocessable', 409);
            }
            $merged = (array) ($current->review_answers ?? []);
            foreach ($answers as $key => $value) {
                if (! is_string($key) || ! preg_match('/^[a-z0-9_.:-]{1,64}$/', $key) || (! is_scalar($value) && $value !== null)) {
                    throw new IntegrationRejected('Answers are short keys with plain values.', 'invalid_payload');
                }
                if ($value === null) {
                    unset($merged[$key]);
                } else {
                    $merged[$key] = is_string($value) ? mb_substr(trim($value), 0, 191) : $value;
                }
            }
            $current->update(['review_answers' => $merged === [] ? null : $merged]);
            $this->audit->record(AuditAction::IntegrationEventAnswered, 'integration', $current, [], null, actor: $actor,
                metadata: ['answered' => array_keys($answers), 'correlation_id' => $current->correlation_id]);

            return $current;
        });
    }

    /** RMS integration: closes a parked event without applying it (audited, with a reason); later events of its subject go on. */
    public function dismiss(InboundEvent $event, User $actor, string $reason): InboundEvent
    {
        $this->authoriseManage($actor);
        if (trim($reason) === '') {
            throw new IntegrationRejected('Closing an event needs a reason.');
        }
        $event = DB::transaction(function () use ($event, $actor, $reason) {
            $current = InboundEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (! $current->needsReview()) {
                throw new IntegrationRejected('Only an event that needs review is closed this way.', 'not_reprocessable', 409);
            }
            $current->update(['status' => 'failed', 'processed_at' => now(), 'next_attempt_at' => null, 'last_error' => Str::limit('Closed without action: '.trim($reason), 480, ''),
                'result' => ['rejected' => 'dismissed', 'http_status' => 422]]);
            $this->audit->record(AuditAction::IntegrationEventDismissed, 'integration', $current, [['field' => 'status', 'before' => 'needs_review', 'after' => 'failed']], $reason, actor: $actor,
                metadata: ['event_type' => $current->event_type, 'correlation_id' => $current->correlation_id]);

            return $current;
        });
        $this->releaseWaiting($event);

        return $event;
    }

    /**
     * RMS integration: later events of the same subject that were parked only because this one was waiting go back to
     * received (oldest first), once this one succeeded or was closed.
     */
    public function releaseWaiting(InboundEvent $event): int
    {
        if ($event->subject_reference === null) {
            return 0;
        }
        $released = 0;
        InboundEvent::query()->where('integration_system_id', $event->integration_system_id)->where('subject_reference', $event->subject_reference)
            ->where('id', '>', $event->id)->where('status', 'needs_review')->orderBy('id')->get()
            ->filter(fn (InboundEvent $later) => self::onlyWaiting($later))
            ->each(function (InboundEvent $later) use (&$released) {
                $moved = InboundEvent::query()->whereKey($later->id)->where('status', 'needs_review')
                    ->update(['status' => 'received', 'attempts' => 0, 'next_attempt_at' => now(), 'review' => null, 'updated_at' => now()]);
                if ($moved === 1) {
                    $released++;
                    DB::afterCommit(fn () => ProcessInboundEvent::dispatch((int) $later->tenant_id, (int) $later->id));
                }
            });

        return $released;
    }

    /**
     * RMS integration: a parked "waiting" event whose earlier events of the same subject have all finished goes back to
     * received (a safety net for the moment an earlier event finished while this one was being parked).
     */
    public function releaseStaleWaiting(int $limit = 200): int
    {
        $released = 0;
        InboundEvent::query()->where('status', 'needs_review')->whereNotNull('subject_reference')->orderBy('id')->limit($limit)->get()
            ->filter(fn (InboundEvent $event) => self::onlyWaiting($event))
            ->each(function (InboundEvent $event) use (&$released) {
                $pending = InboundEvent::query()->where('integration_system_id', $event->integration_system_id)->where('subject_reference', $event->subject_reference)
                    ->where('id', '<', $event->id)->whereNotIn('status', ['succeeded', 'failed', 'dead_letter'])->exists();
                if (! $pending && InboundEvent::query()->whereKey($event->id)->where('status', 'needs_review')
                    ->update(['status' => 'received', 'attempts' => 0, 'next_attempt_at' => now(), 'review' => null, 'updated_at' => now()]) === 1) {
                    $released++;
                }
            });

        return $released;
    }

    /** Due events of the bound tenant: new, retrying and expired processing leases. @return array<string, int> */
    public function processDue(int $limit = 100): array
    {
        $this->releaseStaleWaiting();
        $out = ['succeeded' => 0, 'failed' => 0, 'retrying' => 0, 'needs_review' => 0, 'dead_letter' => 0, 'skipped' => 0];
        InboundEvent::query()->whereIn('status', ['received', 'retrying', 'processing'])->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->get()
            ->each(function (InboundEvent $event) use (&$out) {
                $out[$this->process($event)]++;
            });

        return $out;
    }

    /** Purge payload bodies of finished events older than the retention window (metadata stays). */
    public function purgePayloads(?int $days = null): int
    {
        $days ??= (int) config('humiq.integration.payload_retention_days', 7);

        return InboundEvent::query()->whereIn('status', ['succeeded', 'failed', 'dead_letter'])->whereNull('payload_purged_at')
            ->where('updated_at', '<', now()->subDays($days))->update(['payload' => null, 'payload_purged_at' => now()]);
    }

    /** Conditional update: only one worker moves a due event to processing (leased for 10 minutes). */
    private function claim(InboundEvent $event): bool
    {
        return InboundEvent::query()->whereKey($event->id)->whereIn('status', ['received', 'retrying', 'processing'])->where('next_attempt_at', '<=', now())
            ->update(['status' => 'processing', 'attempts' => DB::raw('attempts + 1'), 'next_attempt_at' => now()->addMinutes(10), 'updated_at' => now()]) === 1;
    }

    /** @param  array<string, mixed>  $extra  more columns to write with the outcome (a parked event's review questions) */
    private function finish(InboundEvent $event, string $status, string $error, ?AuditAction $action, mixed $next = null, ?array $result = null, array $extra = []): string
    {
        DB::transaction(function () use ($event, $status, $error, $action, $next, $result, $extra) {
            $current = InboundEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'processing') {
                return;
            }
            $current->update(['status' => $status, 'last_error' => Str::limit($error, 480, ''), 'next_attempt_at' => $next, 'processed_at' => in_array($status, ['retrying', 'needs_review'], true) ? null : now()]
                + ($result !== null ? ['result' => $result] : []) + $extra);
            if ($action !== null) {
                $this->audit->record($action, 'integration', $current, [['field' => 'status', 'before' => 'processing', 'after' => $status]], Str::limit($error, 250, ''),
                    metadata: ['event_type' => $current->event_type, 'correlation_id' => $current->correlation_id, 'attempts' => $current->attempts]);
            }
        });

        return $status;
    }

    /**
     * Employee intake: tells the sending system how its event ended (ReportsOutcome handlers only), once the outcome is
     * really stored — never for a lease lost to another worker. Never undoes or blocks the outcome.
     */
    private function reportOutcome(InboundEvent $event, IntegrationSystem $system, string $outcome, array $detail): void
    {
        try {
            $handler = $this->handler($event->event_type);
            if (! $handler instanceof ReportsOutcome || InboundEvent::query()->whereKey($event->id)->value('status') !== $outcome) {
                return;
            }
            $handler->outcome($event->refresh(), $system, $outcome, $detail);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A parked event whose only question is "an earlier event of this subject goes first". */
    private static function onlyWaiting(InboundEvent $event): bool
    {
        $review = (array) $event->review;

        return $review !== [] && collect($review)->every(fn ($q) => is_array($q) && ($q['kind'] ?? null) === 'waiting');
    }

    private function handler(string $type): InboundEventHandler
    {
        // Event types contain dots: read the handler map as an array, never with config dot-notation.
        $class = config('humiq.integration.handlers', [])[$type] ?? null;
        if ($class === null || ! is_subclass_of($class, InboundEventHandler::class)) {
            throw new IntegrationRejected("No handler for [{$type}] events.", 'unsupported_event_type');
        }

        return app($class);
    }

    private function authoriseManage(User $actor): void
    {
        if (! $actor->hasPermission('integration.manage')) {
            throw new IntegrationRejected(('This needs '.PermissionName::phrase('integration.manage').'.'), 'forbidden', 403);
        }
    }

    /** @param  list<string>  $kinds */
    private function kinds(array $kinds): string
    {
        return implode(' or ', array_map(fn (string $k) => mb_strtolower((string) (config('humiq.integration.kinds', [])[$k] ?? $k)), $kinds));
    }

    /** The sender's occurred_at (ISO-8601), normalised to UTC; null when absent or unreadable (ordering then falls back to receipt). */
    private function occurredAt(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 64) {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s.u\Z');
        } catch (Throwable) {
            return null;
        }
    }

    private function correlationId(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $value) ? $value : (string) Str::ulid();
    }
}
