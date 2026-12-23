<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\Employment\Services\RecruitmentAcknowledgements;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Exit\Services\RecruitmentSeparations;
use App\Domain\Integration\Contracts\InboundEventHandler;
use App\Domain\Integration\Contracts\ReferencesSubject;
use App\Domain\Integration\Contracts\ReportsOutcome;
use App\Domain\Integration\Contracts\RestrictsSystemKinds;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;

/**
 * RMS integration: the hub's handler for the recruitment events (RecruitmentHandOvers::EVENT_TYPES). Only a recruitment
 * integration may send them; each event is about one recruitment application (its subject), so the events of one
 * application are applied in order. Separations of people it handed over (contract 1.4) go to RecruitmentSeparations.
 */
final class RecruitmentEventHandler implements InboundEventHandler, ReferencesSubject, ReportsOutcome, RestrictsSystemKinds
{
    public function __construct(private readonly RecruitmentHandOvers $handOvers) {}

    public static function systemKinds(): array
    {
        return ['recruitment'];
    }

    public static function subjectReference(array $data): ?string
    {
        return RecruitmentOffer::subject($data);
    }

    public function handle(InboundEvent $event, IntegrationSystem $system, array $data): array
    {
        if (in_array($event->event_type, RecruitmentSeparations::INBOUND, true)) {
            return app(RecruitmentSeparations::class)->apply($event, $system, $data);
        }

        return $this->handOvers->apply($event, $system, $data);
    }

    /** Employee intake: a hand-over on hold or refused is acknowledged to the recruitment system (RecruitmentAcknowledgements). */
    public function outcome(InboundEvent $event, IntegrationSystem $system, string $status, array $detail): void
    {
        app(RecruitmentAcknowledgements::class)->outcome($event, $system, $status, $detail);
    }
}
