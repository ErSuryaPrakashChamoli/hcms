<?php

namespace App\Domain\Leave\Imports;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImportRow;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAdjustments;
use App\Domain\Leave\Services\LeaveYear;

/**
 * Opening leave balances on the leave sheet (LeaveSheetImports): Balance as on, then per leave type the balance on that
 * date. A row with no balance at all is skipped.
 *
 * The date picks the leave year and is the day the balance is on (at its start): LeaveAdjustments::openingOn posts it
 * once per employee, leave type and leave year, takes back what the ledger already held for that year before the date,
 * and the accrual skips credits due before it. Adding or taking away days later is the Leave balance upload
 * (LeaveBalanceChangeImports).
 */
final class LeaveOpeningBalanceImports extends LeaveSheetImports
{
    public const TYPE = 'leave_opening_balances';

    protected const DATE = 'as_on';

    protected const DATE_LABEL = 'Balance as on';

    protected const DATE_REQUIRED = true;

    protected const DATE_ALIASES = ['as_on', 'as_on_date', 'balance_as_on_date', 'balance_date', 'date', 'opening_date', 'go_live_date', 'effective_date'];

    public function label(): string
    {
        return 'Opening leave balance upload';
    }

    protected function check(array $r, array &$context, EmployeeImportRow $row, EmployeeImport $import): array
    {
        [$employeeId, $errors] = $this->person($r, $context);
        $on = $this->day($r['as_on'] ?? null);
        if ($on === null) {
            $errors[] = filled($r['as_on'] ?? null) ? $this->notADate() : 'Balance as on is required.';
        }
        [$given, $wrong] = $this->cells($r);
        $errors = [...$errors, ...$wrong];
        foreach ($given as [$type, $days]) {
            if ($days < 0) {
                $errors[] = "{$type->name} cannot be negative: an opening balance is what is left.";
            }
        }
        if ($errors !== []) {
            return ['action' => 'error', 'errors' => $errors, 'employee_id' => $employeeId];
        }
        if ($given === []) {
            return ['action' => 'skip', 'match' => ['reason' => 'No balance given.'], 'employee_id' => $employeeId];
        }

        $year = app(LeaveYear::class)->periodFor($on);
        $onFile = LeaveLedgerEntry::query()->where('employee_id', $employeeId)->whereIn('leave_type_id', array_map(fn (array $cell) => $cell[0]->id, $given))
            ->where('accrual_key', "opening-{$year}")->pluck('leave_type_id')->all();
        $new = [];
        $kept = [];
        foreach ($given as [$type]) {
            $key = "{$employeeId}|{$type->id}|{$year}";
            if (isset($context['seen'][$key])) {
                return ['action' => 'error', 'errors' => ["{$type->name} for this employee is also in row {$context['seen'][$key]}."], 'employee_id' => $employeeId];
            }
            $context['seen'][$key] = $row->row_number;
            if (in_array($type->id, $onFile, true)) {
                $kept[] = $type->name;
            } else {
                $new[] = $type->name;
            }
        }
        $label = app(LeaveYear::class)->start($year)->month === 1 ? (string) $year : $year.'–'.substr((string) ($year + 1), 2);
        if ($new === []) {
            return ['action' => 'skip', 'match' => ['reason' => "The opening balance for {$label} is already on file."], 'employee_id' => $employeeId];
        }

        return ['action' => 'create', 'employee_id' => $employeeId,
            'match' => $kept === [] ? null : ['reason' => 'Already on file for '.$label.', kept: '.implode(', ', $kept).'.']];
    }

    protected function apply(array $r, EmployeeImportRow $row, EmployeeImport $import, User $user): string
    {
        $employee = Employee::query()->findOrFail($row->employee_id);
        $on = $this->day($r['as_on'] ?? null) ?? throw new \RuntimeException('Balance as on is not a date.');
        $note = $r['note'] ?? $this->label()." #{$import->getKey()}";
        $posted = [];
        $kept = [];
        /** @var LeaveType $type */
        foreach ($this->cells($r)[0] as [$type, $days]) {
            if (app(LeaveAdjustments::class)->openingOn($employee, $type, $days, $on, $note) === null) {
                $kept[] = $type->name;
            } else {
                $posted[] = $type->name.' '.self::number($days);
            }
        }

        return ($posted === [] ? 'Nothing posted' : 'Opening as on '.$on->format('j M Y').': '.implode(', ', $posted))
            .($kept === [] ? '' : '; already on file: '.implode(', ', $kept));
    }

    public function format(): array
    {
        return $this->sheetFormat(
            ['The date the balances are on (the go-live date). Leave credited or taken from this date on is added or taken off.', today()->startOfMonth()->format('d-m-Y')],
            '%s left. Blank: not set.', '12', 'Why the balance is set.',
            ['One row per employee, a column per leave type.', 'Posted once per leave year; a second upload skips what is on file.'],
        );
    }

    protected function examples(): array
    {
        return $this->sheetExamples(today()->startOfMonth()->format('d-m-Y'), [['12', '4', '3'], ['8.5', '0']], ['Go-live balance']);
    }
}
