<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Services\PaidDaysRegister;
use App\Domain\Attendance\Services\TeamAttendanceRegister;
use App\Domain\Attendance\Support\AttendanceDay;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Payroll\Models\EmployeePaymentMode;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollEntryLine;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\SalaryHold;
use App\Support\Csv\SpreadsheetCell;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * Owner, 2026-12-29: the salaries of a payroll run as a file, one row per employee and any columns: who they are and where
 * they sit (as at the end of the pay period), their bank account, the month's attendance (totals and every day of the pay
 * period), every earning, deduction and employer contribution in a column of its own, and the totals.
 *
 * Two ready layouts (LAYOUTS) and any other choice of columns. Everything is read, nothing is worked out again: amounts
 * are the run's own entries and lines, so the earning columns add up to total earnings and the deduction columns to total
 * deductions. Rows stay inside the reader's access scope. Full account numbers go only to people who may take the bank
 * file or see sensitive employee data; anybody else gets the last four digits, and no PAN, UAN, PF or ESI numbers.
 */
final class PayrollReport
{
    public const LAYOUTS = ['full' => 'Attendance and salary', 'salary' => 'Salary breakup'];

    public const FORMATS = ['csv' => 'CSV', 'xlsx' => 'Excel'];

    /** "Every line of this kind", whatever the month has: how a saved choice of all lines is kept (pack / unpack). */
    private const ALL = '*';

    private const LINE_GROUPS = ['earning' => 'Earnings', 'deduction' => 'Deductions', 'employer' => 'Employer contributions'];

    private const EMPLOYEE = ['employee_code' => 'Employee code', 'name' => 'Employee', 'work_email' => 'Work email', 'joining_date' => 'Joining date', 'exit_date' => 'Exit date'];

    private const SENSITIVE = ['pan' => 'PAN', 'uan' => 'UAN', 'pf_number' => 'PF number', 'esic_number' => 'ESI number'];

    private const BANK = ['pay_mode' => 'Pay mode', 'account_holder' => 'Account holder', 'bank_name' => 'Bank', 'bank_branch' => 'Bank branch', 'account_number' => 'Account number', 'ifsc' => 'IFSC code',
        'paying_account' => 'Paying account'];

    private const ATTENDANCE = ['days_in_period' => 'Days in month', 'present' => 'Present', 'paid_leave' => 'Paid leave', 'unpaid_leave' => 'Unpaid leave', 'holiday' => 'Holidays',
        'weekly_off' => 'Weekly offs', 'absent' => 'Absent', 'half_days' => 'Half days', 'penalty_days' => 'Late penalty days', 'overtime_hours' => 'Overtime hours', 'paid_days' => 'Paid days', 'lop_days' => 'LOP days'];

    private const STATUS = ['status' => 'Status', 'issues' => 'Issues', 'hold' => 'Hold', 'checked_by' => 'Checked by', 'checked_at' => 'Checked on'];

    /** @var array<string, array{columns: array<string, array{label: string, group: string}>, amounts: array<int, array<string, float>>}> run and calculation => its pay lines as columns */
    private array $lines = [];

    public function __construct(private readonly AuditRecorder $audit, private readonly PayrollRunCockpit $cockpit, private readonly PaidDaysRegister $attendance) {}

    // --- Columns -----------------------------------------------------------------------------------------------------

