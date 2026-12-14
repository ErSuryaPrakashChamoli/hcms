<?php

namespace App\Domain\Employment\Actions;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Exceptions\InvalidLifecycleTransitionException;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Employee intake: "Mark as joined" — an upcoming joiner (pre-employee, pre-boarding, onboarding) becomes an employee on the
 * day they joined (probation, position and reporting lines moved with the date). One action for every caller (Employee 360, the API's lifecycle endpoint), whatever channel brought the
 * joiner in: the real joining date is recorded, then joined → probation through the lifecycle engine, which refuses the
 * move while a joining requirement is unmet (JoiningReadiness → JoiningNotReady). Nothing is written when it refuses.
 */
final class ConfirmJoiningAction
{
    public function __construct(private readonly LifecycleEngine $lifecycle) {}

    /**
     * @param  array<string, mixed>  $metadata  extra transition metadata (e.g. ['source' => 'api'])
     */
    public function handle(Employee $employee, CarbonInterface|string $joiningDate, ?string $reason = null, array $metadata = []): Employee
    {
        if (! in_array($employee->lifecycle_state, JoiningReadiness::FROM, true)) {
            throw new InvalidLifecycleTransitionException('Only an upcoming joiner can be marked as joined.');
        }
        $date = Carbon::parse($joiningDate)->startOfDay();
        if ($date->isAfter(today())) {
            throw new InvalidLifecycleTransitionException('Someone cannot join on a day still to come: change the expected joining date instead.');
        }
        // Checked before anything changes (the engine checks again inside the move), so a refusal leaves the record as it was.
        app(JoiningReadiness::class)->assertCanJoin($employee);

        return DB::transaction(function () use ($employee, $date, $reason, $metadata) {
            $attributes = ['joining_date' => $date];
            // Probation runs from the day they really joined: the same length, moved with the date.
            $planned = UpcomingJoiners::expectedDate($employee);
            if ($planned !== null && ! $planned->isSameDay($date) && $employee->probation_end_date !== null) {
                $attributes['probation_end_date'] = UpcomingJoiners::movedProbationEnd($planned, $date, $employee->probation_end_date);
            }
            $employee->withAuditReason($reason)->update($attributes);
            if ($planned !== null && ! $planned->isSameDay($date)) {
                // The position and reporting lines planned for that day start on the day they really joined.
                app(UpcomingJoiners::class)->redateHireRows($employee, $planned, $date, $reason ?? 'Joined on '.$date->toDateString());
            }
            $this->lifecycle->transition($employee, LifecycleState::Joined, $date, $reason, $metadata);
            $this->lifecycle->transition($employee, LifecycleState::Probation, $date, $reason, $metadata);

            return $employee->refresh();
        });
    }
}
