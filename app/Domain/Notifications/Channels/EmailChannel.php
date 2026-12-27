<?php

namespace App\Domain\Notifications\Channels;

use App\Domain\Notifications\Contracts\MailAction;
use App\Domain\Notifications\Contracts\MailEnvelope;
use App\Domain\Notifications\Contracts\MailView;
use App\Domain\Notifications\Exceptions\RecipientNotMailed;
use App\Domain\Notifications\Mail\NotificationMail;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Support\Observability\PlatformReadiness;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Mail;

final class EmailChannel implements Channel
{
    public function send(NotificationDelivery $delivery): void
    {
        $address = $delivery->recipient ?: $delivery->user?->email ?? throw new \RuntimeException('No email address for delivery.');

        // HROne parity WO-13: a source that shapes its e-mail (more recipients, copies, attachments); none = as before.
        $class = $delivery->source_type !== null ? (Relation::getMorphedModel($delivery->source_type) ?? $delivery->source_type) : null;
        $envelope = $class !== null && is_subclass_of($class, MailEnvelope::class) ? $delivery->source : null;
        $addresses = $envelope instanceof MailEnvelope ? $envelope->mailAddresses($delivery) : [];
        $this->refuseUnmailable([$address, ...($addresses['to'] ?? []), ...($addresses['cc'] ?? []), ...($addresses['bcc'] ?? [])]);
        if (! $envelope instanceof MailEnvelope) {
            // HROne parity WO-4: events listed as plain text go without the layout (no link to the application); none = as before.
            $plain = in_array($delivery->event, (array) config('humiq.notifications.plain_text_events', []), true);
            Mail::to($address)->send(new NotificationMail($delivery->subject, $delivery->body, plainText: $plain));

            return;
        }
        Mail::to([$address, ...($addresses['to'] ?? [])])
            ->cc($addresses['cc'] ?? [])
            ->bcc($addresses['bcc'] ?? [])
            ->send(new NotificationMail($delivery->subject, $delivery->body, $envelope->mailAttachments($delivery),
                action: $envelope instanceof MailAction ? $envelope->mailAction($delivery) : null,
                look: $envelope instanceof MailView ? $envelope->mailView($delivery) : null));
    }

    /**
     * Acceptance closure (ops rehearsal): production takes reserved addresses off every message (SuppressUndeliverableMail),
     * so a message whose recipients are all reserved reaches nobody. Say so (recorded as not sent) instead of reading as sent.
     *
     * @param  list<string>  $recipients
     */
    private function refuseUnmailable(array $recipients): void
    {
        if (! app()->isProduction() || collect($recipients)->contains(fn ($recipient) => ! PlatformReadiness::isReservedEmail((string) $recipient))) {
            return;
        }

        throw new RecipientNotMailed('Not mailed: the address is on a reserved domain (a demo account), which is never mailed.');
    }
}
