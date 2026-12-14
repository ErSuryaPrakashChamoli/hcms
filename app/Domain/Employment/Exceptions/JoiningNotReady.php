<?php

namespace App\Domain\Employment\Exceptions;

use App\Domain\Lifecycle\Exceptions\InvalidLifecycleTransitionException;

/**
 * An upcoming joiner cannot become an employee yet: a joining requirement the organisation set is not met
 * (JoiningReadiness). A refused lifecycle move, so every caller that already handles one (screens, the API) shows it.
 */
final class JoiningNotReady extends InvalidLifecycleTransitionException
{
    /** @param  list<string>  $requirements  the keys of the requirements not met (documents, verified, details, tasks, approval) */
    public function __construct(string $message, public readonly array $requirements = [])
    {
        parent::__construct($message);
    }
}
