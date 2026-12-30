<?php

namespace App\Domain\Employment\Services;

use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Compensation\Services\StructureMatches;
use App\Domain\Compensation\Support\StructureMatch;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Lifecycle\Services\Timeline;
use App\Support\Money\IndianNumber;

/**
 * The pay agreed in the recruitment system, as a salary to assign here (owner, 2026-12-28: a salary approved in recruitment
 * has to reach the employee's salary section). One rule for the hand-over's "Draft salary", Employee 360 → Current salary
 * and the salary change wizard: the CTC, variable pay and currency as sent, and the structure recruitment chose, else the
 * one HumIQ's own rules give the person.
 *
 * The salary was approved in recruitment and its hand-over approved by a person there, so it is assigned by itself once the
 * employee has joined (assign(), CompensationChanges::assignAgreed) and nobody types or approves it again. The connection's
 * setting assign_salary turns that off; what cannot be assigned (problem()) stays for HR, whose form is filled in.
 */
final class RecruitmentOfferedPay
{
    public function __construct(private readonly StructureMatches $matches, private readonly CompensationChanges $changes, private readonly Timeline $timeline) {}

    /** The hand-over whose offered pay may become this employee's first salary, or null when there is none. */
    public function handOver(Employee $employee): ?RecruitmentHandOver
    {
        $handOver = RecruitmentHandOver::forEmployee($employee);

        return $handOver !== null && (float) $handOver->offered_ctc > 0 && in_array($handOver->status, ['pending', 'upcoming', 'joined'], true) ? $handOver : null;
    }

    /** Formally handed over (a person approved it there) on a connection that assigns salaries. */
    public function assignsItself(RecruitmentHandOver $handOver): bool
    {
        return $handOver->handed_over_at !== null && ! $handOver->returning && (bool) ($handOver->system?->setting('assign_salary', true) ?? false);
    }

    /** Why the agreed salary cannot be assigned to this employee as it is, or null when it can. */
    public function problem(RecruitmentHandOver $handOver, Employee $employee): ?string
    {
        try {
            $this->changes->checkAgreed($employee, $this->salary($handOver, $employee));

            return null;
        } catch (CompensationRuleViolation $e) {
            return $e->getMessage();
        }
    }

    /**
     * Assigns the agreed salary to somebody who joined. Null when there is nothing to assign; what stops it goes on the
     * timeline once (never the amounts).
     */
    public function assign(Employee $employee): ?CompensationChange
    {
        $handOver = $this->handOver($employee);
        if ($handOver === null || $handOver->status !== 'joined' || ! $this->assignsItself($handOver)
            || CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->where('status', '!=', 'cancelled')->exists()
            || EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->exists()) {
            return null;
        }
        try {
            return $this->changes->assignAgreed($employee, $this->salary($handOver, $employee), [
                'system' => $handOver->system?->code, 'offer' => $handOver->offer_reference, 'hand_over' => $handOver->handover_reference]);
        } catch (CompensationRuleViolation $e) {
            $title = 'Salary to assign';
            if (! EmployeeTimelineEntry::query()->where('employee_id', $employee->id)->where('title', $title)->exists()) {
                $this->timeline->record($employee, 'compensation', $title, now(), 'The salary agreed in '.($handOver->system?->name ?? 'recruitment').' could not be assigned by itself: '.$e->getMessage(), $handOver);
            }

            return null;
        }
    }

    /** @return array<string, mixed> */
    private function salary(RecruitmentHandOver $handOver, Employee $employee): array
    {
        return ['effective_from' => ($employee->joining_date ?? $handOver->expected_joining_date ?? today())->toDateString(), 'salary_structure_id' => $this->structureId($handOver),
            'ctc_annual' => $handOver->offered_ctc, 'variable_target_annual' => (float) $handOver->offered_variable_pay > 0 ? $handOver->offered_variable_pay : null,
            'reason' => $this->reason($handOver)] + (filled($handOver->offer_currency) ? ['currency' => $handOver->offer_currency] : []);
    }

    /** The structure the recruitment system chose, else the one HumIQ's own rules give this person (none when two apply equally). */
    public function structureId(RecruitmentHandOver $handOver): ?int
    {
        return match (true) {
            $handOver->employee_id === null => null,
            $handOver->salary_structure_id !== null => $handOver->salary_structure_id,
            default => $this->matches->best($handOver->employee_id, $handOver->expected_joining_date)?->structure->id,
        };
    }

    public function structureName(RecruitmentHandOver $handOver): ?string
    {
        $id = $this->structureId($handOver);

        return $id === null ? null : SalaryStructure::query()->whereKey($id)->value('name');
    }

    /** Shown with the salary as its reason. */
    public function reason(RecruitmentHandOver $handOver): string
    {
        return 'Offered pay from '.($handOver->system?->name ?? 'recruitment').' (offer '.($handOver->offer_reference ?? $handOver->application_reference).')';
    }

    /** What the form cannot show in a field: the currency, the one-time joining bonus, and a chosen structure that does not apply. */
    public function note(RecruitmentHandOver $handOver): string
    {
        $notes = $handOver->offer_currency ? ["Offered in {$handOver->offer_currency}, for one year."] : [];
        if ((float) $handOver->offered_joining_bonus > 0) {
            $notes[] = 'A joining bonus of '.IndianNumber::format((float) $handOver->offered_joining_bonus, 2).' was also offered. It is paid once and is not part of the CTC.';
        }
        if ($handOver->employee_id !== null && $handOver->salary_structure_id !== null
            && ! collect($this->matches->for($handOver->employee_id, $handOver->expected_joining_date))->contains(fn (StructureMatch $m) => $m->structure->id === $handOver->salary_structure_id)) {
            $notes[] = 'The salary structure chosen in '.($handOver->system?->name ?? 'recruitment').' does not apply to this joiner here: check their grade and company, or choose another.';
        }

        return implode(' ', $notes);
    }
}
