<?php

namespace App\Support\Mail;

use Illuminate\Mail\MailManager;

/** Every mailer sends through ContinueOnFailureTransport (a failed mail never stops the work on a screen). */
final class HumiqMailManager extends MailManager
{
    public function build($config)
    {
        $mailer = parent::build($config);
        $mailer->setSymfonyTransport(new ContinueOnFailureTransport($mailer->getSymfonyTransport()));

        return $mailer;
    }
}
