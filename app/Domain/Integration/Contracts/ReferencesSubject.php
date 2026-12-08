<?php

namespace App\Domain\Integration\Contracts;

/**
 * RMS integration: a handler whose events are about one external subject (a recruitment application). The hub stores the
 * reference on the event at receipt — for monitoring, and so later events of the same subject wait for an earlier one
 * that is parked for review.
 */
interface ReferencesSubject
{
    /** @param  array<string, mixed>  $data */
    public static function subjectReference(array $data): ?string;
}