    /**
     * Every column on offer for the run, in file order.
     *
     * @return array<string, array{label: string, columns: array<string, string>}>
     */
    public function groups(PayrollRun $run, User $viewer): array
    {
        $run->loadMissing('period');
        $lines = $this->lines($run)['columns'];
        $of = fn (string $group) => array_map(fn (array $l) => $l['label'], array_filter($lines, fn (array $l) => $l['group'] === $group));

        return [
            'employee' => ['label' => 'Employee', 'columns' => self::EMPLOYEE + ($viewer->hasPermission('employee.sensitive.view') ? self::SENSITIVE : [])],
            'organisation' => ['label' => 'Organisation', 'columns' => collect(EmployeePosition::DIMENSIONS)->mapWithKeys(fn (array $d, string $column) => [$column => $column === 'company_id' ? 'Company (entity)' : $d[1]])->all()
                + ['manager' => 'Manager', 'manager_code' => 'Manager code']],
            'bank' => ['label' => 'Bank', 'columns' => self::BANK],
            'attendance' => ['label' => 'Attendance', 'columns' => ['daily' => 'Every day, '.$run->period->rangeLabel()] + self::ATTENDANCE],
            'salary' => ['label' => 'Salary', 'columns' => ['ctc_annual' => 'Annual CTC', 'structure' => 'Salary structure']],
            'earning' => ['label' => self::LINE_GROUPS['earning'], 'columns' => $of('earning') + ['gross' => 'Gross', 'total_earnings' => 'Total earnings']],
            'deduction' => ['label' => self::LINE_GROUPS['deduction'], 'columns' => $of('deduction') + ['total_deductions' => 'Total deductions', 'net_pay' => 'Net pay']],
            'employer' => ['label' => self::LINE_GROUPS['employer'], 'columns' => $of('employer') + ['employer_cost' => 'Employer cost']],
            'status' => ['label' => 'Status', 'columns' => self::STATUS],
        ];
    }

    /** @return list<string> the columns of a ready layout */
    public function layout(string $layout, PayrollRun $run): array
    {
        $common = ['employee_code', 'name', 'pay_mode', 'account_holder', 'bank_name', 'account_number', 'ifsc'];
        $breakup = ['line:earning:*', 'gross', 'total_earnings', 'line:deduction:*', 'total_deductions', 'net_pay', 'line:employer:*', 'employer_cost'];

        return $this->unpack(match ($layout) {
            'full' => [...$common, 'company_id', 'department_id', 'designation_id', 'paying_account', 'daily', ...array_keys(self::ATTENDANCE), 'ctc_annual', ...$breakup, ...array_keys(self::STATUS)],
            'salary' => [...$common, 'days_in_period', 'paid_days', 'lop_days', ...$breakup],
            default => throw new RuntimeException('Unknown payroll report.'),
        }, $run);
    }

