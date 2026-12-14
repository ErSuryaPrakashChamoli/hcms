<?php

namespace App\Domain\Career\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Career\Models\RoleRequirementVersion;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\OrganisationNode;
use App\Domain\Organisation\Services\OrganisationTree;
use App\Domain\People\Models\Skill;
use App\Domain\Performance\Services\PerformanceRelationships;
use App\Domain\Skills\Models\EmployeeSkill;
use App\Domain\Skills\Models\SkillScaleVersion;
use App\Domain\Skills\Services\SkillProfiles;
use App\Support\Csv\SpreadsheetCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * Skill matrix (capability matrix row J, replacing the flat team gap list): people × skills with the level each person's
 * role requires (the role requirements in force: the nearest unit-specific version, else the role-wide one) against their
 * best-evidenced level (SkillProfiles precedence: verified, manager, imported, system, self). Facts only; levels on a
 * different scale are flagged, never compared.
 *
 * Who sees whom (enforced here, not on the screen):
 * - skills.view: employees inside the viewer's organisation scope (AccessScopes, the performance data-access module);
 * - otherwise skills.assess: only the employees the viewer manages (configured relationship types).
 * Export needs skills.export as well and is audited (EXPORT, counts and filters only). Constant queries per build.
 */
final class SkillMatrix
{
    public const MAX_PEOPLE = 300;

    public const STATES = ['met' => 'Meets', 'minor' => 'Gap of one level', 'major' => 'Gap of two levels or more', 'missing' => 'No level recorded', 'not_comparable' => 'Different scale', 'not_required' => 'Not required', 'none' => '—'];

    /** A unit-specific requirement on the nearest unit wins. */
    private const UNIT_ORDER = ['team_id', 'department_id', 'division_id', 'business_unit_id', 'location_id', 'company_id'];

    public function __construct(
        private readonly PerformanceRelationships $relationships,
        private readonly AccessScopes $scopes,
        private readonly OrganisationTree $tree,
        private readonly AuditRecorder $audit,
    ) {}

    /** 'organisation' (skills.view, within the access scope), 'team' (skills.assess, the employees one manages) or null. */
    public function scopeFor(User $viewer): ?string
    {
        if ($viewer->hasPermission('skills.view')) {
            return 'organisation';
        }
        if ($viewer->hasPermission('skills.assess') && $this->relationships->reportIds($this->relationships->forUser($viewer))->isNotEmpty()) {
            return 'team';
        }

        return null;
    }

