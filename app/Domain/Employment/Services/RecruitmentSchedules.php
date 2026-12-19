<?php

namespace App\Domain\Employment\Services;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Attendance\Models\WorkSchedule;
use App\Domain\Attendance\Models\WorkScheduleAssignment;
use App\Domain\Attendance\Services\ScheduleAssignments;
use App\Domain\Attendance\Services\ShiftResolver;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Services\Timeline;
use Illuminate\Support\Carbon;

/**
 * RMS integration, contract 1.3: the shift a recruitment system hands over is a note until the person joins. HumIQ gives an
 * employee a work schedule (a weekly pattern), not a shift, so on the joining day:
 * - nothing happens when HR already assigned a schedule from that day on, or the schedule rules already give only that shift;
 * - the schedule is assigned when exactly one schedule in use for their company works that shift and no other;
 * - otherwise their timeline asks HR to assign one.
 */
final class RecruitmentSchedules
{
    public function __construct(
        private readonly ScheduleAssignments $assignments,
        private readonly ShiftResolver $resolver,
        private readonly EntityApplicability $applicability,
        private readonly Timeline $timeline,
    ) {}

    /** A system process: it reads every schedule and the employee whoever marked them as joined. */
    public function onJoining(RecruitmentHandOver $handOver, Employee $employee, Carbon $date): void
    {
        AccessScope::withoutScoping(fn () => $this->apply($handOver, $employee, $date->copy()->startOfDay()));
    }

    private function apply(RecruitmentHandOver $handOver, Employee $employee, Carbon $date): void
    {
        $shift = Shift::query()->find((int) ($handOver->position_ids['shift_id'] ?? 0));
        if ($shift === null) {
            return; // none was handed over, or HumIQ did not know it (noted on the hand-over)
        }
        $assigned = WorkScheduleAssignment::query()->where('employee_id', $employee->id)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date->toDateString()))->exists();
        if ($assigned) {
            return;
        }
        [$current] = $this->resolver->scheduleFor($employee, $date);
        if ($current !== null && self::worksOnly($current, $shift)) {
            return;
        }

        $companyId = EmployeePosition::query()->where('employee_id', $employee->id)->effectiveOn($date)->orderByDesc('effective_from')->value('company_id');
        $schedules = WorkSchedule::query()->where('status', 'active')->effectiveOn($date)->get()
            ->filter(fn (WorkSchedule $s) => self::worksOnly($s, $shift) && ($companyId === null || $this->applicability->appliesTo($s, (int) $companyId, $date)));
        $system = (string) $handOver->system()->value('name');
        if ($schedules->count() === 1) {
            $schedule = $schedules->first();
            $this->assignments->assignAsSystem($employee, $schedule, $date, "Shift chosen in {$system}");
            $this->timeline->record($employee, 'attendance', "Work schedule assigned: {$schedule->name}", $date, "For the shift {$shift->name}, chosen in {$system}.", $handOver);

            return;
        }
        $this->timeline->record($employee, 'attendance', 'Work schedule to assign', $date,
            "{$system} handed them over for the shift {$shift->name}. ".($schedules->isEmpty() ? 'No work schedule uses only that shift' : 'More than one work schedule uses that shift').': assign one.', $handOver);
    }

    private static function worksOnly(WorkSchedule $schedule, Shift $shift): bool
    {
        $shifts = collect($schedule->pattern ?? [])->flatMap(fn ($week) => array_values((array) $week))->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        return $shifts === [(int) $shift->id];
    }
}
