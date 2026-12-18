<?php

namespace App\Domain\Leave\Imports;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeNames;
use App\Domain\Employment\Imports\RowImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A leave sheet (owner, 2026-12-18: "a column for every leave type, just the date and the balance"): one row per
 * employee with Employee code, Employee name (checked against the code), a date, a column per leave type and a Note. A
 * blank leave cell is left alone. Two uploads read it, and the upload picked is the kind, so the sheet has no Kind
 * column: the balance on a date (LeaveOpeningBalanceImports) and days added or taken away (LeaveBalanceChangeImports).
 * Leave types without a balance of their own get no column: unpaid leave, and comp-off (its credits expire one by one;
 * the Compensatory off upload brings them in).
 */
abstract class LeaveSheetImports extends RowImports
{
    /** Leave type field prefix: "leave.el" is the Earned leave column. */
    public const LEAVE = 'leave.';

    /** The date column: field, label, whether it is required, and other headings it is known by. */
    protected const DATE = 'date';

    protected const DATE_LABEL = 'Date';

    protected const DATE_REQUIRED = false;

    protected const DATE_ALIASES = [];

    /** Categories with no column. */
    private const WITHOUT_COLUMN = ['unpaid', 'comp_off'];

    /** @var array<string, LeaveType>|null the leave columns held while a file is checked or run (read once, not per row) */
    private static ?array $held = null;

    public static function fields(): array
    {
        return ['employee_code' => ['Employee code', true], 'employee_name' => ['Employee name', false], static::DATE => [static::DATE_LABEL, static::DATE_REQUIRED]]
            + array_map(fn (LeaveType $type) => [self::heading($type), false], self::leaveColumns())
            + ['note' => ['Note', false]];
    }

    /**
     * The leave types that take a balance, by field, in the order leave is listed elsewhere (sort order, then name).
     *
     * @return array<string, LeaveType>
     */
    public static function leaveColumns(): array
    {
        return self::$held ?? LeaveType::query()->where('status', 'active')->whereNotIn('category', self::WITHOUT_COLUMN)
            ->orderBy('sort_order')->orderBy('name')->get()
            ->mapWithKeys(fn (LeaveType $type) => [self::LEAVE.mb_strtolower((string) $type->code) => $type])->all();
    }

    /** A leave type's column heading: its name, "(hours)" after an hourly one. */
    public static function heading(LeaveType $type): string
    {
        return $type->name.($type->isHourly() ? ' (hours)' : '');
    }

    /** Runs a pass over the file with the leave columns read once. */
    private static function holding(callable $pass): EmployeeImport
    {
        self::$held = self::leaveColumns();
        try {
            return $pass();
        } finally {
            self::$held = null;
        }
    }

    /** Every row only adds ledger entries, so the page does not ask "new or existing". */
    public static function intents(): bool
    {
        return false;
    }

    protected function module(): string
    {
        return 'leave';
    }

    protected function entityType(): string
    {
        return LeaveLedgerEntry::class;
    }

    /** A leave type's code also finds its column ("EL" for Earned leave). */
    protected function aliases(): array
    {
        $aliases = ['name' => 'employee_name', 'emp_name' => 'employee_name', 'full_name' => 'employee_name', 'employee_full_name' => 'employee_name', 'remarks' => 'note']
            + array_fill_keys(static::DATE_ALIASES, static::DATE);
        foreach (array_keys(self::leaveColumns()) as $field) {
            $aliases[Str::slug(substr($field, strlen(self::LEAVE)), '_')] ??= $field;
        }

        return $aliases;
    }

    public function validate(EmployeeImport $import): EmployeeImport
    {
        return self::holding(fn () => parent::validate($import));
    }

    public function run(EmployeeImport $import, User $user): EmployeeImport
    {
        return self::holding(fn () => parent::run($import, $user));
    }

    /**
     * The employee the row names, with a name given checked against the code.
     *
     * @return array{0: ?int, 1: list<string>}
     */
    protected function person(array $r, array $context): array
    {
        [$employeeId, $errors] = $this->employeeOf($r, $context);
        if ($employeeId !== null && filled($r['employee_name'] ?? null)) {
            $employee = Employee::query()->with('person')->find($employeeId);
            if ($employee !== null && ! EmployeeNames::matches((string) $r['employee_name'], $employee)) {
                $errors[] = EmployeeNames::mismatch((string) $r['employee_name'], $employee);
            }
        }

        return [$employeeId, $errors];
    }

