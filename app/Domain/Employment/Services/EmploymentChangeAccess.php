<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use Illuminate\Support\Collection;

/**
 * HCM programme (capability row B): who may ask for a promotion, a transfer or a manager change for an employee, and who
 * decides one. Asked by the screens and checked again by EmploymentChanges and TransferRequests, so hiding a button is
 * never the boundary.
 *
 * - HR: employee.position and the employee within the user's organisation scope.
 * - Line manager: employee.team_changes, and the user's own employee record is the employee's primary line manager today
 *   (direct reports only; a functional, dotted or mentor line does not count). The organisation scope does not widen it.
 * - Nobody asks for, or decides, a change of their own record. A decider holds employee.position, reaches the employee
 *   (and the new manager) in scope, and is neither the requester nor the employee.
 */
final class EmploymentChangeAccess
{
    public const HR_PERMISSION = 'employee.position';

    public const TEAM_PERMISSION = 'employee.team_changes';

    public function __construct(private readonly AccessScopes $scopes) {}

    /** 'hr', 'manager' or null: how this user may ask for a change for this employee. */
    public function initiator(User $user, Employee $employee): ?string
    {
        if (! $user->isActive() || ($employee->user_id !== null && (int) $employee->user_id === (int) $user->id)) {
            return null;
        }
        if ($user->hasPermission(self::HR_PERMISSION) && $this->scopes->allows($user, $employee)) {
            return 'hr';
        }
        if ($user->hasPermission(self::TEAM_PERMISSION) && $this->leads($user, (int) $employee->getKey())) {
            return 'manager';
        }

        return null;
    }

    /** Whether the user's own employee record is the employee's primary line manager today. */
    public function leads(User $user, int $employeeId): bool
    {
        $me = $this->ownEmployeeId($user);

        return $me !== null && ReportingRelationship::query()->withoutGlobalScope(AccessScope::class)
            ->where('employee_id', $employeeId)->where('manager_id', $me)->where('is_primary', true)->effectiveOn(today())->exists();
    }

    /** Whether this user may decide a change asked for by $requestedBy for this employee (and new manager). */
    public function mayDecide(User $user, Employee $employee, ?int $requestedBy, ?Employee $newManager = null): bool
    {
        if (! $user->isActive() || ! $user->hasPermission(self::HR_PERMISSION)) {
            return false;
        }
        if (($requestedBy !== null && $requestedBy === (int) $user->id) || ($employee->user_id !== null && (int) $employee->user_id === (int) $user->id)) {
            return false;
        }

        return $this->scopes->allows($user, $employee) && ($newManager === null || $this->scopes->allows($user, $newManager));
    }

    /**
     * Who is told that a request waits in the Approval Center: the active people who may decide it (at most 50).
     *
     * @return Collection<int, User>
     */
    public function deciders(Employee $employee, ?int $requestedBy, ?Employee $newManager = null): Collection
    {
        return User::forCurrentTenant()->get()
            ->filter(fn (User $u) => $this->mayDecide($u, $employee, $requestedBy, $newManager))
            ->take(50)->values();
    }

    private function ownEmployeeId(User $user): ?int
    {
        $id = Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $user->getKey())->value('id');

        return $id !== null ? (int) $id : null;
    }
}
