<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use Carbon\CarbonInterface;

/**
 * "Correct joining date": the payroll months whose pay depends on the days between the two dates, by where each stands.
 * Read only; closed payroll is never changed.
 */
final class JoiningDateMonths
{
    /**
     * @return array{paid: list<string>, without: list<string>, open: list<string>} month labels, oldest first: closed with
     *                                                                              the employee in it, closed without them, and started but not closed
     */
    public function between(Employee $employee, CarbonInterface $first, CarbonInterface $last): array
    {
        $companies = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->pluck('company_id')->filter()->unique()->all();
        $periods = PayrollPeriod::query()->whereIn('company_id', $companies)->whereDate('end_date', '>=', $first->toDateString())->whereDate('start_date', '<=', $last->toDateString())
            ->orderBy('start_date')->get()->keyBy('id');
        $runs = PayrollRun::query()->whereIn('payroll_period_id', $periods->keys())->get(['id', 'payroll_period_id', 'status'])
            ->sortBy(fn (PayrollRun $run) => $periods[$run->payroll_period_id]->start_date->toDateString());
        $in = PayrollEntry::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)->whereIn('payroll_run_id', $runs->modelKeys())->pluck('payroll_run_id')->all();

        $months = ['paid' => [], 'without' => [], 'open' => []];
        foreach ($runs as $run) {
            $kind = match (true) {
                ! in_array($run->status, ['finalized', 'paid'], true) => 'open',
                in_array($run->id, $in) => 'paid',
                default => 'without',
            };
            $months[$kind][] = $periods[$run->payroll_period_id]->label();
        }
        // Two companies may have run the same month: one that paid them settles it.
        $months['without'] = array_diff($months['without'], $months['paid']);

        return array_map(fn (array $labels) => array_values(array_unique($labels)), $months);
    }
}
