<?php

namespace App\Domain\Compensation\Services;

use App\Domain\Compensation\Exceptions\CompensationRuleViolation;
use App\Domain\Compensation\Models\SalaryStructureVersion;
use App\Domain\Compensation\Support\StructureMatch;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Scopes\AccessScope;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Owner, 2026-12-10: which salary structure is an employee's. Every active structure whose approved version in force on
 * the date covers the employee is a match; the most specific comes first:
 *
 *   1. a structure that names the employee (whatever their department, unit or grade);
 *   2. a structure narrowed by position dimensions (department, unit, grade, …): the more dimensions, the more specific;
 *   3. a structure for their company;
 *   4. a structure for every company.
 *
 * Within 2 a structure tied to one company comes before the same narrowing for every company. When the first two
 * matches are equally specific nothing is picked for the employee (best() is null): the person choosing names one.
 *
 * A structure is still assigned by a person (wizard, bulk assign, upload); this decides the one put first and the one
 * used when they ask for "the structure that applies". CompensationChanges keeps checking the one chosen.
 */
final class StructureMatches
{
    /** @var array<string, Collection<int, SalaryStructureVersion>> versions in force, by day */
    private array $versions = [];

    public function __construct(private readonly EntityApplicability $applicability) {}

    /**
     * Every structure that applies to the employee on $on, most specific first.
     *
     * @return list<StructureMatch>
     */
    public function for(Employee|int $employee, CarbonInterface|string|null $on = null): array
    {
        $day = Carbon::parse($on ?? today())->startOfDay();
        $employeeId = (int) ($employee instanceof Employee ? $employee->getKey() : $employee);
        $positions = fn () => EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employeeId);
        // The position held on the day, or (someone joining later) the first one they will hold.
        $held = $positions()->effectiveOn($day)->orderByDesc('effective_from')->first(array_keys(EmployeePosition::DIMENSIONS))
            ?? $positions()->where('effective_from', '>', $day->toDateString())->orderBy('effective_from')->first(array_keys(EmployeePosition::DIMENSIONS));
        $position = $held?->only(array_keys(EmployeePosition::DIMENSIONS)) ?? [];
        $company = filled($position['company_id'] ?? null) ? (int) $position['company_id'] : null;
        // Configuration applicability (a structure limited to some companies) is read from today at the earliest, as
        // CompensationChanges reads it.
        $reachOn = max($day->toDateString(), today()->toDateString());

        $matches = [];
        foreach ($this->versionsOn($day) as $version) {
            if (! $version->appliesTo($position, $employeeId)) {
                continue;
            }
            if ($company !== null && ! $this->applicability->appliesTo($version->structure, $company, $reachOn)) {
                continue;
            }
            $matches[] = StructureMatch::of($version, $employeeId);
        }
        usort($matches, fn (StructureMatch $a, StructureMatch $b) => [$b->named, $b->specificity, $a->structure->name, $a->structure->id]
            <=> [$a->named, $a->specificity, $b->structure->name, $b->structure->id]);

        return $matches;
    }

    /** The structure that applies to the employee: the most specific match, or null when none applies or two tie first. */
    public function best(Employee|int $employee, CarbonInterface|string|null $on = null): ?StructureMatch
    {
        $matches = $this->for($employee, $on);

        return $matches === [] || $this->tied($matches) !== [] ? null : $matches[0];
    }

    /**
     * best(), or why there is none: no structure applies, or two (or more) apply equally.
     *
     * @throws CompensationRuleViolation
     */
    public function choose(Employee|int $employee, CarbonInterface|string|null $on = null): StructureMatch
    {
        $matches = $this->for($employee, $on);
        if ($matches === []) {
            throw new CompensationRuleViolation('No salary structure applies to this employee on '.Carbon::parse($on ?? today())->format('j M Y').': choose one.');
        }
        if (($tied = $this->tied($matches)) !== []) {
            $names = array_map(fn (StructureMatch $m) => $m->structure->name, $tied);
            $last = array_pop($names);

            throw new CompensationRuleViolation(implode(', ', $names).' and '.$last.' apply to this employee equally ('.strtolower($tied[0]->reason).'): choose one.');
        }

        return $matches[0];
    }

    /**
     * Which of $ids another active structure names too, in a version in force on $on or approved to start after it
     * (two structures naming one employee tie for them, so neither is picked on its own).
     *
     * @param  list<int>  $ids
     * @return array<string, list<int>> other structure's name => the employees of $ids it names
     */
    public function namedElsewhere(array $ids, ?int $structureId, CarbonInterface|string|null $on = null): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $day = Carbon::parse($on ?? today())->toDateString();
        $out = [];
        SalaryStructureVersion::query()->whereIn('status', ['scheduled', 'active'])
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $day))
            ->whereNotNull('employee_ids')->when($structureId !== null, fn ($q) => $q->where('salary_structure_id', '!=', $structureId))
            ->whereHas('structure', fn ($q) => $q->where('status', 'active'))->with('structure')->orderBy('salary_structure_id')->get()
            ->each(function (SalaryStructureVersion $version) use ($ids, &$out) {
                $both = array_values(array_intersect($ids, $version->employeeIds()));
                if ($both !== []) {
                    $name = (string) $version->structure->name;
                    $out[$name] = array_values(array_unique([...($out[$name] ?? []), ...$both]));
                }
            });

        return $out;
    }

    /**
     * The matches that tie with the first (the first included), or [] when the first stands alone.
     *
     * @param  list<StructureMatch>  $matches
     * @return list<StructureMatch>
     */
    private function tied(array $matches): array
    {
        $first = $matches[0] ?? null;
        $tied = array_values(array_filter($matches, fn (StructureMatch $m) => $first !== null && $m->named === $first->named && $m->specificity === $first->specificity));

        return count($tied) > 1 ? $tied : [];
    }

    /** @return Collection<int, SalaryStructureVersion> the approved version in force on $day of each active structure */
    private function versionsOn(CarbonInterface $day): Collection
    {
        return $this->versions[$day->toDateString()] ??= SalaryStructureVersion::query()
            ->whereIn('status', SalaryStructureVersion::APPROVED)->effectiveOn($day)
            ->whereHas('structure', fn ($q) => $q->where('status', 'active'))->with('structure')
            ->orderByDesc('effective_from')->orderByDesc('version')->get()
            ->unique('salary_structure_id')->values();
    }
}
