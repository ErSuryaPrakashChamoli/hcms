<?php

namespace App\Domain\Employment\Actions;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Requirements\PositionRequirements;
use App\Domain\Employment\Services\JoinerRecord;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Lifecycle\Services\Timeline;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Corrects what an upcoming joiner is hired into — position, reporting manager and the shift they were handed over for —
 * before they join. It is a plan, not history: the planned row itself is put right, under the same checks as a hire
 * (what applies to the company, the employment data requirements). After joining, Transfer / promote and Change manager apply.
 */
final class CorrectPlannedEmploymentAction
{
    public function __construct(
        private readonly JoinerRecord $record,
        private readonly AccessScopes $scopes,
        private readonly EntityApplicability $applicability,
        private readonly PositionRequirements $requirements,
        private readonly ChangeManagerAction $managers,
        private readonly Timeline $timeline,
    ) {}

    /**
     * @param  array<string, mixed>  $data  any EmployeePosition::DIMENSIONS column (blank removes it), manager_id, shift_id
     * @return list<string> what changed, by name
     */
    public function handle(Employee $employee, array $data, User $actor, string $reason): array
    {
        if (! $actor->hasPermission('employee.position')) {
            throw new InvalidArgumentException('This needs '.PermissionName::phrase('employee.position').'.');
        }
        if (! $this->scopes->allows($actor, $employee)) {
            throw new InvalidArgumentException('This employee is outside your access.');
        }
        if (! in_array($employee->lifecycle_state, JoiningReadiness::FROM, true)) {
            throw new InvalidArgumentException('They have joined: use Transfer / promote or Change manager.');
        }

        return DB::transaction(function () use ($employee, $data, $actor, $reason) {
            Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($employee->getKey())->lockForUpdate()->firstOrFail(['id']);
            $lines = $this->position($employee, array_intersect_key($data, EmployeePosition::DIMENSIONS), $reason);

            $manager = (int) ($data['manager_id'] ?? 0);
            if ($manager > 0 && $manager !== (int) $this->record->plannedManager($employee)?->id) {
                // ChangeManagerAction writes its own timeline entry.
                $this->managers->change($employee, Employee::query()->findOrFail($manager), $actor, 'line', UpcomingJoiners::expectedDate($employee) ?? today(), $reason);
                $lines['Reports to'] = null;
            }

            if (array_key_exists('shift_id', $data) && ($shift = $this->shift($employee, filled($data['shift_id']) ? (int) $data['shift_id'] : null, $reason)) !== null) {
                $lines['Shift'] = $shift;
            }

            if (($told = array_filter($lines)) !== []) {
                $this->timeline->record($employee, 'position', 'Planned employment corrected', now(),
                    implode("\n", array_map(fn (string $label, string $line) => "{$label}: {$line}", array_keys($told), $told))."\nReason: {$reason}", null, ['fields' => array_keys($told)]);
            }

            return array_keys($lines);
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string> label => "before → after"
     */
    private function position(Employee $employee, array $values, string $reason): array
    {
        $row = $values === [] ? null : $this->record->plannedPosition($employee);
        if ($values !== [] && $row === null) {
            throw new InvalidArgumentException('Their position was changed more than once here: use Transfer / promote.');
        }
        $changed = array_filter(array_map(fn ($v) => filled($v) ? (int) $v : null, $values),
            fn (?int $v, string $column) => $v !== ($row?->getAttribute($column) === null ? null : (int) $row->getAttribute($column)), ARRAY_FILTER_USE_BOTH);
        if ($row === null || $changed === []) {
            return [];
        }
        $merged = array_replace(array_intersect_key($row->getAttributes(), EmployeePosition::DIMENSIONS), $changed);
        if (empty($merged['company_id'])) {
            throw new InvalidArgumentException('A position must belong to a company.');
        }
        $this->applicability->assertUsableByCompany($merged, (int) $merged['company_id'], $row->effective_from);
        $this->requirements->enforce($merged + ['position_id' => $row->position_id], (string) ($row->change_type ?: 'hire'), $row->effective_from, $employee);

        $names = fn () => collect($changed)->map(fn ($v, string $column) => $row->{EmployeePosition::DIMENSIONS[$column][0]}()->value('name') ?? '—')->all();
        $before = $names();
        $row->withAuditReason($reason)->update($changed);
        $after = $names();

        return collect($changed)->mapWithKeys(fn ($v, string $column) => [EmployeePosition::DIMENSIONS[$column][1] => "{$before[$column]} → {$after[$column]}"])->all();
    }

    private function shift(Employee $employee, ?int $id, string $reason): ?string
    {
        $handOver = RecruitmentHandOver::forEmployee($employee);
        $before = $this->record->plannedShift($employee);
        if ($handOver === null || (int) $before?->id === (int) $id) {
            return null;
        }
        $after = $id === null ? null : Shift::query()->where('status', 'active')->find($id);
        if ($id !== null && $after === null) {
            throw new InvalidArgumentException('That shift is not in use.');
        }
        $handOver->position_ids = array_replace((array) ($handOver->position_ids ?? []), ['shift_id' => $after?->id]);
        $handOver->withAuditReason($reason)->save();

        return ($before->name ?? '—').' → '.($after->name ?? '—');
    }
}
