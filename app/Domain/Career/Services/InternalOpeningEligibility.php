<?php

namespace App\Domain\Career\Services;

use App\Domain\Career\Models\InternalOpening;
use App\Domain\Configuration\Services\EmployeeRuleContext;
use App\Domain\Configuration\Services\RuleEngine;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Performance\Contracts\ImprovementPlanStatusReader;

/**
 * Who may see and apply for an internal opening (capability matrix row J). Facts, never a judgement or a score:
 * - visibility: all employees, or the chosen organisation units (the unit's own dimension on the employee's current
 *   position; a department also reaches its sub-departments one level down);
 * - eligibility: in employment (not suspended), not already in the position, and the opening's own rules — minimum
 *   service (months), a grade band, not on notice (notice-period state or an open exit case), not on an improvement plan
 *   (Performance read contract) and any further conditions on the shared rule engine (EmployeeRuleContext + RuleEngine,
 *   the same fields as policy assignment).
 */
final class InternalOpeningEligibility
{
    public function __construct(
        private readonly EmployeeRuleContext $contexts,
        private readonly RuleEngine $rules,
        private readonly ImprovementPlanStatusReader $plans,
    ) {}

    /**
     * Facts about one employee, read once and reused for every opening.
     *
     * @return array{employee_id: int, employed: bool, on_notice: bool, on_plan: bool, position_ids: list<int>, context: array<string, mixed>}
     */
    public function facts(Employee $employee): array
    {
        $state = $employee->lifecycle_state;

        return [
            'employee_id' => (int) $employee->id,
            'employed' => $state instanceof LifecycleState && $state->isEmployed() && $state !== LifecycleState::Suspended,
            'on_notice' => $state === LifecycleState::NoticePeriod || ExitCase::query()->withoutGlobalScope(AccessScope::class)
                ->where('employee_id', $employee->id)->whereIn('status', ExitCase::OPEN)->exists(),
            'on_plan' => in_array((int) $employee->id, $this->plans->onPlan([(int) $employee->id]), true),
            'position_ids' => EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->effectiveOn()
                ->whereNotNull('position_id')->pluck('position_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'context' => $this->contexts->build($employee),
        ];
    }

    /** @param  array<string, mixed>|null  $facts */
    public function visibleTo(InternalOpening $opening, Employee $employee, ?array $facts = null): bool
    {
        if ($opening->visibility !== 'units') {
            return true;
        }
        $context = ($facts ?? $this->facts($employee))['context'];
        foreach ((array) $opening->visibility_rules as [$column, $id]) {
            $values = [$context[$column] ?? null];
            if ($column === 'department_id') {
                $values[] = $context['parent_department_id'] ?? null;
            }
            if (in_array((int) $id, array_map(fn ($v) => (int) $v, array_filter($values, fn ($v) => $v !== null)), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the employee may not apply; empty when they may.
     *
     * @param  array<string, mixed>|null  $facts
     * @return list<string>
     */
    public function reasons(InternalOpening $opening, Employee $employee, ?array $facts = null): array
    {
        $facts ??= $this->facts($employee);
        $rules = (array) ($opening->eligibility ?? []);
        $context = $facts['context'];
        $reasons = [];

        if (! $facts['employed']) {
            $reasons[] = 'Not in active employment';
        }
        if ($opening->position_id !== null && in_array((int) $opening->position_id, $facts['position_ids'], true)) {
            $reasons[] = 'Already in this position';
        }
        $minimum = $rules['min_tenure_months'] ?? null;
        if ($minimum !== null && $minimum !== '' && ! $this->rules->matches([['field' => 'tenure_months', 'operator' => 'gte', 'value' => (int) $minimum]], $context)) {
            $reasons[] = "Under {$minimum} months of service";
        }
        $grades = array_values(array_filter((array) ($rules['grade_ids'] ?? [])));
        if ($grades !== [] && ! $this->rules->matches([['field' => 'grade_id', 'operator' => 'in', 'value' => $grades]], $context)) {
            $reasons[] = 'Grade outside the band';
        }
        if (($rules['exclude_on_notice'] ?? true) && $facts['on_notice']) {
            $reasons[] = 'On notice';
        }
        if (($rules['exclude_on_improvement_plan'] ?? true) && $facts['on_plan']) {
            $reasons[] = 'On an improvement plan';
        }
        $conditions = array_values((array) ($rules['conditions'] ?? []));
        if ($conditions !== [] && ! $this->rules->matches($conditions, $context, (string) ($rules['match'] ?? 'all'))) {
            $reasons[] = 'Other conditions not met';
        }

        return $reasons;
    }

    public function eligible(InternalOpening $opening, Employee $employee, ?array $facts = null): bool
    {
        $facts ??= $this->facts($employee);

        return $this->visibleTo($opening, $employee, $facts) && $this->reasons($opening, $employee, $facts) === [];
    }
}
