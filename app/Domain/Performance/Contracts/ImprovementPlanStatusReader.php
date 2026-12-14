<?php

namespace App\Domain\Performance\Contracts;

/**
 * Read contract for other domains (Career: internal openings' "not on an improvement plan" rule): which employees have an
 * improvement plan in progress today. A yes / no fact only: never the plan, its reasons, objectives or outcome.
 */
interface ImprovementPlanStatusReader
{
    /**
     * @param  list<int>  $employeeIds
     * @return list<int> the ids among them with a plan active, extended or waiting for its outcome
     */
    public function onPlan(array $employeeIds): array;
}
