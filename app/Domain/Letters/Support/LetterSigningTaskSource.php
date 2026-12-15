<?php

namespace App\Domain\Letters\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Contracts\ExperienceTaskSource;
use App\Domain\Experience\Support\ExperienceTask;
use App\Domain\Identity\Models\User;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Services\LetterSigning;
use App\Filament\Pages\SignLetter;
use Illuminate\Support\Collection;

/**
 * Documents and letters — e-signature: "My tasks" items for letters waiting for this person's signature now (their turn in
 * the order, not past expiry), whether they sign for the organisation or as the employee. Due at the request's expiry.
 */
final class LetterSigningTaskSource implements ExperienceTaskSource
{
    public function __construct(private readonly LetterSigning $signing) {}

    public function tasksFor(User $user, ?Employee $employee): Collection
    {
        return $this->signing->waitingFor($user)->map(fn (LetterSigner $signer) => new ExperienceTask(
            'letters', 'sign',
            'Sign letter '.$signer->request->letter->number.': '.$signer->request->letter->subject,
            $signer->request->letter->number,
            $signer->request->expires_at,
            SignLetter::getUrl(['signer' => $signer->id]),
            ['letter_type' => $signer->request->letter->type, 'employee_id' => $signer->request->employee_id],
        ));
    }
}
