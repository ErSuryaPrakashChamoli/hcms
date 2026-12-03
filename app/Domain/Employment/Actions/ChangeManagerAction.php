<?php

namespace App\Domain\Employment\Actions;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Lifecycle\Services\Timeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Opens a reporting line of a given type, closing the previous one of that type (blueprint §9). */
final class ChangeManagerAction
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly Timeline $timeline,
    ) {}

    /**
     * Phase 12: the standalone manager change (Employee 360, an approved HR service request, the API).
     * The actor must hold employee.position and reach both people within organisation scope. The
     * composite actions (hire, transfer, promote, rehire, pre-employee) authorize at their own level
     * and call handle() as one of their steps.
     */
    public function change(
        Employee $employee,
        Employee $manager,
        User $actor,
        string $type = 'line',
        CarbonInterface|string|null $effectiveFrom = null,
        ?string $reason = null,
    ): ReportingRelationship {
        if (! $actor->hasPermission('employee.position')) {
            throw new InvalidArgumentException(('This needs '.PermissionName::phrase('employee.position').'.'));
        }
        $scopes = app(AccessScopes::class);
        if (! $scopes->allows($actor, $employee) || ! $scopes->allows($actor, $manager)) {
            throw new InvalidArgumentException('That employee or manager is outside your organisation scope.');
        }

        return $this->handle($employee, $manager, $type, $effectiveFrom, $reason);
    }

    public function handle(
        Employee $employee,
        Employee $manager,
        string $type = 'line',
        CarbonInterface|string|null $effectiveFrom = null,
        ?string $reason = null,
    ): ReportingRelationship {
        $from = Carbon::parse($effectiveFrom ?? now())->startOfDay();
        $isPrimary = $type === 'line';

        if ($manager->is($employee)) {
            throw new InvalidArgumentException('An employee cannot report to themselves.');
        }

        if ($isPrimary && $this->reportsTo($manager, $employee, $from)) {
            throw new InvalidArgumentException("{$manager->auditLabel()} already reports to this employee; that would create a loop.");
        }

        return DB::transaction(function () use ($employee, $manager, $type, $isPrimary, $from, $reason) {
            $current = $employee->reportingRelationships()->where('type', $type)->effectiveOn($from)->first();

            if ($current?->manager_id === $manager->getKey()) {
                return $current;
            }

            $current?->withAuditReason($reason)->update(['effective_to' => $from->copy()->subDay()]);

            $relationship = new ReportingRelationship([
                'employee_id' => $employee->getKey(),
                'manager_id' => $manager->getKey(),
                'type' => $type,
                'is_primary' => $isPrimary,
                'effective_from' => $from,
                'reason' => $reason,
            ]);
            $relationship->withAuditReason($reason)->save();

            $typeLabel = config("humiq.people.reporting_types.{$type}", $type);
            $before = $current?->manager()->first()?->auditLabel();
            $after = $manager->auditLabel();

            $this->audit->record(
                action: AuditAction::ManagerChanged,
                module: 'employment',
                entity: $employee,
                changes: [['field' => $type.'_manager', 'before' => $before, 'after' => $after]],
                reason: $reason,
                effectiveDate: $from,
                metadata: ['type' => $type],
            );

            $this->timeline->record(
                $employee,
                'reporting',
                $current ? "{$typeLabel} changed" : "{$typeLabel} assigned",
                $from,
                ($before ? "{$before} → " : '').$after.($reason ? "\nReason: {$reason}" : ''),
                $relationship,
                ['type' => $type],
            );

            EmploymentEvent::dispatch('employee.manager_changed', $employee, $relationship, ['type' => $type, 'manager_id' => $manager->getKey(), 'manager_code' => $manager->employee_code, 'previous_manager_id' => $current?->manager_id, 'effective_date' => $from->toDateString(), 'reason' => $reason]);

            return $relationship;
        });
    }

    /** Walk the primary chain upwards from $start looking for $target. */
    private function reportsTo(Employee $start, Employee $target, Carbon $on): bool
    {
        $seen = [];
        $current = $start;

        while ($current !== null && ! isset($seen[$current->getKey()])) {
            $seen[$current->getKey()] = true;

            $managerId = $current->reportingRelationships()->where('is_primary', true)->effectiveOn($on)->value('manager_id');

            if ($managerId === null) {
                return false;
            }

            if ((int) $managerId === $target->getKey()) {
                return true;
            }

            $current = Employee::query()->find($managerId);
        }

        return false;
    }
}
