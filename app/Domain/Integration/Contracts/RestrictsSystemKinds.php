<?php

namespace App\Domain\Integration\Contracts;

/**
 * RMS integration: a handler whose events only some kinds of integration may send (recruitment events only from a
 * `recruitment` system). The hub refuses the event at receipt (403 forbidden), before anything is stored.
 */
interface RestrictsSystemKinds
{
    /** @return list<string> integration kinds (config humiq.integration.kinds) */
    public static function systemKinds(): array;
}
