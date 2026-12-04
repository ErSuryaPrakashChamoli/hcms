<?php

namespace App\Domain\Platform\Support;

use RuntimeException;

/** A change to one of the demo organisation's shared sign-ins (DemoOrganisation::isSharedAccount) was refused. */
final class DemoAccountLocked extends RuntimeException
{
    public const MESSAGE = 'Shared demo sign-in: its password, e-mail and authenticator cannot be changed.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
