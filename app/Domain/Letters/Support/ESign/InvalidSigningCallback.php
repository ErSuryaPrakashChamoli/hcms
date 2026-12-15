<?php

namespace App\Domain\Letters\Support\ESign;

use RuntimeException;

/** An e-sign provider callback that is refused: a bad or stale signature, or a body HumIQ cannot read. */
final class InvalidSigningCallback extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'rejected', public readonly int $status = 401)
    {
        parent::__construct($message);
    }
}
