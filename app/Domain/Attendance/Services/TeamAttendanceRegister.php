<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\AttendancePenalty;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Support\AttendanceDay;
use App\Domain\Attendance\Support\PaidDayTally;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\CurrentEmployee;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\AttendanceCalendar;
use App\Support\Csv\SpreadsheetCell;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A manager's monthly team attendance register: the days of a calendar month across, the manager's people down, each day
 * as its attendance calendar code (AttendanceCalendar::CODES; a day told by half — a half-day holiday or a day HR set by
 * half — shows both halves, e.g. "P/HO"), and per person the month's present, leave, unpaid leave, absent and half days
 * (PaidDayTally, the paid-days register's own reading). Read only, from processed days.
 *
 * The team is worked out here, never taken from the request: the people reporting to the viewer today through a manager
 * relationship type (not mentors, buddies or project leads), and with attendance.team_register.indirect on (the default), everyone below them
 * (humiq.access.max_depth levels) — always within the viewer's access scope (the Employee and AttendanceRecord queries
 * carry AccessScope) and never the viewer. Needs attendance.team_register; the CSV needs attendance.team_export and is
 * audited as an attendance export.
 */
final class TeamAttendanceRegister
{
    public const VIEW = 'attendance.team_register';

    public const EXPORT = 'attendance.team_export';

    /** Months back a manager can open (the current month and this many before it). */
    public const MONTHS_BACK = 24;

    /** Per-person totals (PaidDayTally keys) => label. */
    public const TOTALS = ['present' => 'Present', 'paid_leave' => 'Leave', 'unpaid_leave' => 'Unpaid leave', 'absent' => 'Absent', 'half_days' => 'Half days'];

    public function __construct(private readonly SettingsRepository $settings, private readonly AuditRecorder $audit) {}

    public function mayView(?User $user): bool
    {
        return $user !== null && $user->hasPermission(self::VIEW) && app(CurrentEmployee::class)->of($user) !== null;
    }

    public function mayExport(?User $user): bool
    {
        return $this->mayView($user) && $user->hasPermission(self::EXPORT);
    }

    public function indirect(): bool
    {
        return (bool) $this->settings->get('attendance.team_register.indirect', true);
    }

