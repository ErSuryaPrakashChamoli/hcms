<?php

namespace App\Domain\Employment\Services;

use App\Domain\Attendance\Models\WorkScheduleAssignment;
use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Leave\Services\LeaveAccrual;
use App\Domain\Leave\Services\LeaveYear;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\Payroll\Contracts\SalaryArrearsWriter;
use App\Domain\Payroll\Services\JoiningDateMonths;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * "Correct joining date" (owner, 2026-12-30): the joining date of someone who has already joined was recorded wrong. An
 * upcoming joiner's date moves through UpcomingJoiners / ConfirmJoiningAction instead.
 *
 * - employee.lifecycle, the record's view and access scope, a reason; never one's own date.
 * - Moved together, in one transaction: joining_date; the probation end while on probation (same length); the position,
 *   the reporting line of each type and the work schedule that start on the old date; the leave year's credits
 *   (LeaveAccrual::joiningMoved). Anything that starts on another day is left alone.
 * - Salary is written only by Compensation: for an earlier date the same salary from the new date is, when asked for,
 *   proposed there and approved as any other; whether its closed months are paid as arrears is asked when it takes effect.
 * - Closed payroll, attendance on file, earlier leave years and the lifecycle log (append-only) are never changed; the
 *   preview names what is left to HR.
 */
final class JoiningDateCorrections
{
    public function __construct(
        private readonly AccessScopes $scopes,
        private readonly LeaveAccrual $accrual,
        private readonly LeaveYear $years,
        private readonly Timeline $timeline,
        private readonly SalaryAssignments $salaries,
        private readonly SalaryArrearsWriter $arrears,
        private readonly JoiningDateMonths $months,
    ) {}

    /** Whether the date of this employee is corrected here (they have joined and not left). */
    public static function applies(Employee $employee): bool
    {
        return $employee->joining_date !== null && $employee->lifecycle_state->isEmployed() && ! in_array($employee->lifecycle_state, JoiningReadiness::FROM, true);
    }

    /** Why $actor may not correct this employee's date (null = may). */
    public function refusal(User $actor, Employee $employee): ?string
    {
        return match (true) {
            ! $actor->hasPermission('employee.lifecycle') || ! $actor->can('view', $employee) => 'You cannot correct joining dates (needs the lifecycle right).',
            ! $this->scopes->allows($actor, $employee) => 'This employee is outside your access.',
            $employee->user_id !== null && (int) $employee->user_id === (int) $actor->id => 'Someone else corrects your own joining date.',
            ! self::applies($employee) => 'Only the joining date of someone who has joined and not left is corrected here.',
            default => null,
        };
    }

    /** Why the date cannot be this one (null = it can). */
    public function dateRefusal(Employee $employee, CarbonInterface $new): ?string
    {
        $old = $employee->joining_date;
        $day = fn (CarbonInterface $date): string => $date->format('j M Y');
        if ($new->isSameDay($old)) {
            return 'That is already the joining date.';
        }
        if ($new->isAfter(today())) {
            return 'The joining date cannot be in the future.';
        }
        foreach (['confirmation_date' => 'confirmed', 'exit_date' => 'leaving'] as $column => $word) {
            if ($employee->{$column} !== null && $new->gt($employee->{$column})) {
                return 'They are '.$word.' on '.$day($employee->{$column}).': the joining date cannot be later.';
            }
        }
        $positions = $this->rows(EmployeePosition::class, $employee);
        $earlier = $positions->filter(fn (Model $r) => $r->effective_from->lt($old));
        if ($earlier->contains(fn (Model $r) => $r->effective_to === null || $r->effective_to->gte($new))) {
            return 'They held a position here on '.$day($new).' already: the joining date cannot be that early.';
        }
        $ends = $positions->first(fn (Model $r) => $r->effective_from->isSameDay($old))?->effective_to;
        if ($ends !== null && $new->gt($ends)) {
            return 'Their first position ended on '.$day($ends).': the joining date cannot be later.';
        }

        return null;
    }

