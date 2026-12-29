<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\SalaryComponent;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Owner, 2026-12-29: pay, deductions and loss-of-pay days added to a month while its payroll is being run, for one person,
 * several, or by upload (PayAdjustmentImports). Each is a payroll adjustment, exactly as Payroll → Adjustments records it
 * (audited; pending until somebody else approves it when payroll.adjustments.require_approval is on).
 *
 * A result that no longer matches what is recorded is never approved by mistake: adding to a calculated or validated run
 * returns it to draft, so it has to be calculated again, and an approved run has to be reopened first.
 */
final class RunAdjustments
{
    /** What can be added while a run is worked on. */
    public const TYPES = ['earning', 'deduction', 'reimbursement', 'arrear', 'recovery', 'lop'];

    /**
     * Add the same kind of item for one or more people of the run, all or none.
     *
     * @param  array{type: string, name: ?string, salary_component_id?: ?int, taxable?: ?bool, reference_period_id?: ?int, note?: ?string}  $item
     * @param  array<int, float>  $amounts  employee id => amount (days for loss of pay)
     * @return array{added: int, pending: int}
     */
    public function add(PayrollRun $run, array $item, array $amounts, User $actor): array
    {
        if ($amounts === []) {
            throw new RuntimeException('Choose at least one employee.');
        }

        return DB::transaction(function () use ($run, $item, $amounts, $actor) {
            $run->loadMissing('period');
            $people = app(PayrollRuns::class)->populationIn((int) $run->company_id, $run->period->start_date, $run->period->end_date)->whereKey(array_keys($amounts))->get()->keyBy('id');
            $result = ['added' => 0, 'pending' => 0];
            foreach ($amounts as $employeeId => $amount) {
                $employee = $people->get($employeeId) ?? throw new RuntimeException('One of the employees is not in this payroll.');
                $adjustment = $this->record($employee, $run->period, ['amount' => $amount] + $item, $actor);
                $result['added']++;
                $result['pending'] += $adjustment->status === 'pending' ? 1 : 0;
            }

            return $result;
        });
    }

    /**
     * One item for one person in an open pay month.
     *
     * @param  array{type: string, amount: float, name?: ?string, salary_component_id?: ?int, taxable?: ?bool, reference_period_id?: ?int, note?: ?string, source_type?: ?string, source_id?: ?int}  $item
     */
    public function record(Employee $employee, PayrollPeriod $period, array $item, User $actor): PayrollAdjustment
    {
        if (! $actor->hasPermission('payroll.manage')) {
            throw new RuntimeException('You cannot add pay or deductions.');
        }
        $type = (string) ($item['type'] ?? '');
        $amount = round((float) ($item['amount'] ?? 0), 2);
        $component = filled($item['salary_component_id'] ?? null) && $type !== 'lop' ? self::components($type)->whereKey((int) $item['salary_component_id'])->first() : null;
        $reference = filled($item['reference_period_id'] ?? null) && in_array($type, ['arrear', 'recovery'], true)
            ? PayrollPeriod::query()->where('company_id', $period->company_id)->whereKey((int) $item['reference_period_id'])->first() : null;
        $problem = match (true) {
            ! in_array($type, self::TYPES, true) => 'Choose what to add.',
            $amount <= 0 => $type === 'lop' ? 'Days must be more than zero.' : 'The amount must be more than zero.',
            $type === 'lop' && $amount > $period->daysInPeriod() => "{$period->label()} has {$period->daysInPeriod()} days.",
            $type !== 'lop' && filled($item['salary_component_id'] ?? null) && $component === null => 'The pay item does not fit what is being added.',
            $reference !== null && [$reference->year, $reference->month] >= [$period->year, $period->month] => 'The month it is for must be before the month it is paid in.',
            default => null,
        };
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }
        $name = trim((string) ($item['name'] ?? '')) ?: ($type === 'lop' ? 'Loss of pay' : (string) $component?->name);
        if ($name === '') {
            throw new RuntimeException('Give it a name for the payslip.');
        }

        return DB::transaction(function () use ($employee, $period, $item, $actor, $type, $amount, $component, $reference, $name) {
            $runs = PayrollRun::query()->where('payroll_period_id', $period->id)->lockForUpdate()->get();
            foreach ($runs as $run) {
                if ($run->status === 'approved') {
                    throw new RuntimeException("Payroll for {$period->label()} is approved. Reopen it first.");
                }
                if ($run->isLocked()) {
                    throw new RuntimeException("Payroll for {$period->label()} is closed. Reopen the month, or add it to an open month.");
                }
            }
            $adjustment = PayrollAdjustment::create([
                'employee_id' => $employee->id, 'payroll_period_id' => $period->id, 'salary_component_id' => $component?->id, 'type' => $type, 'name' => mb_substr($name, 0, 255), 'amount' => $amount,
                'taxable' => in_array($type, ['earning', 'arrear'], true) && ($component !== null ? (bool) $component->taxable : (bool) ($item['taxable'] ?? true)),
                'reference_period_id' => $reference?->id, 'note' => filled($item['note'] ?? null) ? mb_substr(trim((string) $item['note']), 0, 255) : null, 'created_by' => $actor->id,
                'source_type' => $item['source_type'] ?? null, 'source_id' => $item['source_id'] ?? null,
            ]);
            $runs->whereIn('status', ['calculated', 'validated'])->each(fn (PayrollRun $run) => $run->update(['status' => 'draft']));

            return $adjustment;
        });
    }

    /** The pay items an adjustment of this type may use (never a statutory one: those follow the rules or an override). */
    public static function components(string $type)
    {
        return SalaryComponent::query()->where('status', 'active')->where('is_statutory', false)
            ->where('type', match ($type) {
                'deduction', 'recovery' => 'deduction', 'reimbursement' => 'reimbursement', default => 'earning'
            })->orderBy('sort_order');
    }

    /**
     * What was recorded for the month after it was calculated, so the result on screen is out of date: adjustments added,
     * changed or approved, and people whose attendance was processed again. Nothing for a closed run or one never calculated.
     *
     * @return array{adjustments: int, attendance: int}
     */
    public function changedSince(PayrollRun $run): array
    {
        if ($run->isLocked() || $run->calculated_at === null) {
            return ['adjustments' => 0, 'attendance' => 0];
        }
        $run->loadMissing('period');

        return [
            'adjustments' => PayrollAdjustment::query()->where('payroll_period_id', $run->payroll_period_id)->where('status', 'approved')->where('updated_at', '>', $run->calculated_at)->count(),
            'attendance' => AttendanceRecord::query()->whereIn('employee_id', $run->entries()->select('employee_id'))
                ->whereDate('date', '>=', $run->period->start_date->toDateString())->whereDate('date', '<=', $run->period->end_date->toDateString())
                ->where('processed_at', '>', $run->calculated_at)->distinct()->count('employee_id'),
        ];
    }
}