    /**
     * Columns to keep for another month: when every line of a kind is chosen, "all of them", so next month's new
     * component is in the file too.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    public function pack(array $columns, PayrollRun $run): array
    {
        foreach (array_keys(self::LINE_GROUPS) as $group) {
            $all = $this->lineKeys($run, $group);
            if ($all !== [] && array_diff($all, $columns) === []) {
                $columns = [...array_diff($columns, $all), "line:{$group}:".self::ALL];
            }
        }

        return array_values($columns);
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    public function unpack(array $columns, PayrollRun $run): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (string $column) => str_ends_with($column, ':'.self::ALL)
            ? $this->lineKeys($run, explode(':', $column)[1]) : [$column], array_values($columns)), ...[[]])));
    }

    // --- The report --------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $columns  keys of groups(); unknown ones, and ones the viewer may not have, are left out
     * @param  list<int>|null  $employeeIds  null = everybody in the run the viewer may see
     * @return array{columns: array<string, string>, rows: list<array<string, int|float|string|null>>}
     */
    public function build(PayrollRun $run, array $columns, User $viewer, ?array $employeeIds = null): array
    {
        if (! $viewer->hasPermission('payroll.view')) {
            throw new RuntimeException('You cannot export payroll.');
        }
        $run->loadMissing('period');
        $offered = array_merge(...array_values(array_map(fn (array $g) => $g['columns'], $this->groups($run, $viewer))));
        $columns = array_intersect_key($offered, array_flip($columns));
        if ($columns === []) {
            throw new RuntimeException('Choose at least one column.');
        }

        $entries = PayrollEntry::query()->where('payroll_run_id', $run->id)->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->with(['employee.person', 'employee.statutoryDetail', 'employee.bankAccounts', 'reviewer:id,name'])->get()
            ->sortBy(fn (PayrollEntry $e) => (string) $e->employee?->employee_code, SORT_NATURAL)->values();
        $ids = $entries->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $needs = fn (array $keys) => array_intersect_key($columns, array_flip($keys)) !== [];

        $positions = $needs(array_keys(EmployeePosition::DIMENSIONS)) ? $this->positions($run, $ids) : collect();
        $managers = $needs(['manager', 'manager_code']) ? $this->managers($run, $ids) : collect();
        $payment = $needs(['pay_mode', 'paying_account', 'hold']) ? $this->cockpit->payment($run, $ids) : [];
        $tallies = $needs(array_diff(array_keys(self::ATTENDANCE), ['days_in_period', 'paid_days', 'lop_days'])) ? $this->tallies($run, $ids) : [];
        $dates = isset($columns['daily']) ? $this->dates($run) : [];
        $days = $dates !== [] ? $this->days($run, $entries, array_keys($dates)) : [];
        $amounts = $this->lines($run)['amounts'];
        $fullAccounts = $this->seesAccounts($run, $viewer);

        $rows = $entries->map(function (PayrollEntry $e) use ($columns, $positions, $managers, $payment, $tallies, $dates, $days, $amounts, $fullAccounts) {
            $id = (int) $e->employee_id;
            $employee = $e->employee;
            $bank = $employee?->bankAccounts->firstWhere('is_primary', true);
            $manager = $managers->get($id)?->manager;
            $hold = $payment[$id]['hold'] ?? null;
            $row = [];
            foreach (array_keys($columns) as $key) {
                if ($key === 'daily') {
                    foreach (array_keys($dates) as $date) {
                        $row["day:{$date}"] = $days[$id][$date] ?? '';
                    }

                    continue;
                }
                $row[$key] = match (true) {
                    str_starts_with($key, 'line:') => $amounts[(int) $e->id][$key] ?? 0.0,
                    isset(EmployeePosition::DIMENSIONS[$key]) => $positions->get($id)?->{EmployeePosition::DIMENSIONS[$key][0]}?->name,
                    isset(self::SENSITIVE[$key]) => $employee?->statutoryDetail?->{$key},
                    default => match ($key) {
                        'employee_code' => $employee?->employee_code,
                        'name' => $employee?->person?->full_name,
                        'work_email' => $employee?->work_email,
                        'joining_date' => $employee?->joining_date?->toDateString(),
                        'exit_date' => $employee?->exit_date?->toDateString(),
                        'manager' => $manager?->person?->full_name,
                        'manager_code' => $manager?->employee_code,
                        'pay_mode' => EmployeePaymentMode::MODES[$payment[$id]['mode'] ?? 'online_transfer'] ?? null,
                        'account_holder' => $bank?->account_holder_name,
                        'bank_name' => $bank?->bank_name,
                        'bank_branch' => $bank?->branch_name,
                        'account_number' => $bank === null ? null : ($fullAccounts ? (string) $bank->account_number : $bank->maskedAccountNumber()),
                        'ifsc' => $bank?->ifsc,
                        'paying_account' => $payment[$id]['account'] ?? null,
                        'days_in_period' => (int) $e->days_in_period,
                        'paid_days' => (float) $e->paid_days,
                        'lop_days' => (float) $e->lop_days,
                        'ctc_annual' => isset($e->inputs['ctc_annual']) ? (float) $e->inputs['ctc_annual'] : null,
                        'structure' => $e->inputs['structure'] ?? null,
                        'gross' => (float) $e->gross,
                        'total_earnings' => (float) $e->total_earnings,
                        'total_deductions' => (float) $e->total_deductions,
                        'net_pay' => (float) $e->net_pay,
                        'employer_cost' => (float) $e->employer_cost,
                        'status' => ucfirst((string) $e->status),
                        'issues' => collect($e->exceptions ?? [])->pluck('type')->unique()->map(fn ($t) => config("humiq.payroll.exception_types.{$t}", $t))->implode(', ') ?: null,
                        'hold' => $hold === null ? null : (SalaryHold::STATUSES[$hold] ?? $hold),
                        'checked_by' => $e->reviewer?->name,
                        'checked_at' => $e->reviewed_at?->toDateString(),
                        default => (float) ($tallies[$id][$key] ?? 0),
                    },
                };
            }

            return $row;
        })->all();

        $headings = [];
        foreach ($columns as $key => $label) {
            $headings += $key === 'daily' ? collect($dates)->mapWithKeys(fn (string $day, string $date) => ["day:{$date}" => $day])->all() : [$key => $label];
        }

        return ['columns' => $headings, 'rows' => $rows];
    }

