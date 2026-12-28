<?php

namespace App\Domain\Employment\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeCodeSeries;
use App\Domain\Employment\Models\RecruitmentHandOver;

/**
 * Owner, 2026-12-28: someone a recruitment system hands over gets an employee code only when HR marks them as joined, so
 * a joiner who never comes uses up no number of the employee code series. Until then their record carries a temporary ID
 * from the series the organisation set for their company (People Setup → Employee code series, "Temporary ID"), marked by
 * employees.code_is_temporary. LifecycleEngine takes the real code as the joiner becomes employed, so the timeline, the
 * audit trail and the employee.joined webhook of that move carry it. A code HR typed before that day is kept.
 */
final class JoinerCodes
{
    /** The temporary ID where the organisation set no temporary series: this and the number of the hand-over. */
    public const FALLBACK_PREFIX = 'TEMP-';

    public function __construct(private readonly EmployeeCodeGenerator $codes) {}

    public function temporary(RecruitmentHandOver $handOver, ?int $companyId, ?int $employmentTypeId): string
    {
        $series = $this->codes->seriesFor($companyId, $employmentTypeId, EmployeeCodeSeries::TEMPORARY);

        return $series !== null ? $this->codes->nextFromSeries($series) : self::FALLBACK_PREFIX.str_pad((string) $handOver->getKey(), 5, '0', STR_PAD_LEFT);
    }

    /** The next code of the series of their company and employment type, for a joiner who has only a temporary ID; else null. */
    public function take(Employee $employee): ?string
    {
        if (! $employee->code_is_temporary) {
            return null;
        }
        $position = $employee->positions()->first();

        return $this->codes->next($position?->company_id !== null ? (int) $position->company_id : null, $position?->employment_type_id !== null ? (int) $position->employment_type_id : null);
    }
}
