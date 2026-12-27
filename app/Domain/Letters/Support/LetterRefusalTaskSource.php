<?php

namespace App\Domain\Letters\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Contracts\ExperienceTaskSource;
use App\Domain\Experience\Support\ExperienceTask;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Letters\Services\AppointmentAcceptance;
use App\Filament\Resources\Letters\LetterResource;
use Illuminate\Support\Collection;

/** "My tasks" for people who issue letters: an employee did not accept their appointment letter and has no access. Due at once. */
final class LetterRefusalTaskSource implements ExperienceTaskSource
{
    public function __construct(private readonly AppointmentAcceptance $acceptance) {}

    public function tasksFor(User $user, ?Employee $employee): Collection
    {
        return $this->acceptance->unresolved($user)->map(fn (LetterSigningRequest $request) => new ExperienceTask(
            'letters', 'not_accepted',
            'Appointment letter not accepted: '.($request->signers->first(fn (LetterSigner $s) => $s->isEmployee())?->name ?? $request->letter->number),
            $request->letter->number,
            $request->access_withdrawn_at,
            LetterResource::getUrl('view', ['record' => $request->letter_id]),
            ['letter_type' => $request->letter->type, 'employee_id' => $request->employee_id],
        ));
    }
}