    /**
     * The report as a file, audited as an export of the run (which columns, how many rows, whether it holds full account
     * numbers).
     *
     * @param  list<string>  $columns
     * @param  list<int>|null  $employeeIds
     * @param  string  $selection  all | table (the rows the screen's filters showed) | selected
     */
    public function file(PayrollRun $run, array $columns, string $format, User $viewer, ?array $employeeIds = null, string $selection = 'all'): string
    {
        $report = $this->build($run, $columns, $viewer, $employeeIds);
        $file = match ($format) {
            'csv' => self::csv($report),
            'xlsx' => self::xlsx($report, 'Payroll '.$run->period->label()),
            default => throw new RuntimeException('Choose CSV or Excel.'),
        };
        $this->audit->record(AuditAction::Export, 'payroll', $run, [], null, actor: $viewer, metadata: [
            'export' => 'payroll_run_step', 'table' => 'entries', 'format' => $format, 'rows' => count($report['rows']), 'selection' => $employeeIds === null ? 'all' : $selection,
            'employees' => $employeeIds === null ? null : count($employeeIds), 'columns' => $this->pack(array_values(array_intersect($columns, $this->offeredKeys($run, $viewer))), $run),
            'full_account_numbers' => isset($report['columns']['account_number']) && $this->seesAccounts($run, $viewer),
        ]);

        return $file;
    }

    public function fileName(PayrollRun $run, string $name, string $format): string
    {
        $run->loadMissing('period');

        return "payroll-{$run->period->key()}-".str($name)->slug()->limit(60, '').'.'.$format;
    }

    private function seesAccounts(PayrollRun $run, User $viewer): bool
    {
        return $viewer->can('finalize', $run) || $viewer->hasPermission('employee.sensitive.view');
    }

    // --- What it reads -----------------------------------------------------------------------------------------------

