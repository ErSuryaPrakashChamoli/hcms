<?php

namespace App\Domain\Payroll\Imports;

use App\Domain\Employment\Models\Employee;
use App\Domain\Organisation\Models\Company;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Support\Carbon;
use RuntimeException;

/** The payroll month a row pays in, for the uploads that add to one (salary arrears, pay and deductions). */
trait OpenPayMonth
{
    /**
     * The employee's company and payroll month (created when $create, as the Adjustments screen lists it); a closed month is refused.
     *
     * @return array{0: Company, 1: ?PayrollPeriod}
     */
    private function periodOf(Employee $employee, string $month, bool $create): array
    {
        [$year, $number] = array_map('intval', explode('-', $month));
        $end = Carbon::create($year, $number, 1)->endOfMonth();
        $companyId = $employee->positions()->effectiveOn($end)->orderByDesc('effective_from')->value('company_id')
            ?? $employee->positions()->effectiveOn(Carbon::create($year, $number, 1))->orderByDesc('effective_from')->value('company_id');
        $company = $companyId ? Company::query()->find($companyId) : null;
        if ($company === null) {
            throw new RuntimeException("The employee is not in any company in {$end->format('F Y')}.");
        }
        $period = $create ? PayrollPeriod::for($company, $year, $number) : PayrollPeriod::query()->where('company_id', $company->id)->where('year', $year)->where('month', $number)->first();
        if ($period?->status === 'closed') {
            throw new RuntimeException("Payroll for {$period->label()} is closed; use an open month.");
        }

        return [$company, $period];
    }

    private function finalised(int $employeeId, PayrollPeriod $period): bool
    {
        return PayrollEntry::query()->where('employee_id', $employeeId)->whereHas('run', fn ($q) => $q->where('payroll_period_id', $period->id)->whereIn('status', ['finalized', 'paid']))->exists();
    }
}
