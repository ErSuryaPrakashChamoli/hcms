<?php

namespace App\Domain\Notifications\Contracts;

use App\Domain\Notifications\Models\NotificationDelivery;

/** A delivery's source (a MailEnvelope) whose e-mail has its own look instead of the standard notification layout. */
interface MailView
{
    /** @return array{view: string, data: array<string, mixed>} a markdown mail view; it also gets bodyText and action */
    public function mailView(NotificationDelivery $delivery): array;
}