    /**
     * The run's pay lines as columns. A component is one column by its code. What comes on top of the structure keeps its
     * own column, so an arrear or a bonus is never hidden inside Basic: an adjustment by its name, and what another module
     * pays or takes (loans, claims, variable pay …) by its source.
     *
     * @return array{columns: array<string, array{label: string, group: string}>, amounts: array<int, array<string, float>>}
     */
    private function lines(PayrollRun $run): array
    {
        $memo = $run->id.':'.$run->calculated_at?->getTimestamp();
        if (isset($this->lines[$memo])) {
            return $this->lines[$memo];
        }
        $found = [];
        $amounts = [];
        PayrollEntryLine::query()->whereIn('payroll_entry_id', PayrollEntry::query()->where('payroll_run_id', $run->id)->select('id'))->orderBy('sort_order')->orderBy('id')->toBase()
            ->get(['payroll_entry_id', 'salary_component_id', 'code', 'name', 'type', 'amount', 'sort_order', 'basis->adjustment_id as adjustment', 'basis->source->key as source'])
            ->each(function (object $line) use (&$found, &$amounts) {
                $group = match ($line->type) {
                    'deduction' => 'deduction', 'employer_contribution' => 'employer', default => 'earning'
                };
                $source = $line->salary_component_id === null && $line->source !== null ? (string) $line->source : null;
                $key = "line:{$group}:".match (true) {
                    $line->adjustment !== null => 'adj-'.substr(md5(mb_strtolower(trim((string) $line->name))), 0, 10),
                    $source !== null => "{$source}-{$line->code}",
                    default => (string) $line->code,
                };
                $found[$key] ??= ['group' => $group, 'names' => [], 'source' => $source, 'order' => (int) $line->sort_order];
                $found[$key]['names'][trim((string) $line->name)] = true;
                $amounts[(int) $line->payroll_entry_id][$key] = round(($amounts[(int) $line->payroll_entry_id][$key] ?? 0) + (float) $line->amount, 2);
            });
        uasort($found, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        $columns = [];
        $taken = [];
        foreach ($found as $key => $line) {
            $label = self::lineLabel(array_keys($line['names']), $line['source']);
            // Two columns never share a heading ("Bonus" paid and "Bonus" taken back).
            for ($heading = $label, $i = 2; isset($taken[mb_strtolower($heading)]); $i++) {
                $heading = "{$label} ({$i})";
            }
            $taken[mb_strtolower($heading)] = true;
            $columns[$key] = ['label' => $heading, 'group' => $line['group']];
        }

        return $this->lines[$memo] = ['columns' => $columns, 'amounts' => $amounts];
    }

    /** One name for lines that may each name their own month or record ("Incentive", "Incentive (2026-10)"). */
    private static function lineLabel(array $names, ?string $source): string
    {
        usort($names, fn (string $a, string $b) => mb_strlen($a) <=> mb_strlen($b));
        $common = collect($names)->every(fn (string $name) => str_starts_with($name, $names[0]));

        return $common || $source === null ? $names[0] : (PayrollRunCockpit::SOURCES[$source] ?? $names[0]);
    }

    /** @return list<string> */
    private function lineKeys(PayrollRun $run, string $group): array
    {
        return array_keys(array_filter($this->lines($run)['columns'], fn (array $l) => $l['group'] === $group));
    }

    /** @return list<string> */
    private function offeredKeys(PayrollRun $run, User $viewer): array
    {
        return array_merge(...array_values(array_map(fn (array $g) => array_keys($g['columns']), $this->groups($run, $viewer))));
    }

    /** @return Collection<int, EmployeePosition> where each person sat in the run's company at the end of the pay period */
    private function positions(PayrollRun $run, array $ids): Collection
    {
        return EmployeePosition::query()->whereIn('employee_id', $ids)->where('company_id', $run->company_id)->where('effective_from', '<=', $run->period->end_date->toDateString().' 23:59:59')
            ->with(array_column(EmployeePosition::DIMENSIONS, 0))->orderBy('effective_from')->orderBy('id')->get()->keyBy(fn (EmployeePosition $p) => (int) $p->employee_id);
    }

    /** @return Collection<int, ReportingRelationship> the primary manager at the end of the pay period (a name, whoever's scope they are in) */
    private function managers(PayrollRun $run, array $ids): Collection
    {
        return ReportingRelationship::query()->whereIn('employee_id', $ids)->where('is_primary', true)->effectiveOn($run->period->end_date)
            ->with(['manager' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)->with('person')])->orderBy('effective_from')->orderBy('id')->get()
            ->keyBy(fn (ReportingRelationship $r) => (int) $r->employee_id);
    }

    /** @return array<int, array<string, mixed>> the pay period's day counts (PaidDaysRegister, on the run's own dates) */
    private function tallies(PayrollRun $run, array $ids): array
    {
        $period = $run->period;
        $window = ['year' => $period->year, 'month' => $period->month, 'key' => $period->key(), 'label' => $period->label(),
            'start' => CarbonImmutable::parse($period->start_date), 'end' => CarbonImmutable::parse($period->end_date)];

        return array_map(fn (array $f) => $f['total'], $this->attendance->figures($ids, (int) $run->company_id, [$window]));
    }

