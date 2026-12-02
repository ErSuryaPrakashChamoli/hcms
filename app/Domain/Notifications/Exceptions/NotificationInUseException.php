<?php

namespace App\Domain\Notifications\Exceptions;

use RuntimeException;

/** A notification rule or template something still depends on: the message says what, and what to do instead. */
class NotificationInUseException extends RuntimeException {}
