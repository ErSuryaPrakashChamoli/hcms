<?php

namespace App\Domain\Integration\Contracts;

use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;

/**
 * A handler that tells the sending system how its event ended when it did not succeed (parked for review, refused, or given
 * up after retries). The hub calls it after the outcome is stored, outside the business transaction; a failure here is
 * reported and never changes the outcome. Success is the handler's own business (it publishes what it did).
 */
interface ReportsOutcome
{
    /**
     * @param  'needs_review'|'failed'|'dead_letter'  $status
     * @param  array{reason?: ?string, http_status?: ?int, message?: string, questions?: list<array<string, mixed>>}  $detail
     */
    public function outcome(InboundEvent $event, IntegrationSystem $system, string $status, array $detail): void;
}
