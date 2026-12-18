<?php

namespace App\Domain\Leave\Imports;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImportRow;
use App\Domain\Employment\Imports\RowImports;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAdjustments;
use App\Domain\Leave\Services\LeaveYear;
use App\Support\Imports\ReferenceGuide;

/**
 * HROne parity HP-1b: leave opening balances (go-live) and balance changes (comp-off or RH balances included, by
 * leave type, by name or code) from a file. Each row posts through LeaveAdjustments, so the ledger stays the only source of balances;
 * an opening balance is posted once per employee, leave type and year. Since 2026-12-18 the Opening leave balance and
 * Leave balance uploads take one row per employee with a column per leave type (LeaveOpeningBalanceImports,
 * LeaveBalanceChangeImports); this upload keeps one row per leave type for the Restricted holiday balance process and
 * for uploads begun before.
 */
final class LeaveBalanceImports extends RowImports
{
    public const TYPE = 'leave_balances';

    public static function fields(): array
    {
        return [
            'employee_code' => ['Employee code', true], 'leave_code' => ['Leave type', true], 'days' => ['Days', true],
            'kind' => ['Kind (opening/adjustment)', false], 'year' => ['Leave year', false], 'note' => ['Note', false],
            // Data import DI-35 (decision D35-7): only leave types of this category, e.g. the Restricted holiday balance process.
            'category' => ['Leave category', false],
        ];
    }

    public function label(): string
    {
        return 'Leave balance upload (a row per leave type)';
    }

    protected function module(): string
    {
        return 'leave';
    }

    protected function entityType(): string
    {
        return LeaveLedgerEntry::class;
    }

    protected function aliases(): array
    {
        return ['leave_type' => 'leave_code', 'type' => 'kind', 'balance' => 'days', 'remarks' => 'note'];
    }

    protected function references(): array
    {
        return ['leave_code' => 'leave_type'];
    }

    protected function prepare(EmployeeImport $import): array
    {
        return parent::prepare($import) + ['types' => LeaveType::query()->get()->keyBy(fn (LeaveType $t) => mb_strtolower($t->code))->all()];
    }

    protected function check(array $r, array &$context, EmployeeImportRow $row, EmployeeImport $import): array
    {
        [$employeeId, $errors] = $this->employeeOf($r, $context);
        $type = $context['types'][mb_strtolower($r['leave_code'] ?? '')] ?? null;
        if ($type === null) {
            $errors[] = "Leave type '".($r['leave_code'] ?? '')."' does not exist.";
        }
        // Data import DI-35 (decision D35-7): a process for one kind of leave (Restricted holiday balance) takes only that kind.
        $categories = (array) config('humiq.leave.categories', []);
        if (isset($r['category'])) {
            if (! array_key_exists(mb_strtolower($r['category']), $categories)) {
                $errors[] = 'Leave category must be one of: '.implode(', ', array_keys($categories)).'.';
            } elseif ($type !== null && $type->category !== mb_strtolower($r['category'])) {
                $errors[] = "Leave type '{$type->name}' is not a ".mb_strtolower($categories[mb_strtolower($r['category'])]).' leave type.';
            }
        }
        $kind = strtolower($r['kind'] ?? 'opening');
        if (! in_array($kind, ['opening', 'adjustment'], true)) {
            $errors[] = 'Kind must be opening or adjustment.';
        }
        if (! is_numeric($r['days'] ?? null)) {
            $errors[] = 'Days must be a number.';
        } elseif ($kind === 'opening' && (float) $r['days'] < 0) {
            $errors[] = 'An opening balance cannot be negative; use an adjustment.';
        } elseif ($kind === 'adjustment' && (float) $r['days'] == 0.0) {
            $errors[] = 'An adjustment must not be zero.';
        }
        $year = isset($r['year']) ? (int) $r['year'] : app(LeaveYear::class)->periodFor(now());
        if ($year < 2000 || $year > 2100) {
            $errors[] = 'Leave year must be a year such as 2026.';
        }
        if ($errors !== []) {
            return ['action' => 'error', 'errors' => $errors, 'employee_id' => $employeeId];
        }

        if ($kind === 'opening') {
            $key = "{$employeeId}|{$type->id}|{$year}";
            if (isset($context['seen'][$key])) {
                return ['action' => 'error', 'errors' => ['The same opening balance is in row '.$context['seen'][$key].'.'], 'employee_id' => $employeeId];
            }
            $context['seen'][$key] = $row->row_number;
            if (LeaveLedgerEntry::query()->where('employee_id', $employeeId)->where('leave_type_id', $type->id)->where('period_year', $year)->where('type', 'opening')->exists()) {
                return ['action' => 'skip', 'match' => ['reason' => "An opening balance for {$year} is already on file."], 'employee_id' => $employeeId];
            }
        }

        return ['action' => $kind === 'opening' ? 'create' : 'update', 'employee_id' => $employeeId];
    }

