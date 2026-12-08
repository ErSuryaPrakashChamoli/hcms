<?php

namespace App\Domain\Integration\Exceptions;

use RuntimeException;

/**
 * RMS integration: the event cannot be applied until a person answers (a value to map, a returning employee to confirm,
 * missing information, or an earlier event of the same subject still waiting). Neither a refusal nor a transient error:
 * the business effect rolls back, the event is parked as needs_review with these questions, and an audited reprocess
 * applies it once answered. Never retried automatically.
 */
class IntegrationNeedsReview extends RuntimeException
{
    /**
     * @param  list<array<string, mixed>>  $questions  each with at least `key`, `kind` and `message`
     */
    public function __construct(string $message, public readonly array $questions, public readonly ?string $subjectReference = null)
    {
        parent::__construct($message);
    }
}
