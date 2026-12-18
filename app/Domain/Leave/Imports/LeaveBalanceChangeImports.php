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
use Illuminate\Support\Carbon;

/**
 * Leave balance changes on the leave sheet (LeaveSheetImports; owner, 2026-12-18): Date, then per leave type the days to
 * add (12) or take away (-1.5). Each filled cell is one adjustment through LeaveAdjustments::adjust, dated on the date,
 * in the leave year the date falls in; a blank date is today. A 0 or blank cell changes nothing, and a row that changes
 * nothing is skipped. A date before an opening balance "as on" a later day is refused for that leave type: the opening
 * already counts what happened before it. Two rows for one employee are two changes, as on the old upload.
 */
final class LeaveBalanceChangeImports extends LeaveSheetImports
{
    public const TYPE = 'leave_balance_changes';

    protected const DATE_ALIASES = ['as_on', 'as_on_date', 'change_date', 'adjustment_date', 'entry_date', 'effective_date', 'with_effect_from'];

    public function label(): string
    {
        return 'Leave balance upload';
    }

    protected function check(array $r, array &$context, EmployeeImportRow $row, EmployeeImport $import): array
    {
        [$employeeId, $errors] = $this->person($r, $context);
        $on = $this->on($r);
        if ($on === null) {
            $errors[] = $this->notADate();
        } elseif ($on->isAfter(today())) {
            $errors[] = 'Date cannot be after today.';
        }
        [$given, $wrong] = $this->cells($r);
        $errors = [...$errors, ...$wrong];
        $changes = array_filter($given, fn (array $cell) => $cell[1] != 0.0);

        if ($errors === [] && $changes !== []) {
            $openings = LeaveLedgerEntry::query()->where('employee_id', $employeeId)->where('type', 'opening')
                ->where('period_year', app(LeaveYear::class)->periodFor($on))->whereDate('entry_date', '>', $on->toDateString())
                ->whereIn('leave_type_id', array_map(fn (array $cell) => $cell[0]->id, $changes))->pluck('entry_date', 'leave_type_id');
            foreach ($changes as [$type]) {
                if (isset($openings[$type->id])) {
                    $errors[] = "{$type->name}: the opening balance as on ".Carbon::parse($openings[$type->id])->format('j M Y').' already counts this date.';
                }
            }
        }
        if ($errors !== []) {
            return ['action' => 'error', 'errors' => $errors, 'employee_id' => $employeeId];
        }
        if ($changes === []) {
            return ['action' => 'skip', 'match' => ['reason' => 'No change given.'], 'employee_id' => $employeeId];
        }

        return ['action' => 'update', 'employee_id' => $employeeId];
    }

    protected function apply(array $r, EmployeeImportRow $row, EmployeeImport $import, User $user): string
    {
        $employee = Employee::query()->findOrFail($row->employee_id);
        $on = $this->on($r) ?? throw new \RuntimeException('Date is not a date.');
        $period = app(LeaveYear::class)->periodFor($on);
        $note = $r['note'] ?? $this->label()." #{$import->getKey()}";
        $done = [];
        /** @var LeaveType $type */
        foreach ($this->cells($r)[0] as [$type, $days]) {
            if ($days != 0.0) {
                app(LeaveAdjustments::class)->adjust($employee, $type, $days, $note, $period, entryDate: $on->toDateString());
                $done[] = $type->name.' '.($days > 0 ? '+' : '-').self::number(abs($days));
            }
        }

        return $on->format('j M Y').': '.implode(', ', $done);
    }

    /** The row's date; today when blank. */
    private function on(array $r): ?Carbon
    {
        return isset($r['date']) ? $this->day($r['date']) : today();
    }

    public function format(): array
    {
        return $this->sheetFormat(
            ['The day the change counts from; it picks the leave year. Blank: today.', today()->format('d-m-Y')],
            '%s to add, or to take away with a minus (-1.5). Blank: no change.', '2', 'Why the balance changes.',
            ['One row per employee, a column per leave type.', 'Every row adds to what is on file: upload a file once.'],
        );
    }

    protected function examples(): array
    {
        return $this->sheetExamples(today()->format('d-m-Y'), [['2', '-1'], ['', '0.5']], ['Correction', 'Missed credit']);
    }
}
