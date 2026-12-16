<?php

namespace App\Domain\Notifications\Exceptions;

use RuntimeException;

/**
 * Acceptance closure (ops rehearsal): every recipient of an e-mail is on a reserved, undeliverable domain (.local, .test,
 * example.* — the demo accounts), which production never mails (SuppressUndeliverableMail). The delivery is recorded as
 * not sent with this message, never as sent, and it is not retried.
 */
final class RecipientNotMailed extends RuntimeException {}