    /**
     * @param  array{organisation_node_id?: int|string|null, designation_id?: int|string|null, skill_ids?: list<int|string>, gaps_only?: bool}  $filters
     * @return array{scope: string, skills: list<array{id: int, name: string, required_for: int, met: int, gaps: int}>, rows: list<array<string, mixed>>, truncated: bool}
     */
    public function build(User $viewer, array $filters = []): array
    {
        $scope = $this->scopeFor($viewer) ?? throw new RuntimeException('The skill matrix needs '.PermissionName::phrase('skills.view').' or people you manage.');
        $filters = $this->filters($filters);
        [$people, $truncated] = $this->people($viewer, $scope, $filters);
        $ids = $people->pluck('id')->map(fn ($id) => (int) $id)->all();

        $positions = $ids === [] ? collect() : EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->whereIn('employee_id', $ids)->effectiveOn()
            ->orderByDesc('effective_from')->orderByDesc('id')->get()->unique('employee_id')->keyBy('employee_id');
        $requirements = $this->requirements($positions);
        $designations = Designation::query()->whereKey($positions->pluck('designation_id')->filter()->unique()->values()->all())->pluck('name', 'id');

        $skillIds = $filters['skill_ids'] !== [] ? $filters['skill_ids']
            : $requirements->flatMap(fn (?RoleRequirementVersion $r) => collect($r?->skills ?? [])->pluck('skill_id'))->map(fn ($id) => (int) $id)->unique()->values()->all();
        $skills = $skillIds === [] ? collect() : Skill::query()->whereKey($skillIds)->orderBy('name')->get(['id', 'name']);
        $held = $this->bestLevels($ids, $skills->pluck('id')->map(fn ($id) => (int) $id)->all());
        $versionIds = $requirements->flatMap(fn (?RoleRequirementVersion $r) => collect($r?->skills ?? [])->pluck('skill_scale_version_id'))
            ->merge($held->flatten(1)->pluck('version_id'))->filter()->unique()->values()->all();
        $scaleVersions = $versionIds === [] ? collect() : SkillScaleVersion::query()->whereKey($versionIds)->get()->keyBy('id');

        $rows = [];
        foreach ($people as $employee) {
            $requirement = $requirements->get($employee->id);
            $required = collect($requirement?->skills ?? [])->keyBy(fn ($s) => (int) $s['skill_id']);
            $cells = [];
            foreach ($skills as $skill) {
                $cells[(int) $skill->id] = $this->cell($required->get((int) $skill->id), $held->get($employee->id)?->get((int) $skill->id), $scaleVersions);
            }
            $gaps = collect($cells)->filter(fn (array $c) => in_array($c['state'], ['minor', 'major', 'missing'], true))->count();
            if ($filters['gaps_only'] && $gaps === 0) {
                continue;
            }
            $designationId = $positions->get($employee->id)?->designation_id;
            $rows[] = [
                'employee_id' => (int) $employee->id, 'code' => $employee->employee_code, 'name' => $employee->person?->full_name,
                'designation' => $designationId ? ($designations[$designationId] ?? null) : null,
                'requirements_version' => $requirement?->version, 'cells' => $cells, 'gaps' => $gaps,
            ];
        }

        return [
            'scope' => $scope,
            'skills' => $skills->map(fn (Skill $s) => [
                'id' => (int) $s->id, 'name' => (string) $s->name,
                'required_for' => collect($rows)->filter(fn ($r) => $r['cells'][(int) $s->id]['required'] !== null)->count(),
                'met' => collect($rows)->filter(fn ($r) => $r['cells'][(int) $s->id]['state'] === 'met')->count(),
                'gaps' => collect($rows)->filter(fn ($r) => in_array($r['cells'][(int) $s->id]['state'], ['minor', 'major', 'missing'], true))->count(),
            ])->values()->all(),
            'rows' => $rows,
            'truncated' => $truncated,
        ];
    }