    /** @return list<int> the viewer's team today, inside their access scope, never the viewer */
    public function teamIds(User $viewer): array
    {
        $me = app(CurrentEmployee::class)->of($viewer);
        if ($me === null) {
            return [];
        }
        $seen = [];
        $frontier = [(int) $me->id];
        $levels = $this->indirect() ? max(1, (int) config('humiq.access.max_depth', 10)) : 1;
        // The manager relationship types (line, functional, dotted, secondary, HRBP by default) — never mentors, buddies or
        // project leads — as for every other "my team" view (humiq.performance.manager_relationship_types).
        $types = (array) config('humiq.performance.manager_relationship_types', ['line']);
        for ($depth = 0; $frontier !== [] && $depth < $levels; $depth++) {
            $next = ReportingRelationship::query()->effectiveOn()->whereIn('manager_id', $frontier)->whereIn('type', $types)->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
            $frontier = array_values(array_diff(array_unique($next), $seen, [(int) $me->id]));
            array_push($seen, ...$frontier);
        }
        if ($seen === []) {
            return [];
        }

        // The access scope has the last word: someone below the viewer whom their scope does not reach is left out.
        return Employee::query()->whereIn('id', $seen)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    /** @return list<string> the months that can be opened (Y-m), newest first */
    public function months(?Carbon $today = null): array
    {
        $month = ($today ?? now())->copy()->startOfMonth();
        $out = [];
        for ($i = 0; $i <= self::MONTHS_BACK; $i++) {
            $out[] = $month->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }

        return $out;
    }

    /**
     * @return array{month: string, label: string, days: list<array{date: string, day: int, weekday: string}>, rows: list<array{employee_id: int, code: string, name: string, cells: array<string, string>, totals: array<string, float|int>}>}
     */
    public function register(User $viewer, string $month): array
    {
        if (! $this->mayView($viewer)) {
            throw new RuntimeException('You cannot see your team\'s attendance register.');
        }
        if (! in_array($month, $this->months(), true)) {
            throw new RuntimeException('Choose a month from the list.');
        }
        $start = Carbon::parse($month.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth();
        $today = today();
        $days = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $days[] = ['date' => $d->toDateString(), 'day' => $d->day, 'weekday' => $d->format('D')];
        }

        $ids = $this->teamIds($viewer);
        $employees = $ids === [] ? collect() : Employee::query()->with('person')->whereIn('id', $ids)->get()
            ->sortBy(fn (Employee $e) => mb_strtolower((string) ($e->person?->display_name ?? $e->employee_code)))->values();
        $records = $ids === [] ? collect() : AttendanceRecord::query()->whereIn('employee_id', $ids)
            ->whereDate('date', '>=', $start->toDateString())->whereDate('date', '<=', $end->toDateString())->orderBy('date')->get()->groupBy('employee_id');
        $penalties = $ids === [] ? collect() : AttendancePenalty::query()->whereIn('employee_id', $ids)->where('status', 'applied')
            ->whereDate('date', '>=', $start->toDateString())->whereDate('date', '<=', $end->toDateString())->get(['employee_id', 'date', 'days'])
            ->groupBy(fn (AttendancePenalty $p) => $p->employee_id.':'.$p->date->toDateString())->map(fn ($rows) => min(1.0, (float) $rows->sum('days')));

        $rows = [];
        foreach ($employees as $employee) {
            $byDate = [];
            foreach ($records->get($employee->id, collect()) as $record) {
                $byDate[$record->date->toDateString()] = AttendanceDay::fromRecord($record, (float) ($penalties[$employee->id.':'.$record->date->toDateString()] ?? 0));
            }
            $cells = [];
            foreach ($days as $day) {
                $cells[$day['date']] = self::code($employee, $day['date'], $byDate[$day['date']] ?? null, $today);
            }
            $tally = PaidDayTally::fromDays(array_values($byDate));
            $rows[] = [
                'employee_id' => (int) $employee->id, 'code' => (string) $employee->employee_code, 'name' => (string) ($employee->person?->display_name ?? $employee->employee_code),
                'cells' => $cells, 'totals' => array_map(fn (string $key) => $tally[$key], array_combine(array_keys(self::TOTALS), array_keys(self::TOTALS))),
            ];
        }

        return ['month' => $month, 'label' => $start->format('F Y'), 'days' => $days, 'rows' => $rows];
    }

    /** The register as CSV (cells safe from spreadsheet formulas), audited as an attendance export. */
    public function csv(User $viewer, string $month): string
    {
        if (! $this->mayExport($viewer)) {
            throw new RuntimeException('You cannot download your team\'s attendance register.');
        }
        $register = $this->register($viewer, $month);
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Employee code', 'Employee', ...array_map(fn (array $d) => sprintf('%02d %s', $d['day'], $d['weekday']), $register['days']), ...array_values(self::TOTALS)]);
        foreach ($register['rows'] as $row) {
            fputcsv($out, array_map(fn ($value) => SpreadsheetCell::guard((string) $value), [$row['code'], $row['name'], ...array_values($row['cells']), ...array_values($row['totals'])]));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        $this->audit->record(AuditAction::Export, 'attendance', null, [], null, actor: $viewer, entityLabel: 'Team attendance register ('.$register['label'].')', metadata: [
            'export' => 'team_attendance_register', 'month' => $month, 'rows' => count($register['rows']), 'employee_ids' => array_column($register['rows'], 'employee_id'),
        ]);

        return $csv;
    }

    /** A day's code: the processed status (both halves when told by half); "–" when a past day is not processed; blank outside employment and ahead. */
    public static function code(Employee $employee, string $date, ?AttendanceDay $day, Carbon $today): string
    {
        if (($employee->joining_date !== null && $date < $employee->joining_date->toDateString()) || ($employee->exit_date !== null && $date > $employee->exit_date->toDateString())) {
            return '';
        }
        if ($day === null) {
            return $date > $today->toDateString() ? '' : AttendanceCalendar::CODES['not_processed'];
        }
        $halves = $day->adjustments['half_statuses'] ?? null;
        if (is_array($halves) && isset($halves['first_half'], $halves['second_half']) && $halves['first_half'] !== $halves['second_half']) {
            return self::codeOf((string) $halves['first_half']).'/'.self::codeOf((string) $halves['second_half']);
        }

        return self::codeOf($day->status);
    }

    private static function codeOf(string $status): string
    {
        return AttendanceCalendar::CODES[$status] ?? strtoupper(substr($status, 0, 2));
    }
}
