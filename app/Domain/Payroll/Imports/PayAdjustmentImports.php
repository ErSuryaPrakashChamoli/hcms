<?php

namespace App\Domain\Payroll\Imports;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImportRow;
use App\Domain\Employment\Imports\RowImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\RunAdjustments;
use App\Support\Csv\SpreadsheetCell;
use App\Support\Imports\ReferenceGuide;
use App\Support\Money\IndianNumber;
use RuntimeException;

/**
 * Owner, 2026-12-29: one-off pay, deductions, reimbursements, arrears, recoveries and loss-of-pay days of a payroll month in
 * one file, one item per row, recorded through RunAdjustments::record like the "Add pay or deduction" button of the run:
 * refused while the month's run is approved or closed, a calculated run goes back to draft, and pending until somebody else
 * approves when the organisation requires it. sheet() is the month's own file, everybody in the run already listed; rows
 * whose amount is left blank are skipped. The same item already on file for the month is skipped too.
 */
final class PayAdjustmentImports extends RowImports
{
    use OpenPayMonth, PayrollImportCells;

    public const TYPE = 'pay_adjustments';

    /** What the Type column takes => the adjustment type. */
    private const TYPES = [
        'pay' => 'earning', 'earning' => 'earning', 'addition' => 'earning', 'deduction' => 'deduction', 'reimbursement' => 'reimbursement',
        'arrear' => 'arrear', 'arrears' => 'arrear', 'recovery' => 'recovery', 'loss of pay' => 'lop', 'loss of pay days' => 'lop', 'lop' => 'lop',
    ];

    public static function fields(): array
    {
        return [
            'employee_code' => ['Employee code', true], 'pay_month' => ['Pay month', true], 'type' => ['Type', false], 'amount' => ['Amount (days for loss of pay)', false],
            'name' => ['Description', false], 'component' => ['Pay item', false], 'for_month' => ['For month', false], 'taxable' => ['Taxable (yes/no)', false], 'note' => ['Note', false],
        ];
    }

    public static function intents(): bool
    {
        return false; // each row adds one item
    }

    public function label(): string
    {
        return 'Pay and deductions upload';
    }

    protected function module(): string
    {
        return 'payroll';
    }

    protected function entityType(): string
    {
        return PayrollAdjustment::class;
    }

    protected function aliases(): array
    {
        return ['month' => 'pay_month', 'payroll_month' => 'pay_month', 'amount' => 'amount', 'days' => 'amount', 'kind' => 'type', 'pay_component' => 'component', 'reference_month' => 'for_month', 'arrear_month' => 'for_month', 'remarks' => 'note'];
    }

    protected function references(): array
    {
        return ['component' => 'salary_component'];
    }

    protected function check(array $r, array &$context, EmployeeImportRow $row, EmployeeImport $import): array
    {
        [$employeeId, $errors] = $this->employeeOf($r, $context);
        if (trim((string) ($r['amount'] ?? '')) === '') {
            return $errors === [] ? ['action' => 'skip', 'employee_id' => $employeeId, 'match' => ['reason' => 'No amount given.']] : ['action' => 'error', 'errors' => $errors];
        }
        $type = self::type($r['type'] ?? null);
        if ($type === null) {
            $errors[] = 'Type must be Pay, Deduction, Reimbursement, Arrear, Recovery or Loss of pay.';
        }
        $amount = $this->money($r['amount']);
        if ($amount === null || $amount <= 0) {
            $errors[] = 'Amount must be a number above zero.';
        }
        $month = $this->month($r['pay_month'] ?? null);
        if ($month === null) {
            $errors[] = 'Pay month must look like 2026-10.';
        }
        $for = isset($r['for_month']) ? $this->month($r['for_month']) : null;
        if (isset($r['for_month']) && ($for === null || ($month !== null && $for >= $month))) {
            $errors[] = 'For month must be an earlier month, like 2026-09.';
        } elseif ($for !== null && ! in_array($type, ['arrear', 'recovery'], true)) {
            $errors[] = 'For month is only for an arrear or a recovery.';
        }
        $component = $type !== null && isset($r['component']) ? $this->component($type, $r['component']) : null;
        if (isset($r['component']) && $type === 'lop') {
            $errors[] = 'Loss of pay takes no pay item.';
        } elseif (isset($r['component']) && $type !== null && $component === null) {
            $errors[] = "Pay item '{$r['component']}' cannot be used for this type.";
        }
        if (! isset($r['component']) && ! isset($r['name']) && $type !== 'lop') {
            $errors[] = 'Give a description or a pay item.';
        }
        if (isset($r['taxable']) && $this->yesNo($r['taxable']) === null) {
            $errors[] = 'Taxable must be yes or no.';
        } elseif (isset($r['taxable']) && $component !== null) {
            $errors[] = 'Taxable is set by the pay item; leave it blank when a pay item is given.';
        }
        if ($errors !== []) {
            return ['action' => 'error', 'errors' => $errors, 'employee_id' => $employeeId];
        }

        $employee = Employee::query()->findOrFail($employeeId);
        $uploader = $this->uploader($import);
        if ($uploader === null || ! app(AccessScopes::class)->allows($uploader, $employee)) {
            return ['action' => 'error', 'errors' => ['The employee is outside your organisation scope.'], 'employee_id' => $employeeId];
        }
        try {
            [, $period] = $this->periodOf($employee, $month, false);
        } catch (RuntimeException $e) {
            return ['action' => 'error', 'errors' => [$e->getMessage()], 'employee_id' => $employeeId];
        }
        if ($period !== null) {
            if ($period->runs()->where('status', 'approved')->exists()) {
                return ['action' => 'error', 'errors' => ["Payroll for {$period->label()} is approved. Reopen it first."], 'employee_id' => $employeeId];
            }
            if ($type === 'lop' && $amount > $period->daysInPeriod()) {
                return ['action' => 'error', 'errors' => ["{$period->label()} has {$period->daysInPeriod()} days."], 'employee_id' => $employeeId];
            }
            $onFile = PayrollAdjustment::query()->where('employee_id', $employeeId)->where('payroll_period_id', $period->id)->where('type', $type)
                ->where('salary_component_id', $component?->id)->where('amount', $amount)->where('name', self::name($r, $type, $component))->exists();
            if ($onFile) {
                return ['action' => 'skip', 'employee_id' => $employeeId, 'match' => ['reason' => 'Already recorded for '.$period->label().'.']];
            }
        }
        $duplicate = $this->seenBefore(implode('|', [$employeeId, $month, $type, $component?->id, mb_strtolower(self::name($r, $type, $component)), $amount]), $context, $row->row_number, 'item');

        return $duplicate !== null ? ['action' => 'error', 'errors' => [$duplicate], 'employee_id' => $employeeId] : ['action' => 'create', 'employee_id' => $employeeId];
    }

