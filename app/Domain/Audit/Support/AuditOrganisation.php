<?php

namespace App\Domain\Audit\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Location;
use App\Domain\People\Models\Person;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Closure (K14 / D48 revised): the organisation an audit event belongs to at the moment it is written, kept on the
 * event (org_company_id, org_department_id, org_location_id) and sealed into its hash, so "changes in this department"
 * still finds a person's changes after they moved, and never another department's.
 *
 *  - An organisation unit, or a record carrying its own company / department / location (a position version, an
 *    asset): those values.
 *  - A record of an employee (the employee, their person, any employee- or person-linked row): the employee's position
 *    on that day.
 *  - Anything else (settings, platform events): no organisation.
 */
final class AuditOrganisation
{
    private const NONE = ['company_id' => null, 'department_id' => null, 'location_id' => null];

    /** @return array{company_id: int|null, department_id: int|null, location_id: int|null} */
    public static function of(?Model $entity, ?int $tenantId): array
    {
        if ($entity === null || $tenantId === null) {
            return self::NONE;
        }
        $attributes = $entity->getAttributes();
        $int = fn (string $key) => isset($attributes[$key]) && is_numeric($attributes[$key]) ? (int) $attributes[$key] : null;

        if ($entity instanceof Company) {
            return ['company_id' => (int) $entity->getKey(), 'department_id' => null, 'location_id' => null];
        }
        if ($entity instanceof Department) {
            return ['company_id' => $int('company_id'), 'department_id' => (int) $entity->getKey(), 'location_id' => null];
        }
        if ($entity instanceof Location) {
            return ['company_id' => $int('company_id'), 'department_id' => null, 'location_id' => (int) $entity->getKey()];
        }
        if (! $entity instanceof Employee && ($int('company_id') !== null || $int('department_id') !== null || $int('location_id') !== null)) {
            return ['company_id' => $int('company_id'), 'department_id' => $int('department_id'), 'location_id' => $int('location_id')];
        }

        $employeeId = match (true) {
            $entity instanceof Employee => (int) $entity->getKey(),
            $int('employee_id') !== null => $int('employee_id'),
            $entity instanceof Person => self::employeeOfPerson((int) $entity->getKey(), $tenantId),
            $int('person_id') !== null => self::employeeOfPerson((int) $int('person_id'), $tenantId),
            default => null,
        };

        return $employeeId === null ? self::NONE : self::positionOf($employeeId, $tenantId);
    }

    /** @return array{company_id: int|null, department_id: int|null, location_id: int|null} */
    private static function positionOf(int $employeeId, int $tenantId): array
    {
        // Read at every event, never remembered: a transfer inside a bulk run must show on the events that follow it.
        return app(TenantContext::class)->bypass(function () use ($employeeId, $tenantId) {
            $position = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
                ->effectiveOn()->orderByDesc('effective_from')->orderByDesc('id')->first(['company_id', 'department_id', 'location_id']);
            if ($position === null) {
                return self::NONE;
            }
            $raw = $position->getAttributes();

            return ['company_id' => isset($raw['company_id']) ? (int) $raw['company_id'] : null, 'department_id' => isset($raw['department_id']) ? (int) $raw['department_id'] : null,
                'location_id' => isset($raw['location_id']) ? (int) $raw['location_id'] : null];
        });
    }

    private static function employeeOfPerson(int $personId, int $tenantId): ?int
    {
        $id = app(TenantContext::class)->bypass(fn () => Employee::query()->withoutGlobalScope(AccessScope::class)->where('tenant_id', $tenantId)
            ->where('person_id', $personId)->orderByDesc('id')->value('id'));

        return $id === null ? null : (int) $id;
    }
}