    /** @return array<string, string> each date of the pay period => its heading ("25 Oct Sun") */
    private function dates(PayrollRun $run): array
    {
        $dates = [];
        for ($day = CarbonImmutable::parse($run->period->start_date), $end = $run->period->end_date->toDateString(); $day->toDateString() <= $end; $day = $day->addDay()) {
            $dates[$day->toDateString()] = $day->format('j M D');
        }

        return $dates;
    }

    /**
     * @param  Collection<int, PayrollEntry>  $entries
     * @param  list<string>  $dates
     * @return array<int, array<string, string>> employee id => date => the attendance register's code (P, A, HD, WO, L …)
     */
    private function days(PayrollRun $run, Collection $entries, array $dates): array
    {
        $today = today();
        $out = [];
        foreach ($entries->chunk(300) as $chunk) {
            $records = AttendanceRecord::query()->whereIn('employee_id', $chunk->pluck('employee_id'))
                ->whereDate('date', '>=', $dates[0])->whereDate('date', '<=', end($dates))->get()->groupBy('employee_id');
            foreach ($chunk as $entry) {
                $byDate = $records->get($entry->employee_id, collect())->keyBy(fn (AttendanceRecord $r) => $r->date->toDateString());
                foreach ($entry->employee === null ? [] : $dates as $date) {
                    $record = $byDate->get($date);
                    $out[(int) $entry->employee_id][$date] = TeamAttendanceRegister::code($entry->employee, $date, $record === null ? null : AttendanceDay::fromRecord($record), $today);
                }
            }
        }

        return $out;
    }

    // --- Files -------------------------------------------------------------------------------------------------------

    /** @param  array{columns: array<string, string>, rows: list<array<string, mixed>>}  $report */
    private static function csv(array $report): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, array_map(SpreadsheetCell::of(...), array_values($report['columns'])));
        foreach ($report['rows'] as $row) {
            fputcsv($out, array_map(fn (string $key) => SpreadsheetCell::of($row[$key] ?? null), array_keys($report['columns'])));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * Excel: text stays text, so an account number keeps its leading zeros and all its digits (a CSV opened in Excel
     * shows a long one as 5.01E+13).
     *
     * @param  array{columns: array<string, string>, rows: list<array<string, mixed>>}  $report
     */
    private static function xlsx(array $report, string $sheet): string
    {
        $path = tempnam(sys_get_temp_dir(), 'payroll-report');
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $current = $writer->getCurrentSheet();
            $current->setName(mb_substr($sheet, 0, 31));
            $current->setSheetView((new SheetView)->setFreezeRow(2));
            foreach (array_keys($report['columns']) as $i => $key) {
                $longest = max([mb_strlen($report['columns'][$key]), ...array_map(fn (array $row) => mb_strlen((string) ($row[$key] ?? '')), array_slice($report['rows'], 0, 200))]);
                $current->setColumnWidth((float) min(40, max(6, $longest + 3)), $i + 1);
            }
            $heading = (new Style)->setFontBold()->setBackgroundColor('E2E8F0');
            $money = (new Style)->setFormat('#,##0.00');
            $cell = fn (mixed $value, ?Style $style = null): Cell => is_string($value) ? new StringCell($value, $style) : Cell::fromValue($value, $style ?? (is_float($value) ? $money : null));
            $writer->addRow(new Row(array_map(fn (string $label) => $cell($label, $heading), array_values($report['columns']))));
            foreach ($report['rows'] as $row) {
                $writer->addRow(new Row(array_map(fn (string $key) => $cell($row[$key] ?? null), array_keys($report['columns']))));
            }
            $writer->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }
}