    protected function apply(array $r, EmployeeImportRow $row, EmployeeImport $import, User $user): string
    {
        $employee = Employee::query()->findOrFail($row->employee_id);
        [$company, $period] = $this->periodOf($employee, (string) $this->month($r['pay_month']), true);
        $type = (string) self::type($r['type'] ?? null);
        $component = isset($r['component']) ? $this->component($type, $r['component']) : null;
        $reference = null;
        if (isset($r['for_month'])) {
            [$year, $number] = array_map('intval', explode('-', (string) $this->month($r['for_month'])));
            $reference = PayrollPeriod::query()->where('company_id', $company->id)->where('year', $year)->where('month', $number)->value('id');
        }
        $adjustment = app(RunAdjustments::class)->record($employee, $period, [
            'type' => $type, 'amount' => (float) $this->money($r['amount']), 'name' => self::name($r, $type, $component), 'salary_component_id' => $component?->id,
            'taxable' => $this->yesNo($r['taxable'] ?? null), 'reference_period_id' => $reference, 'source_type' => 'employee_import', 'source_id' => (int) $import->getKey(),
            // Kept in words as well: HumIQ may not have the earlier month.
            'note' => trim(($r['note'] ?? '').(isset($r['for_month']) ? ' For '.$this->month($r['for_month']).'.' : '')),
        ], $user);

        return "{$adjustment->name}: ".IndianNumber::format((float) $adjustment->amount, 2)." for {$period->label()} ({$adjustment->status})";
    }

    /** The month's own file: everybody in the run, ready to fill in. */
    public function sheet(PayrollRun $run): string
    {
        $run->loadMissing('period');
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Employee code', 'Employee', ...array_slice(array_column(self::fields(), 0), 1)]);
        foreach (app(PayrollRuns::class)->population($run) as $employee) {
            fputcsv($out, [SpreadsheetCell::guard((string) $employee->employee_code), SpreadsheetCell::guard((string) $employee->person?->full_name), $run->period->key(), ...array_fill(0, count(self::fields()) - 2, '')]);
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    public function format(): array
    {
        [$code] = $this->sampleCodes(1);

        return [
            'columns' => [
                ['Employee code', 'Yes', "The employee's code.", $code],
                ['Pay month', 'Yes', 'The open payroll month, YYYY-MM.', now()->format('Y-m')],
                ['Type', 'No', 'Pay, Deduction, Reimbursement, Arrear, Recovery or Loss of pay. Needed when there is an amount.', 'Deduction'],
                ['Amount (days for loss of pay)', 'No', 'A row with no amount is skipped.', '2500'],
                ['Description', 'No', 'Shown on the payslip; blank = the pay item\'s name.', 'Laptop damage'],
                ['Pay item', 'No', ReferenceGuide::name('pay item', 'Payroll → Pay components', 'Its tax, PF and ESI treatment applies.'), ''],
                ['For month', 'No', 'The earlier month of an arrear or a recovery, YYYY-MM.', ''],
                ['Taxable (yes/no)', 'No', 'Only for pay and arrears without a pay item: blank = yes.', ''],
                ['Note', 'No', 'Kept on the record.', ''],
            ],
            'codes' => SalaryComponent::query()->where('is_statutory', false)->where('status', 'active')->orderBy('sort_order')->pluck('name', 'code')->all(),
            'codes_title' => 'Pay items',
            'notes' => ['Recalculate the run to include them.', ReferenceGuide::NOTE],
        ];
    }

    protected function examples(): array
    {
        [$first, $second] = $this->sampleCodes(2);
        $month = now()->format('Y-m');

        return [
            [$first, $month, 'Pay', '5000', 'Festival bonus', '', '', 'yes', ''],
            [$second, $month, 'Deduction', '2500', 'Laptop damage', '', '', '', ''],
        ];
    }

    private static function type(?string $value): ?string
    {
        return self::TYPES[mb_strtolower(trim((string) $value))] ?? (array_flip(array_map(mb_strtolower(...), PayrollAdjustment::TYPES))[mb_strtolower(trim((string) $value))] ?? null);
    }

    private static function name(array $r, string $type, ?SalaryComponent $component): string
    {
        return mb_substr(trim((string) ($r['name'] ?? '')) ?: ($type === 'lop' ? 'Loss of pay' : (string) $component?->name), 0, 255);
    }

    private function component(string $type, ?string $code): ?SalaryComponent
    {
        return $type === 'lop' ? null : RunAdjustments::components($type)->where('code', strtoupper(trim((string) $code)))->first();
    }
}
