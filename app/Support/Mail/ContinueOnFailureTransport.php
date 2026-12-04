<?php

namespace App\Support\Mail;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Wraps every mailer's transport (HumiqMailManager). On a screen a failed send is recorded (MailFailures) and the work
 * carries on; a queue worker or command still gets the error, so a queued mail is retried and lands in failed jobs.
 */
final class ContinueOnFailureTransport implements TransportInterface
{
    public function __construct(private readonly TransportInterface $transport) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return $this->transport->send($message, $envelope);
        } catch (TransportExceptionInterface $e) {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                throw $e;
            }
            app(MailFailures::class)->record($e);

            return null;
        }
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