    /**
     * What the correction changes and what it leaves to HR. Nothing is written.
     *
     * @return array{refusal: ?string, old: Carbon, new: Carbon, probation: ?Carbon, moves: list<string>, leave: list<array{code: string, name: string, days: float, check: bool}>, salary: ?EmployeeSalaryAssignment, salary_refusal: ?string, todo: list<string>}
     */
    public function preview(Employee $employee, CarbonInterface|string $date, User $actor): array
    {
        $old = $employee->joining_date->copy()->startOfDay();
        $new = Carbon::parse($date)->startOfDay();
        $base = ['refusal' => $this->refusal($actor, $employee) ?? $this->dateRefusal($employee, $new), 'old' => $old, 'new' => $new,
            'probation' => null, 'moves' => [], 'leave' => [], 'salary' => null, 'salary_refusal' => null, 'todo' => []];
        if ($base['refusal'] !== null) {
            return $base;
        }
        $probe = clone $employee;
        $probe->joining_date = $new;
        $leave = $this->accrual->joiningMoved($probe, $old);
        $salary = $this->salaryToExtend($employee, $old, $new);

        return array_merge($base, [
            'probation' => $this->probationEnd($employee, $old, $new),
            'moves' => array_keys(array_filter(['Position' => $this->movable(EmployeePosition::class, $employee, $old, $new)->isNotEmpty(),
                'Reporting line' => $this->movable(ReportingRelationship::class, $employee, $old, $new)->isNotEmpty(),
                'Work schedule' => $this->movable(WorkScheduleAssignment::class, $employee, $old, $new)->isNotEmpty()])),
            'leave' => $leave,
            'salary' => $salary,
            'salary_refusal' => $salary === null ? null : $this->salaryRefusal($employee, $salary, $new, $actor),
            'todo' => $this->todo($employee, $old, $new, $salary, $leave),
        ]);
    }

