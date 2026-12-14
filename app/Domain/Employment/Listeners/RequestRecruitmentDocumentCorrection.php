<?php

namespace App\Domain\Employment\Listeners;

use App\Domain\Documents\Events\DocumentReviewed;
use App\Domain\Employment\Services\RecruitmentAcknowledgements;

/**
 * Employee intake: HR rejected a document a recruitment system handed over — that system is asked for a corrected one
 * (document.correction_requested). Sent after the rejection commits; a delivery problem never undoes the rejection.
 */
final class RequestRecruitmentDocumentCorrection
{
    public function handle(DocumentReviewed $event): void
    {
        if (! $event->verified && $event->document->source === 'rms') {
            app(RecruitmentAcknowledgements::class)->documentRejected($event->document);
        }
    }
}