    /**
     * The leave cells filled in, field => [leave type, number], and what is wrong with the others.
     *
     * @return array{0: array<string, array{0: LeaveType, 1: float}>, 1: list<string>}
     */
    protected function cells(array $r): array
    {
        $given = [];
        $errors = [];
        foreach (self::leaveColumns() as $field => $type) {
            if (! isset($r[$field])) {
                continue;
            }
            // A minus as Word or Excel may write it (−2, –2) or an accounting negative ((2)) reads as -2.
            $value = str_replace(['−', '–', ' '], ['-', '-', ''], (string) $r[$field]);
            $value = preg_match('/^\((.+)\)$/', $value, $m) === 1 ? '-'.$m[1] : $value;
            if (is_numeric($value)) {
                $given[$field] = [$type, (float) $value];
            } else {
                $errors[] = "{$type->name} must be a number.";
            }
        }

        return [$given, $errors];
    }

    /** A date as people write it: DD-MM-YYYY, DD/MM/YYYY, YYYY-MM-DD, or as Excel shows one (30-Nov-2026, 30 Nov 2026). */
    protected function day(?string $value): ?Carbon
    {
        $value = trim((string) $value);
        $date = $this->date($value);
        foreach ($date === null ? ['j-M-Y', 'j M Y', 'j-M-y', 'j/n/Y', 'j-n-Y'] : [] as $format) {
            $parsed = \DateTime::createFromFormat('!'.$format, $value);
            if ($parsed !== false && $parsed->format($format) === $value) {
                $date = $parsed->format('Y-m-d');
                break;
            }
        }

        return $date === null ? null : Carbon::parse($date)->startOfDay();
    }

    protected function notADate(): string
    {
        return static::DATE_LABEL.' must be a date (DD-MM-YYYY or YYYY-MM-DD).';
    }

    /** 12, 4.5, 0.25: no trailing zeros. */
    protected static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * The file format: the code, name and date columns, one column per leave type, then the note.
     *
     * @param  array{0: string, 1: string}  $date  what the date is, and an example
     * @param  string  $leave  what a leave cell holds, with %s for "Days" or "Hours"
     * @param  list<string>  $notes
     */
    protected function sheetFormat(array $date, string $leave, string $leaveExample, string $note, array $notes): array
    {
        $columns = [
            ['Employee code', 'Yes', "The employee's code.", 'EMP0001'],
            ['Employee name', 'No', 'Checked against the code.', 'Asha Rao'],
            [static::DATE_LABEL, static::DATE_REQUIRED ? 'Yes' : 'No', $date[0], $date[1]],
        ];
        foreach (self::leaveColumns() as $type) {
            $columns[] = [self::heading($type), 'No', sprintf($leave, $type->isHourly() ? 'Hours' : 'Days'), $leaveExample];
        }
        $columns[] = ['Note', 'No', $note, ''];

        return ['columns' => $columns, 'notes' => $notes];
    }

    /**
     * Sample rows for the first two employees: the first leave types filled in, the rest blank, as most rows will be.
     *
     * @param  list<list<string>>  $values  per row, the first leave columns
     * @param  list<string>  $notes  per row
     * @return list<list<string>>
     */
    protected function sheetExamples(string $date, array $values, array $notes): array
    {
        $employees = Employee::query()->with('person')->orderBy('id')->limit(count($values))->get();
        $count = count(self::leaveColumns());
        $rows = [];
        foreach ($values as $i => $row) {
            $employee = $employees[$i] ?? null;
            $rows[] = [$employee?->employee_code ?? 'EMP000'.($i + 1), $employee?->person?->full_name ?? (['Asha Rao', 'Ravi Kumar'][$i] ?? ''), $date,
                ...array_pad(array_slice($row, 0, $count), $count, ''), $notes[$i] ?? ''];
        }

        return $rows;
    }
}
