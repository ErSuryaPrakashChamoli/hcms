<?php

namespace App\Domain\Performance\Services;

use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Performance\Contracts\ImprovementPlanStatusReader;
use App\Domain\Performance\Models\ImprovementPlan;

/** The ImprovementPlanStatusReader contract: one query, ids only (callers decide who may know the answer). */
final class ImprovementPlanStatus implements ImprovementPlanStatusReader
{
    /** Plans in force: approved and running, extended, or waiting for their outcome to be approved. */
    public const IN_PROGRESS = ['active', 'extended', 'pending_outcome'];

    public function onPlan(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return ImprovementPlan::query()->withoutGlobalScope(AccessScope::class)
            ->whereIn('employee_id', array_map('intval', $employeeIds))->whereIn('status', self::IN_PROGRESS)
            ->distinct()->pluck('employee_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