    /**
     * @param  bool  $withSalary  also ask for the same salary from the new date (when preview() offers it)
     * @return array{employee: Employee, salary: ?CompensationChange, salary_refusal: ?string}
     */
    public function correct(Employee $employee, CarbonInterface|string $date, string $reason, User $actor, bool $withSalary = false): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new RuntimeException('Give a reason of at most 500 characters.');
        }
        $new = Carbon::parse($date)->startOfDay();

        [$employee, $old] = DB::transaction(function () use ($employee, $new, $reason, $actor) {
            // One change of this person at a time; read again under the lock.
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            $refusal = $this->refusal($actor, $employee) ?? $this->dateRefusal($employee, $new);
            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }
            $old = $employee->joining_date->copy()->startOfDay();
            $probation = $this->probationEnd($employee, $old, $new);
            $employee->withAuditReason($reason)->update(['joining_date' => $new] + ($probation === null ? [] : ['probation_end_date' => $probation]));

            foreach ([EmployeePosition::class, ReportingRelationship::class, WorkScheduleAssignment::class] as $model) {
                $this->movable($model, $employee, $old, $new)->each(fn (Model $row) => $row->withAuditReason($reason)->update(['effective_from' => $new]));
            }
            $this->accrual->joiningMoved($employee, $old, true, $reason);

            $this->timeline->record($employee, 'lifecycle', 'Joining date corrected', now(), $old->format('d M Y').' → '.$new->format('d M Y')."\nReason: {$reason}", null,
                ['from' => $old->toDateString(), 'to' => $new->toDateString()]);
            EmploymentEvent::dispatch('employee.joining_date_changed', $employee, $employee, ['expected_joining_date' => $new->toDateString(),
                'previous_expected_joining_date' => $old->toDateString(), 'joining_date' => $new->toDateString()]);

            return [$employee->refresh(), $old];
        });

        // After the correction is saved: a salary that cannot be asked for never undoes the date.
        $change = null;
        $refused = null;
        if ($withSalary && ($row = $this->salaryToExtend($employee, $old, $new)) !== null) {
            try {
                $change = $this->salaries->propose($employee, $this->salaryInput($row, $new), $actor);
            } catch (CompensationRuleViolation $e) {
                $refused = $e->getMessage();
            }
        }

        return ['employee' => $employee, 'salary' => $change, 'salary_refusal' => $refused];
    }

    private function probationEnd(Employee $employee, Carbon $old, Carbon $new): ?Carbon
    {
        return $employee->probation_end_date !== null && in_array($employee->lifecycle_state, [LifecycleState::Joined, LifecycleState::Probation], true)
            ? UpcomingJoiners::movedProbationEnd($old, $new, $employee->probation_end_date) : null;
    }

    /**
     * The rows that start on the old joining date and can start on the new one: not past their own end, and not over an
     * earlier row of the same kind.
     *
     * @param  class-string<Model>  $model
     * @return Collection<int, Model>
     */
    private function movable(string $model, Employee $employee, Carbon $old, Carbon $new): Collection
    {
        $rows = $this->rows($model, $employee);
        // Reporting lines are one timeline per type; the other kinds have no type.
        $kind = fn (Model $r): ?string => $r->getAttributes()['type'] ?? null;

        return $rows->filter(fn (Model $r) => $r->effective_from->isSameDay($old) && ($r->effective_to === null || $r->effective_to->gte($new))
            && ! $rows->contains(fn (Model $o) => $kind($o) === $kind($r) && $o->effective_from->lt($old) && ($o->effective_to === null || $o->effective_to->gte($new))))->values();
    }

    /**
     * The employee's rows of an effective-dated kind, without the empty ranges a same-day change leaves.
     *
     * @param  class-string<Model>  $model
     * @return Collection<int, Model>
     */
    private function rows(string $model, Employee $employee): Collection
    {
        return $model::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->whereNotNull('effective_from')->orderBy('effective_from')->orderBy('id')->get()
            ->reject(fn (Model $r) => $r->effective_to !== null && $r->effective_to->lt($r->effective_from))->values()->toBase();
    }

    /** The first salary, when it starts on the old joining date and the new one is earlier: the days before it have none. */
    private function salaryToExtend(Employee $employee, Carbon $old, Carbon $new): ?EmployeeSalaryAssignment
    {
        $row = $this->firstSalary($employee, $new);

        return $row !== null && $new->lt($old) && $row->effective_from->isSameDay($old) ? $row : null;
    }

    /** The first salary still in force on or after the date. */
    private function firstSalary(Employee $employee, Carbon $from): ?EmployeeSalaryAssignment
    {
        return EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->active()->where('employee_id', $employee->id)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))->orderBy('effective_from')->first();
    }

    private function salaryRefusal(Employee $employee, EmployeeSalaryAssignment $row, Carbon $new, User $actor): ?string
    {
        if (($refusal = $this->salaries->refusal($employee, $actor)) !== null) {
            return $refusal;
        }
        try {
            $this->salaries->check($employee, $this->salaryInput($row, $new), $actor);
        } catch (CompensationRuleViolation $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function salaryInput(EmployeeSalaryAssignment $row, Carbon $new): array
    {
        return ['effective_from' => $new->toDateString(), 'change_type' => 'hire', 'salary_structure_id' => $row->salary_structure_id, 'ctc_mode' => 'amount', 'ctc_annual' => (float) $row->ctc_annual,
            'currency' => $row->currency, 'component_values' => (array) $row->component_values, 'variable_target_annual' => $row->variable_target_annual,
            'reason' => 'Joining date corrected to '.$new->format('j M Y').': the same salary from that day'];
    }

    /**
     * What stays with HR, one line each.
     *
     * @param  list<array{code: string, name: string, days: float, check: bool}>  $leave
     * @return list<string>
     */
    private function todo(Employee $employee, Carbon $old, Carbon $new, ?EmployeeSalaryAssignment $extends, array $leave): array
    {
        $back = $new->lt($old);
        [$first, $last] = $back ? [$new, $old->copy()->subDay()] : [$old, $new->copy()->subDay()];
        $days = $first->isSameDay($last) ? $first->format('j M Y') : $first->format('j M Y').' to '.$last->format('j M Y');
        $months = $this->months->between($employee, $first, $last);
        $list = fn (array $labels): string => implode(', ', $labels);
        $todo = [];

        $salary = $this->firstSalary($employee, $new);
        if ($back && $extends === null && $salary !== null && $salary->effective_from->gt($new)) {
            $todo[] = 'Salary starts on '.$salary->effective_from->format('j M Y').'. Assign one for the days before it.';
        }
        if ($months['paid'] !== []) {
            $todo[] = match (true) {
                $back && $extends !== null && $this->arrears->enabled() => $list($months['paid']).' payroll is closed. You are asked whether to pay arrears when the salary from the new date takes effect.',
                $back => $list($months['paid']).' payroll is closed. Decide whether to pay '.$days.' as an arrear.',
                default => $list($months['paid']).' payroll is closed. Recover the pay for '.$days.' if it was paid.',
            };
        }
        if ($back && $months['without'] !== []) {
            $todo[] = $list($months['without']).' payroll was closed without them. Decide whether to pay those days as an arrear.';
        }
        if ($months['open'] !== []) {
            $todo[] = 'Calculate '.$list($months['open']).' payroll again.';
        }
        $todo[] = $back ? 'Check attendance for '.$days.'.' : 'Attendance and leave on file for '.$days.' stay as they are.';
        if ($this->years->periodFor($first) < $this->years->periodFor(now())) {
            $todo[] = 'Leave of earlier leave years is not changed. Adjust it under Leave → Balances.';
        }
        foreach (array_filter($leave, fn (array $l) => $l['check']) as $l) {
            $todo[] = $l['name'].' credits on file differ from the policy. Check the balance.';
        }

        return $todo;
    }
}
