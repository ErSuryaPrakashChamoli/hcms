<?php

namespace App\Domain\Employment\Services;

use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Enterprise\Services\Webhooks;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;

/**
 * Employee intake (docs/api/rms-handover-contract.md §6): what HumIQ tells the recruitment system that handed a candidate
 * over, besides the employee webhooks:
 * - handover.on_hold — an event is parked until something is settled; each reason says who acts (`sender`: send the event
 *   again with the value fixed; `humiq`: HR settles it here and the event is applied without anything from the sender);
 * - handover.rejected — an event was refused (its code, as the synchronous answer would have given) or given up after
 *   retries (`processing_failed`, no internals);
 * - document.correction_requested — HR rejected a document the recruitment system sent: collect a corrected one and send it
 *   with the next event (a different file is a new document; the same file again is ignored).
 * Only the recruitment system's own endpoint hears these, and never personal data beyond the references it gave HumIQ.
 * Any event on hold is also told to the people here who answer it, and so is a formal hand-over that waits behind one
 * (RecruitmentHandOverNotices); the sender hears nothing of the latter.
 */
final class RecruitmentAcknowledgements
{
    /** Parked-question kind => [who acts, what it means]. `waiting` (an earlier event goes first) is never reported. */
    public const REASONS = [
        'missing' => ['sender', 'The expected joining date is missing or already past: send the event again with a date to come.'],
        'mapping' => ['humiq', 'An organisation value is not known in HumIQ yet: HR is matching it.'],
        'requirements' => ['humiq', 'HumIQ\'s employment data requirements refuse this joiner: HR is looking at it.'],
        'possible_duplicate' => ['humiq', 'Someone with the same details is already on record: HR is checking.'],
        'returning_employee' => ['humiq', 'The candidate may be a former employee: HR is checking.'],
    ];

    public function __construct(private readonly Webhooks $webhooks, private readonly RecruitmentHandOverNotices $notices, private readonly RecruitmentReviews $reviews) {}

    /**
     * @param  'needs_review'|'failed'|'dead_letter'  $status
     * @param  array{reason?: ?string, http_status?: ?int, message?: string, questions?: list<array<string, mixed>>}  $detail
     */
    public function outcome(InboundEvent $event, IntegrationSystem $system, string $status, array $detail): void
    {
        if (! in_array($event->event_type, RecruitmentHandOvers::EVENT_TYPES, true)) {
            return;
        }
        $handOver = $this->handOver($system, $event->subject_reference);

        if ($status === 'needs_review') {
            $kinds = array_values(array_unique(array_filter(array_map(fn ($q) => is_array($q) ? (string) ($q['kind'] ?? '') : '', (array) ($detail['questions'] ?? [])),
                fn (string $kind) => $kind !== '' && $kind !== 'waiting')));
            if ($kinds === []) {
                $blocking = $event->event_type === 'candidate.handed_over' ? $this->reviews->toAnswer($event) : null;
                if ($blocking !== null && ! $this->reviews->handOverAlreadyWaiting($event)) {
                    $this->notices->parked($event, $system, RecruitmentReviews::reasons($blocking));
                }

                return;
            }
            $reasons = array_map(fn (string $kind) => ['code' => $kind, 'action_by' => self::REASONS[$kind][0] ?? 'humiq', 'message' => self::REASONS[$kind][1] ?? 'HR is looking at it.'], $kinds);
            $this->webhooks->publish('handover.on_hold', $this->base($event, $handOver) + ['status' => 'on_hold', 'reasons' => $reasons], $handOver, (int) $system->id);
            $this->notices->parked($event, $system, RecruitmentReviews::reasons($event));

            return;
        }

        $reason = (string) ($detail['reason'] ?? 'processing_failed');
        $this->webhooks->publish('handover.rejected', $this->base($event, $handOver) + [
            'status' => $status === 'dead_letter' ? 'given_up' : 'rejected',
            'reason' => $reason,
            'http_status' => $detail['http_status'] ?? null,
            'message' => $status === 'dead_letter' ? 'HumIQ could not apply this event after several attempts; its team has been told.' : mb_substr((string) ($detail['message'] ?? ''), 0, 300),
        ], $handOver, (int) $system->id);
    }

    /** HR rejected a document a recruitment system sent: ask that system for a corrected one. */
    public function documentRejected(EmployeeDocument $document): void
    {
        if ($document->source !== 'rms' || $document->status !== 'rejected') {
            return;
        }
        $handOver = AccessScope::withoutScoping(fn () => RecruitmentHandOver::query()->where('employee_id', $document->employee_id)->latest('id')->first());
        if ($handOver === null) {
            return;
        }
        $entry = collect((array) ($handOver->documents ?? []))->first(fn ($d) => is_array($d) && (int) ($d['document_id'] ?? 0) === (int) $document->id);
        $employee = $document->employee()->withoutGlobalScope(AccessScope::class)->first();

        $this->webhooks->publish('document.correction_requested', [
            'application_id' => $handOver->application_reference, 'candidate_id' => $handOver->candidate_reference, 'offer_id' => $handOver->offer_reference,
            'handover_reference' => $handOver->handover_reference, 'employee_code' => $employee?->employee_code,
            'document' => array_filter(['id' => $document->source_reference, 'type' => $entry['type'] ?? null, 'file_name' => $document->original_name, 'sha256' => $document->sha256]),
            'correction' => mb_substr((string) ($document->review_note ?? ''), 0, 500) ?: 'The document could not be accepted; send a clear, complete copy.',
        ], $handOver, (int) $handOver->integration_system_id);
    }

    private function handOver(IntegrationSystem $system, ?string $application): ?RecruitmentHandOver
    {
        if ($application === null) {
            return null;
        }

        return AccessScope::withoutScoping(fn () => RecruitmentHandOver::query()->where('integration_system_id', $system->id)->where('application_reference', $application)->first());
    }

    /**
     * The references the recruitment system gave (never HumIQ ids beyond the employee code). An event refused or parked before
     * any hand-over was recorded carries them only in its own payload (until that is purged).
     *
     * @return array<string, mixed>
     */
    private function base(InboundEvent $event, ?RecruitmentHandOver $handOver): array
    {
        $data = is_array($event->payload) ? $event->payload : [];
        $sent = fn (string $path) => is_scalar($value = data_get($data, $path)) && (string) $value !== '' ? mb_substr((string) $value, 0, 191) : null;

        return [
            'event_id' => $event->external_event_id, 'event_type' => $event->event_type, 'correlation_id' => $event->correlation_id,
            'application_id' => $handOver?->application_reference ?? $event->subject_reference ?? $sent('application_id'),
            'candidate_id' => $handOver?->candidate_reference ?? $sent('candidate.id'),
            'offer_id' => $handOver?->offer_reference ?? $sent('offer.id'),
            'handover_reference' => $handOver?->handover_reference ?? $sent('handover.reference'),
        ];
    }
}
