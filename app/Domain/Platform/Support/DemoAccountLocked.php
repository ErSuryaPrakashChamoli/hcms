<?php

namespace App\Domain\Platform\Support;

use RuntimeException;

/** A change to one of the demo organisation's shared sign-ins (DemoOrganisation::isSharedAccount) was refused. */
final class DemoAccountLocked extends RuntimeException
{
    public const MESSAGE = 'This is a shared demo sign-in: its password, e-mail address and authenticator stay as they are, so everyone using the demo can sign in.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