    /** The matrix as CSV (what the viewer may see, with the filters), audited as an EXPORT. */
    public function export(User $viewer, array $filters = []): string
    {
        if (! $viewer->hasPermission('skills.export')) {
            throw new RuntimeException('Exporting the skill matrix needs '.PermissionName::phrase('skills.export').'.');
        }
        $matrix = $this->build($viewer, $filters);

        $out = fopen('php://temp', 'w+');
        $header = ['Employee code', 'Name', 'Role'];
        foreach ($matrix['skills'] as $skill) {
            array_push($header, "{$skill['name']}: required", "{$skill['name']}: current", "{$skill['name']}: gap");
        }
        $header[] = 'Skills with a gap';
        fputcsv($out, array_map(fn ($v) => SpreadsheetCell::guard((string) $v), $header));
        foreach ($matrix['rows'] as $row) {
            $line = [$row['code'], $row['name'], $row['designation']];
            foreach ($matrix['skills'] as $skill) {
                $cell = $row['cells'][$skill['id']];
                array_push($line, $cell['required_label'] ?? $cell['required'], $cell['label'] ?? $cell['current'], $cell['state'] === 'not_comparable' ? 'Different scale' : $cell['gap']);
            }
            $line[] = $row['gaps'];
            fputcsv($out, array_map(fn ($v) => is_string($v) ? SpreadsheetCell::guard($v) : $v, $line));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        $this->audit->record(AuditAction::Export, 'skills', null, [], null, actor: $viewer, entityLabel: 'Skill matrix', metadata: [
            'export' => 'skill_matrix', 'scope' => $matrix['scope'], 'rows' => count($matrix['rows']), 'skills' => count($matrix['skills']),
            'filters' => array_keys(array_filter($this->filters($filters), fn ($v) => filled($v) && $v !== false)),
        ]);

        return $csv;
    }

    /**
     * @param  array<string, mixed>|null  $required  the requirement row of the role, if it requires the skill
     * @param  array{level: ?float, version_id: ?int, basis: string, verified: bool}|null  $have
     * @return array{required: ?float, required_label: ?string, mandatory: bool, current: ?float, label: ?string, basis: ?string, verified: bool, gap: ?float, state: string}
     */
    private function cell(?array $required, ?array $have, Collection $versions): array
    {
        $requiredVersion = $required === null ? null : $versions->get((int) $required['skill_scale_version_id']);
        $heldVersion = $have === null ? null : $versions->get((int) $have['version_id']);
        $current = $have['level'] ?? null;
        $level = $required === null ? null : (float) $required['level'];
        $comparable = $required === null || $heldVersion === null || $current === null
            || ($requiredVersion !== null && (int) $heldVersion->skill_scale_id === (int) $requiredVersion->skill_scale_id);
        $gap = $level !== null && $comparable ? max(0.0, $level - (float) ($current ?? 0)) : null;
        $state = match (true) {
            $level === null => $current === null ? 'none' : 'not_required',
            ! $comparable => 'not_comparable',
            $current === null => 'missing',
            $gap <= 0.0 => 'met',
            $gap <= 1.0 => 'minor',
            default => 'major',
        };

        return [
            'required' => $level, 'required_label' => $level === null ? null : $requiredVersion?->labelFor($level), 'mandatory' => (bool) ($required['required'] ?? true),
            'current' => $current, 'label' => $current === null ? null : $heldVersion?->labelFor($current), 'basis' => $have['basis'] ?? null, 'verified' => (bool) ($have['verified'] ?? false),
            'gap' => $gap, 'state' => $state,
        ];
    }

    /**
     * @return array{0: Collection<int, Employee>, 1: bool}
     */
    private function people(User $viewer, string $scope, array $filters): array
    {
        $query = Employee::query()->withoutGlobalScope(AccessScope::class)->employed()->with('person');
        if ($scope === 'organisation') {
            $this->scopes->constrainEmployees($query, $viewer, $this->scopes->moduleFor(EmployeeSkill::class));
        } else {
            $query->whereIn('employees.id', $this->relationships->reportIds($this->relationships->forUser($viewer))->all() ?: [0]);
        }
        if ($filters['organisation_node_id'] !== null || $filters['designation_id'] !== null) {
            $positions = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->effectiveOn()->select('employee_positions.employee_id');
            if ($filters['designation_id'] !== null) {
                $positions->where('employee_positions.designation_id', $filters['designation_id']);
            }
            if ($filters['organisation_node_id'] !== null) {
                $this->whereInUnit($positions, $filters['organisation_node_id']);
            }
            $query->whereIn('employees.id', $positions);
        }
        $people = $query->orderBy('employees.employee_code')->limit(self::MAX_PEOPLE + 1)->get();

        return [$people->take(self::MAX_PEOPLE)->values(), $people->count() > self::MAX_PEOPLE];
    }

    /** The unit's own dimension on the position (a department also takes its sub-departments, one level down). */
    private function whereInUnit(Builder $positions, int $nodeId): void
    {
        $node = OrganisationNode::query()->find($nodeId);
        try {
            $column = $node === null ? null : $this->tree->typeKeyForClass((string) $node->nodeable_type).'_id';
        } catch (Throwable) {
            $column = null;
        }
        if ($column === null || ! array_key_exists($column, EmployeePosition::DIMENSIONS)) {
            $positions->whereRaw('1 = 0');

            return;
        }
        $ids = [(int) $node->nodeable_id];
        if ($column === 'department_id') {
            $ids = [...$ids, ...Department::query()->withoutGlobalScope(AccessScope::class)->where('parent_department_id', $node->nodeable_id)->pluck('id')->map(fn ($id) => (int) $id)->all()];
        }
        $positions->whereIn("employee_positions.{$column}", $ids);
    }

    /**
     * The requirements in force today for each employee's current role: the version for the nearest unit of their
     * position, else the role-wide one. One query for the versions, one for their units.
     *
     * @param  Collection<int, EmployeePosition>  $positions  keyed by employee id
     * @return Collection<int, RoleRequirementVersion|null>
     */
    private function requirements(Collection $positions): Collection
    {
        $designationIds = $positions->pluck('designation_id')->filter()->unique()->values()->all();
        if ($designationIds === []) {
            return collect();
        }
        $today = now()->toDateString();
        $versions = RoleRequirementVersion::query()->whereIn('designation_id', $designationIds)->whereDate('effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->orderByDesc('version')->get();
        $units = OrganisationNode::query()->whereKey($versions->pluck('organisation_node_id')->filter()->unique()->values()->all())->get()
            ->mapWithKeys(function (OrganisationNode $node) {
                try {
                    return [$node->id => [$this->tree->typeKeyForClass((string) $node->nodeable_type).'_id', (int) $node->nodeable_id]];
                } catch (Throwable) {
                    return [];
                }
            });

        return $positions->map(function (EmployeePosition $position) use ($versions, $units) {
            $forRole = $versions->where('designation_id', $position->designation_id);
            $specific = $forRole->filter(fn (RoleRequirementVersion $v) => $v->scope_key !== '' && ($unit = $units->get((int) $v->organisation_node_id)) !== null
                && in_array($unit[0], self::UNIT_ORDER, true) && (int) $position->getAttribute($unit[0]) === $unit[1])
                ->sortBy(fn (RoleRequirementVersion $v) => array_search($units->get((int) $v->organisation_node_id)[0], self::UNIT_ORDER, true))->first();

            return $specific ?? $forRole->firstWhere('scope_key', '');
        });
    }

    /**
     * Best-evidenced level per employee and skill, by the SkillProfiles precedence, in one query.
     *
     * @param  list<int>  $employeeIds
     * @param  list<int>  $skillIds
     * @return Collection<int, Collection<int, array{level: ?float, version_id: int, basis: string, verified: bool}>>
     */
    private function bestLevels(array $employeeIds, array $skillIds): Collection
    {
        if ($employeeIds === [] || $skillIds === []) {
            return collect();
        }

        return EmployeeSkill::query()->withoutGlobalScope(AccessScope::class)->whereIn('employee_id', $employeeIds)->whereIn('skill_id', $skillIds)
            ->where('status', 'current')->orderByDesc('id')
            ->get(['id', 'employee_id', 'skill_id', 'skill_scale_version_id', 'current_level', 'source', 'is_verified'])
            ->groupBy('employee_id')->map(fn (Collection $rows) => $rows->groupBy('skill_id')->map(function (Collection $entries) {
                $byClass = $entries->groupBy(fn (EmployeeSkill $s) => SkillProfiles::classOf($s));
                $best = collect(SkillProfiles::PRECEDENCE)->map(fn ($class) => $byClass->get($class)?->first())->filter()->first();

                return $best === null ? null : [
                    'level' => (float) $best->current_level, 'version_id' => (int) $best->skill_scale_version_id,
                    'basis' => SkillProfiles::classOf($best), 'verified' => (bool) $best->is_verified,
                ];
            })->filter());
    }

    /** @return array{organisation_node_id: ?int, designation_id: ?int, skill_ids: list<int>, gaps_only: bool} */
    private function filters(array $filters): array
    {
        return [
            'organisation_node_id' => filled($filters['organisation_node_id'] ?? null) ? (int) $filters['organisation_node_id'] : null,
            'designation_id' => filled($filters['designation_id'] ?? null) ? (int) $filters['designation_id'] : null,
            'skill_ids' => array_values(array_unique(array_map('intval', array_filter((array) ($filters['skill_ids'] ?? []))))),
            'gaps_only' => (bool) ($filters['gaps_only'] ?? false),
        ];
    }
}
