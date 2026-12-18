<?php

namespace App\Domain\Leave\Imports;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImportRow;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Services\LeaveYear;
use App\Domain\Leave\Services\OpeningBalances;
use Illuminate\Support\Carbon;

/**
 * Opening leave balances on the leave sheet (LeaveSheetImports): Balance as on, then per leave type the balance on that
 * date. A row with no balance at all is skipped.
 *
 * The date picks the leave year. OpeningBalances::set() posts the balance at the close of that day: it replaces what the
 * ledger held up to then, and the policy credits from the next month. The newest balance given counts, whatever its date;
 * one that is already on file exactly is skipped. Adding or taking away days later is the Leave balance upload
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

        // A balance already on file exactly is kept; any other replaces the opening balance on file (OpeningBalances).
        $year = app(LeaveYear::class)->periodFor($on);
        $days = [];
        foreach ($given as [$type, $value]) {
            $days[$type->id] = $value;
        }
        $standing = app(OpeningBalances::class)->standing($employeeId, $days, $on);
        $new = [];
        $kept = [];
        $replaced = [];
        foreach ($given as [$type]) {
            $key = "{$employeeId}|{$type->id}|{$year}";
            if (isset($context['seen'][$key])) {
                return ['action' => 'error', 'errors' => ["{$type->name} for this employee is also in row {$context['seen'][$key]}."], 'employee_id' => $employeeId];
            }
            $context['seen'][$key] = $row->row_number;
            if ($standing[$type->id]['same']) {
                $kept[] = $type->name;

                continue;
            }
            $new[] = $type->name;
            if ($standing[$type->id]['replaces'] !== null) {
                $replaced[Carbon::parse($standing[$type->id]['replaces'])->format('j M Y')][] = $type->name;
            }
        }
        $asOn = $on->format('j M Y');
        if ($new === []) {
            return ['action' => 'skip', 'match' => ['reason' => "The balance as on {$asOn} is already on file."], 'employee_id' => $employeeId];
        }
        $notes = array_map(fn (string $was, array $names) => 'Replaces the balance as on '.$was.': '.implode(', ', $names).'.', array_keys($replaced), $replaced);
        if ($kept !== []) {
            $notes[] = "Already on file as on {$asOn}, kept: ".implode(', ', $kept).'.';
        }

        return ['action' => 'create', 'employee_id' => $employeeId, 'match' => $notes === [] ? null : ['reason' => implode(' ', $notes)]];
    }

    protected function apply(array $r, EmployeeImportRow $row, EmployeeImport $import, User $user): string
    {
        $employee = Employee::query()->findOrFail($row->employee_id);
        $on = $this->day($r['as_on'] ?? null) ?? throw new \RuntimeException('Balance as on is not a date.');
        $note = $r['note'] ?? $this->label()." #{$import->getKey()}";
        $names = [];
        $days = [];
        foreach ($this->cells($r)[0] as [$type, $value]) {
            $names[$type->id] = $type->name;
            $days[$type->id] = $value;
        }
        $done = app(OpeningBalances::class)->set($employee, $days, $on, $note);
        $posted = array_map(fn (int $id) => $names[$id].' '.self::number($days[$id]), array_keys($done['set']));
        $kept = array_map(fn (int $id) => $names[$id], $done['kept']);

        return ($posted === [] ? 'Nothing posted' : 'Opening as on '.$on->format('j M Y').': '.implode(', ', $posted))
            .($kept === [] ? '' : '; already on file: '.implode(', ', $kept));
    }

    public function format(): array
    {
        return $this->sheetFormat(
            ['The date the balances are on. The policy credits from the next month.', today()->startOfMonth()->format('d-m-Y')],
            '%s left. Blank: not set.', '12', 'Why the balance is set.',
            ['One row per employee, a column per leave type.', 'Uploading again replaces the balance.'],
        );
    }

    protected function examples(): array
    {
        return $this->sheetExamples(today()->startOfMonth()->format('d-m-Y'), [['12', '4', '3'], ['8.5', '0']], ['Go-live balance']);
    }
}
