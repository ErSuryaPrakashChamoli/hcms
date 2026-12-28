<?php

namespace App\Domain\Employment\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\RecruitmentReviews;
use App\Domain\Experience\Contracts\ExperienceTaskSource;
use App\Domain\Experience\Support\ExperienceTask;
use App\Domain\Identity\Models\User;
use App\Domain\Integration\Models\InboundEvent;
use App\Filament\Pages\RecruitmentConnection;
use Illuminate\Support\Collection;

/** "My tasks" for people who answer integrations (integration.manage): what a recruitment system sent that waits for an answer. Due at once. */
final class RecruitmentReviewTaskSource implements ExperienceTaskSource
{
    public function __construct(private readonly RecruitmentReviews $reviews) {}

    public function tasksFor(User $user, ?Employee $employee): Collection
    {
        if (! $user->hasPermission('integration.manage')) {
            return collect();
        }

        return $this->reviews->open()->map(fn (InboundEvent $event) => new ExperienceTask(
            'employment', 'recruitment_review',
            "Answer {$event->system?->name}: application {$event->subject_reference}",
            $event->subject_reference,
            $event->received_at,
            // The page also needs integration.view.
            $user->hasPermission('integration.view') ? RecruitmentConnection::reviewUrl($event) : null,
        ));
    }
}
