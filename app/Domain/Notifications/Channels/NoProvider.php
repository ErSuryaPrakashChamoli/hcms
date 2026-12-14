<?php

namespace App\Domain\Notifications\Channels;

/**
 * Programme M3 (security S2): a channel with no delivery provider behind it (SMS, WhatsApp, push until one is connected).
 * Nothing reaches the person, so a delivery through it is recorded as `not_sent`, never as sent.
 */
interface NoProvider {}
