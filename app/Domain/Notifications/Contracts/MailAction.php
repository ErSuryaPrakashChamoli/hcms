<?php

namespace App\Domain\Notifications\Contracts;

use App\Domain\Notifications\Models\NotificationDelivery;

/**
 * A delivery's source (a MailEnvelope) that puts a button in its e-mail. The link is built when the mail is sent, so a
 * private link never sits in the delivery log.
 */
interface MailAction
{
    /** @return array{label: string, url: string}|null */
    public function mailAction(NotificationDelivery $delivery): ?array;
}
