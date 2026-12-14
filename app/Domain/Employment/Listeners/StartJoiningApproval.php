<?php

namespace App\Domain\Employment\Listeners;

use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * HCM programme L4: an upcoming joiner created by any channel (hire form, upload, API, recruitment hand-over) gets the
 * joining approval started at once when the organisation chose so. It runs after the creation commits, so a refused or
 * failed start never undoes the joiner.
 */
final class StartJoiningApproval
{
    public function handle(EmploymentEvent $event): void
    {
        if ($event->name !== 'employee.created' || ! $event->subject instanceof Employee) {
            return;
        }
        $employee = $event->subject;
        $by = auth()->user();
        DB::afterCommit(fn () => app(JoiningReadiness::class)->startAutomatically($employee->fresh() ?? $employee, $by instanceof User ? $by : null));
    }
}