    protected function apply(array $r, EmployeeImportRow $row, EmployeeImport $import, User $user): string
    {
        $employee = Employee::query()->findOrFail($row->employee_id);
        $type = LeaveType::query()->whereRaw('lower(code) = ?', [mb_strtolower($r['leave_code'])])->firstOrFail();
        $year = isset($r['year']) ? (int) $r['year'] : app(LeaveYear::class)->periodFor(now());
        $note = $r['note'] ?? $this->label()." #{$import->getKey()}";

        if (strtolower($r['kind'] ?? 'opening') === 'opening') {
            $entry = app(LeaveAdjustments::class)->opening($employee, $type, (float) $r['days'], $year, $note);

            return $entry ? "Opening {$r['days']} {$type->name} for {$year}" : 'Opening already on file';
        }
        app(LeaveAdjustments::class)->adjust($employee, $type, (float) $r['days'], $note, $year);

        return sprintf('Adjusted %+.2f %s for %d', (float) $r['days'], $type->name, $year);
    }

    public function format(): array
    {
        return [
            'columns' => [
                ['Employee code', 'Yes', "The employee's code.", 'EMP0001'],
                ['Leave type', 'Yes', ReferenceGuide::name('leave type', 'Leave → Leave types'), 'Earned leave'],
                ['Days', 'Yes', 'Days to set (opening) or add / take away (adjustment, e.g. -1.5).', '12'],
                ['Kind (opening/adjustment)', 'No', 'opening (default): the balance at the start of the year, posted once. adjustment: a change to the balance.', 'opening'],
                ['Leave year', 'No', 'The leave year; blank is the current one.', (string) app(LeaveYear::class)->periodFor(now())],
                ['Note', 'No', 'Why the balance is set or changed.', 'Balance carried from the previous system'],
                ['Leave category', 'No', 'Only leave types of this category: '.implode(', ', array_keys((array) config('humiq.leave.categories', []))).' (blank: any).', ''],
            ],
            'notes' => [
                'An opening balance is posted once, a second upload skips it.',
                'A column per leave type: Opening leave balance upload, Leave balance upload.',
                ReferenceGuide::NOTE,
            ],
        ];
    }

    protected function examples(): array
    {
        $codes = Employee::query()->orderBy('id')->limit(2)->pluck('employee_code')->all() ?: ['EMP0001'];
        $year = app(LeaveYear::class)->periodFor(now());
        // Data import DI-35: both rows positive and for two employees (or two years), so the sample also validates where a
        // process fills the kind or the leave code (Leave balance, Restricted holiday balance).
        $second = isset($codes[1]) ? [$codes[1], (string) $year] : [$codes[0], (string) ($year - 1)];

        // Names first: the leave types as people know them (their codes work too).
        $name = fn (string $code) => (string) (LeaveType::query()->whereRaw('lower(code) = ?', [mb_strtolower($code)])->value('name') ?? $code);

        return [[$codes[0], $name('EL'), '12', 'opening', (string) $year, 'Go-live balance', ''], [$second[0], $name('CL'), '2', 'adjustment', $second[1], 'Correction', '']];
    }
}
