<?php

namespace App\Domain\Employment\Services;

use App\Domain\Integration\Models\InboundEvent;
use Illuminate\Support\Collection;

/**
 * RMS integration: the recruitment events that wait for a person here. An event parked with a question of its own is what
 * people answer; one parked only because an earlier event of its application goes first ("waiting") is applied by itself
 * once that one is answered, so everything about it points at the earlier event.
 */
final class RecruitmentReviews
{
    /** Whether the event is parked with a question of its own. */
    public static function asks(InboundEvent $event): bool
    {
        return $event->needsReview() && self::questions($event) !== [];
    }

    /** Whether its questions can be answered in the form (employment data requirements are settled in Setup, then reprocessed). */
    public static function answerable(InboundEvent $event): bool
    {
        return $event->needsReview() && collect(self::questions($event))->contains(fn (array $q) => ($q['kind'] ?? null) !== 'requirements');
    }

    /** @return list<string> what is asked, in words */
    public static function reasons(InboundEvent $event): array
    {
        return array_values(array_unique(array_filter(array_map(fn (array $q) => (string) ($q['message'] ?? ''), self::questions($event)))));
    }

    /** The event to answer: this one, or the earlier event of the application it waits for (null while none is parked). */
    public function toAnswer(InboundEvent $event): ?InboundEvent
    {
        if (! $event->needsReview()) {
            return null;
        }
        if (self::asks($event)) {
            return $event;
        }

        return $event->subject_reference === null ? null : $this->parkedBefore($event)->first(fn (InboundEvent $e) => self::asks($e));
    }

    /** Whether an earlier formal hand-over of the same application is parked too (people were told of it then). */
    public function handOverAlreadyWaiting(InboundEvent $event): bool
    {
        return $this->parkedBefore($event)->contains(fn (InboundEvent $e) => $e->event_type === 'candidate.handed_over');
    }

    /** Every event with a question of its own, oldest first. @return Collection<int, InboundEvent> */
    public function open(int $limit = 50): Collection
    {
        return InboundEvent::query()->with('system')->where('status', 'needs_review')->whereIn('event_type', RecruitmentHandOvers::EVENT_TYPES)
            ->orderBy('id')->get($this->columns())->filter(fn (InboundEvent $e) => self::asks($e))->take($limit)->values();
    }

    /** @return Collection<int, InboundEvent> */
    private function parkedBefore(InboundEvent $event): Collection
    {
        return InboundEvent::query()->where('integration_system_id', $event->integration_system_id)->where('subject_reference', $event->subject_reference)
            ->where('id', '<', $event->id)->where('status', 'needs_review')->orderBy('id')->get();
    }

    /** @return list<array<string, mixed>> */
    private static function questions(InboundEvent $event): array
    {
        return array_values(array_filter((array) $event->review, fn ($q) => is_array($q) && ($q['kind'] ?? null) !== 'waiting'));
    }

    /** Without the encrypted payload. @return list<string> */
    private function columns(): array
    {
        return ['id', 'tenant_id', 'integration_system_id', 'event_type', 'subject_reference', 'status', 'review', 'received_at'];
    }
}
