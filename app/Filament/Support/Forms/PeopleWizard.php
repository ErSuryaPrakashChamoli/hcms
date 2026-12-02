<?php

namespace App\Filament\Support\Forms;

use Filament\Schemas\Components\Wizard;
use Filament\Support\Components\Attributes\Exposed;

/**
 * Filament's wizard for record forms (FormWizard). Steps that can be opened from the step list (editing a record)
 * still check the step being left when Next is pressed: Filament skips that check for skippable wizards. Everything
 * else about Next (the step's key, a disabled or unauthorised Next, steps added or removed by the check) is Filament's.
 */
class PeopleWizard extends Wizard
{
    private bool $checkingStep = false;

    #[Exposed]
    public function nextStep(mixed $currentStepIndex = null, mixed $currentStepKey = null): void
    {
        $this->checkingStep = true;
        try {
            parent::nextStep($currentStepIndex, $currentStepKey);
        } finally {
            $this->checkingStep = false;
        }
    }

    public function isSkippable(): bool
    {
        return ! $this->checkingStep && parent::isSkippable();
    }
}
