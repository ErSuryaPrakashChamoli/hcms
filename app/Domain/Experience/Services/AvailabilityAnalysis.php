<?php

namespace App\Domain\Experience\Services;

use App\Domain\Attendance\Models\AttendancePunch;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\TimeOfficeRequest;
use App\Domain\Attendance\Services\AttendanceMonthPopulation;
use App\Domain\Attendance\Services\AttendanceProcessor;
use App\Domain\Attendance\Services\AttendanceTimezone;
use App\Domain\Attendance\Services\HolidayResolver;
use App\Domain\Attendance\Services\ShiftResolver;
use App\Domain\Attendance\Services\TeamAttendanceRegister;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\CurrentEmployee;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Location;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Owner, 2026-12-27: attendance on Home — who is in today, and present, absent, late coming and early going over a day, a
 * week, a month or chosen dates, for the organisation, a manager's team or oneself.
 *
 * - Today is read from the first punch only: anyone who has punched in counts as present, whatever the day becomes later.
 *   Without a punch the person is on duty, on leave, off (weekly off or holiday) or not in yet — never absent.
 * - Earlier days are the processed attendance days (AttendanceRecord): first and last punch, leave, holidays and policies
 *   have already decided them. A day not processed yet says so and is never counted as absent.
 *
 * Every person-day is in exactly one state, so a day's states add up to the people employed that day. A person counts
 * under the company they were placed in on that day.
 *
 * Who is counted is worked out here, never taken from the request, and always inside the viewer's access scope:
 * 'organisation' for someone who runs leave and time office (mayOrganisation), 'team' for the viewer's own reports
 * (TeamAttendanceRegister::teamIds), 'me' for their own record.
 */
final class AvailabilityAnalysis
{
    public const ORGANISATION = 'organisation';

    public const TEAM = 'team';

    public const ME = 'me';

    public const VIEWS = [self::ORGANISATION => 'Organisation', self::TEAM => 'My team', self::ME => 'Me'];

    /** What a person-day can be. 'duty' is work from home, on duty and field duty; 'missed' a worked day with a punch missing. */
    public const STATES = ['present' => 'Present', 'duty' => 'On duty or WFH', 'missed' => 'Missed punch', 'half_day' => 'Half day', 'leave' => 'On leave',
        'absent' => 'Absent', 'not_in' => 'Not in yet', 'off' => 'Day off', 'not_processed' => 'Not processed'];

    /** How far back can be opened, and the longest range of chosen dates. */
    public const MONTHS_BACK = 24;

    public const MAX_DAYS = 92;

    private const CHUNK = 500;

    private const RECORD_STATES = ['present' => 'present', 'wfh' => 'duty', 'on_duty' => 'duty', 'field_duty' => 'duty', 'half_day' => 'half_day', 'incomplete' => 'missed',
        'absent' => 'absent', 'leave' => 'leave', 'unpaid_leave' => 'leave', 'weekly_off' => 'off', 'holiday' => 'off'];

    public function __construct(
        private readonly TeamAttendanceRegister $teams,
        private readonly ShiftResolver $shifts,
        private readonly HolidayResolver $holidays,
        private readonly AttendanceProcessor $processor,
        private readonly AttendanceTimezone $timezones,
    ) {}

    /** @return array<string, string> the views this person has, widest first */
    public function views(User $user): array
    {
        return array_filter(self::VIEWS, fn (string $label, string $view) => match ($view) {
            self::ORGANISATION => $this->mayOrganisation($user),
            self::TEAM => $this->teams->teamIds($user) !== [],
            default => $this->me($user) !== null,
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Leave and time office as a whole: given on its own to anyone (attendance.organisation_view, in any role), or held by
     * whoever sees both and runs at least one of them. A manager's view and approve rights alone give the team, not the
     * organisation.
     */
    public function mayOrganisation(User $user): bool
    {
        return $user->hasPermission('attendance.organisation_view')
            || $user->hasPermission('attendance.view') && $user->hasPermission('leave.view')
            && ($user->hasPermission('attendance.manage') || $user->hasPermission('leave.manage') || $user->hasPermission('analytics.executive'));
    }

    /** @return array<int, string> the companies the view's people are in today, by name */
    public function companies(User $user, string $view): array
    {
        $ids = EmployeePosition::query()->effectiveOn($this->today())->whereNotNull('company_id')
            ->whereIn('employee_id', $this->population($user, $view)->select('employees.id'))->distinct()->pluck('company_id')->all();

        return Company::query()->withoutGlobalScope(AccessScope::class)->whereKey($ids)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Today's date on the organisation's clock. */
    public function today(): Carbon
    {
        return Carbon::parse(now()->setTimezone($this->timezones->organisation())->toDateString());
    }

    /**
     * @param  list<int>  $companyIds  [] = every company
     * @param  array<string, array{0: Carbon, 1: Carbon}>  $ranges  named ranges to total; 'focus' also gives people and companies
     * @return array{today: string, days: array<string, array<string, int>>, ranges: array<string, array<string, mixed>>, companies: array<int, array<string, mixed>>, people: list<array<string, mixed>>, log: list<array<string, mixed>>}
     */
    public function analyse(User $user, string $view, array $companyIds, array $ranges): array
    {
        $today = $this->today()->toDateString();
        $spans = array_map(fn (array $r) => [$r[0]->toDateString(), min($r[1]->toDateString(), $today)], $ranges);
        $from = min(array_column($spans, 0));
        $to = max(array_column($spans, 1));
        [$focusFrom, $focusTo] = $spans['focus'];

        $blank = array_fill_keys(array_keys(self::STATES), 0) + ['late' => 0, 'early' => 0, 'worked' => 0, 'late_minutes' => 0, 'early_minutes' => 0, 'due' => 0, 'attended' => 0.0, 'people' => 0];
        $days = [];
        for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d->addDay()) {
            $days[$d->toDateString()] = $blank;
        }
        $dates = array_keys($days);
        $totals = array_fill_keys(array_keys($spans), $blank);
        $companies = [];
        $people = [];
        $log = [];
        $filter = array_fill_keys($companyIds, true);
        $alone = $view === self::ME;

        $this->population($user, $view)
            ->where(fn (Builder $q) => $q->whereNull('joining_date')->orWhere('joining_date', '<', Carbon::parse($to)->addDay()->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('exit_date')->orWhere('exit_date', '>=', $from))
            ->with('person')
            ->chunkById(self::CHUNK, function (Collection $employees) use (&$days, &$totals, &$companies, &$people, &$log, $dates, $spans, $filter, $blank, $from, $to, $today, $focusFrom, $focusTo, $alone) {
                $ids = $employees->modelKeys();
                $positions = $this->positions($ids, $from, $to);
                $records = $this->records($ids, $from, $to);
                $live = $to === $today ? $this->live($employees, $positions, $records, $today) : [];

                foreach ($employees as $employee) {
                    $id = (int) $employee->id;
                    $first = max($from, $employee->joining_date?->toDateString() ?? $from);
                    $last = min($to, $employee->exit_date?->toDateString() ?? $to);
                    $own = $blank;
                    $latest = null;
                    foreach ($dates as $date) {
                        if ($date < $first || $date > $last) {
                            continue;
                        }
                        $company = self::companyOn($positions[$id] ?? [], $date);
                        if ($filter !== [] && ! isset($filter[$company ?? 0])) {
                            continue;
                        }
                        $day = $date === $today ? $live[$id] : self::processed($records[$id][$date] ?? null);
                        self::add($days[$date], $day, $date === $today);
                        foreach ($spans as $name => [$start, $end]) {
                            if ($date >= $start && $date <= $end) {
                                self::add($totals[$name], $day, $date === $today);
                            }
                        }
                        if ($date >= $focusFrom && $date <= $focusTo) {
                            self::add($own, $day, $date === $today);
                            $companies[$company ?? 0] ??= $blank + ['ids' => []];
                            self::add($companies[$company ?? 0], $day, $date === $today);
                            $companies[$company ?? 0]['ids'][$id] = true;
                            $latest = $day;
                        }
                        if ($alone) {
                            $log[] = ['date' => $date] + self::timed($day);
                        }
                    }
                    if ($latest !== null) {
                        $people[] = ['id' => $id, 'code' => (string) $employee->employee_code, 'name' => (string) ($employee->person?->display_name ?? $employee->employee_code),
                            'day' => $focusFrom === $focusTo ? self::timed($latest) : null, 'counts' => $own, 'rate' => self::rate($own)];
                    }
                }
            });

        usort($people, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));

        return [
            'today' => $today,
            'days' => $days,
            'ranges' => array_map(fn (array $t) => $t + ['rate' => self::rate($t)], $totals),
            'companies' => array_map(fn (array $c) => ['headcount' => count($c['ids']), 'rate' => self::rate($c)] + $c, $companies),
            'people' => $people,
            'log' => $log,
        ];
    }

    /** The view's people: employed, or gone since; refused when the viewer does not have the view. */
    private function population(User $user, string $view): Builder
    {
        $query = Employee::query()->whereIn('lifecycle_state', AttendanceMonthPopulation::states());

        return match (true) {
            $view === self::ORGANISATION && $this->mayOrganisation($user) => $query,
            $view === self::TEAM && ($ids = $this->teams->teamIds($user)) !== [] => $query->whereKey($ids),
            $view === self::ME && ($me = $this->me($user)) !== null => $query->whereKey($me->getKey()),
            default => throw new AuthorizationException('You cannot see this attendance.'),
        };
    }

    private function me(User $user): ?Employee
    {
        $me = app(CurrentEmployee::class)->of($user);

        return $me !== null && in_array($me->lifecycle_state?->value, AttendanceMonthPopulation::states(), true) ? $me : null;
    }

    /** @return array<int, list<array{from: string, to: string, company: ?int, location: ?int}>> latest first */
    private function positions(array $ids, string $from, string $to): array
    {
        $out = [];
        $rows = EmployeePosition::query()->whereIn('employee_id', $ids)
            ->where(fn (Builder $q) => $q->whereNull('effective_from')->orWhere('effective_from', '<', Carbon::parse($to)->addDay()->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->orderByDesc('effective_from')->orderByDesc('id')->toBase()->get(['employee_id', 'company_id', 'location_id', 'effective_from', 'effective_to']);
        foreach ($rows as $row) {
            $out[(int) $row->employee_id][] = ['from' => substr((string) ($row->effective_from ?? '0000-01-01'), 0, 10), 'to' => substr((string) ($row->effective_to ?? '9999-12-31'), 0, 10),
                'company' => $row->company_id === null ? null : (int) $row->company_id, 'location' => $row->location_id === null ? null : (int) $row->location_id];
        }

        return $out;
    }

    /** @return array<int, array<string, object>> employee id => Y-m-d => the processed day */
    private function records(array $ids, string $from, string $to): array
    {
        $out = [];
        $rows = AttendanceRecord::query()->whereIn('employee_id', $ids)->where('date', '>=', $from)->where('date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->toBase()->get(['employee_id', 'date', 'status', 'is_half_day_leave', 'is_regularised', 'first_in', 'last_out', 'worked_minutes', 'late_minutes', 'early_leave_minutes', 'timezone']);
        foreach ($rows as $row) {
            $out[(int) $row->employee_id][substr((string) $row->date, 0, 10)] = $row;
        }

        return $out;
    }

    /** @param  list<array{from: string, to: string, company: ?int, location: ?int}>  $positions */
    private static function companyOn(array $positions, string $date): ?int
    {
        foreach ($positions as $p) {
            if ($p['from'] <= $date && $p['to'] >= $date) {
                return $p['company'];
            }
        }

        return null;
    }

    /** @return array{state: string, in: ?string, out: ?string, zone: ?string, late: int, early: int, worked: int} a finished day, as attendance decided it */
    private static function processed(?object $record): array
    {
        $state = self::RECORD_STATES[$record->status ?? ''] ?? 'not_processed';
        // Half-day leave with the other half worked.
        if ($record !== null && $record->is_half_day_leave && in_array($state, ['present', 'duty'], true)) {
            $state = 'half_day';
        }

        return ['state' => $state, 'in' => $record?->first_in, 'out' => $record?->last_out, 'zone' => $record?->timezone,
            'late' => (int) ($record->late_minutes ?? 0), 'early' => (int) ($record->early_leave_minutes ?? 0), 'worked' => (int) ($record->worked_minutes ?? 0)];
    }

    /**
     * Today, from the first punch. Early going and hours worked are only known once the day is over.
     *
     * @return array<int, array{state: string, in: ?string, out: ?string, zone: ?string, late: int, early: int, worked: int}>
     */
    private function live(Collection $employees, array $positions, array $records, string $today): array
    {
        $day = Carbon::parse($today);
        $ids = $employees->modelKeys();
        $shifts = $this->shifts->resolveBetween($employees, $day, $day);
        $locations = Location::query()->withoutGlobalScope(AccessScope::class)->pluck('timezone', 'id');
        $companies = Company::query()->withoutGlobalScope(AccessScope::class)->pluck('timezone', 'id');
        $organisation = $this->timezones->organisation();

        // When each person's day starts counting: their shift's punch window on their own attendance clock.
        $zones = $starts = [];
        foreach ($ids as $id) {
            $place = collect($positions[$id] ?? [])->first(fn (array $p) => $p['from'] <= $today && $p['to'] >= $today);
            $shift = $shifts[$id][$today]['shift'] ?? null;
            $zones[$id] = collect([$locations[$place['location'] ?? 0] ?? null, $shift?->timezone, $companies[$place['company'] ?? 0] ?? null])
                ->first(fn ($zone) => AttendanceTimezone::valid($zone)) ?? $organisation;
            $starts[$id] = $this->processor->window($shift, $day, $zones[$id])[0]->utc()->toDateTimeString();
        }

        $in = $out = [];
        $punches = AttendancePunch::query()->whereIn('employee_id', $ids)->whereNotIn('processing_status', [...AttendancePunch::NOT_COUNTED, 'failed', 'ignored'])
            ->where('punched_at', '>=', min($starts))->where('punched_at', '<=', now())->orderBy('punched_at')->orderBy('id')
            ->toBase()->get(['employee_id', 'punched_at', 'direction']);
        foreach ($punches as $punch) {
            $id = (int) $punch->employee_id;
            if ((string) $punch->punched_at < $starts[$id]) {
                continue;
            }
            if ($punch->direction !== 'out') {
                $in[$id] ??= $punch->punched_at;
                $out[$id] = null; // back in
            } elseif (isset($in[$id])) {
                $out[$id] = $punch->punched_at;
            }
        }

        $duty = TimeOfficeRequest::query()->whereIn('employee_id', $ids)->where('type', 'on_duty')->where('session', 'full')->effective()->covering($day)->pluck('employee_id')->flip();
        $leave = LeaveRequest::query()->whereIn('employee_id', $ids)->whereIn('status', LeaveRequest::TAKEN)->whereDate('from_date', '<=', $today)->whereDate('to_date', '>=', $today)->get()
            ->filter(fn (LeaveRequest $r) => ($r->dates ?? []) === [] || in_array($r->sessionOn($today), ['full', 'first_half'], true))->pluck('employee_id')->flip();
        $undecided = $employees->reject(fn (Employee $e) => isset($in[$e->id]) || isset($duty[$e->id]) || isset($leave[$e->id]) || ($shifts[$e->id][$today]['weekly_off'] ?? false));
        $holidays = $this->holidays->holidaysOn($undecided, $day);

        $answer = [];
        foreach ($ids as $id) {
            $record = $records[$id][$today] ?? null;
            $recorded = self::RECORD_STATES[$record->status ?? ''] ?? null;
            // A regularised first punch counts like the punch it stands for.
            $first = $in[$id] ?? ($record !== null && $record->is_regularised ? $record->first_in : null);
            $answer[$id] = [
                'state' => match (true) {
                    $recorded === 'duty', $first === null && isset($duty[$id]) => 'duty',
                    $first !== null => 'present',
                    isset($leave[$id]), $recorded === 'leave' => 'leave',
                    (bool) ($shifts[$id][$today]['weekly_off'] ?? false), isset($holidays[$id]), $recorded === 'off' => 'off',
                    default => 'not_in',
                },
                'in' => $first, 'out' => $out[$id] ?? null, 'zone' => $zones[$id],
                'late' => $first !== null ? (int) ($record->late_minutes ?? 0) : 0, 'early' => 0, 'worked' => 0,
            ];
        }

        return $answer;
    }

    /** A day with its punches on the clock they are read on (only for days shown, not for every day counted). */
    private static function timed(array $day): array
    {
        return ['in' => self::clock($day['in'], $day['zone']), 'out' => self::clock($day['out'], $day['zone'])] + $day;
    }

    private static function clock(?string $moment, ?string $zone): ?Carbon
    {
        return $moment === null ? null : Carbon::parse($moment, config('app.timezone'))->setTimezone(AttendanceTimezone::valid($zone) ? $zone : config('app.timezone'));
    }

    /** @param  array<string, mixed>  $into */
    private static function add(array &$into, array $day, bool $isToday): void
    {
        $into[$day['state']]++;
        $into['people']++;
        $into['worked'] += $day['worked'];
        $into['late'] += $day['late'] > 0 ? 1 : 0;
        $into['early'] += $day['early'] > 0 ? 1 : 0;
        $into['late_minutes'] += $day['late'];
        $into['early_minutes'] += $day['early'];
        // Attendance rate: finished days that were due (leave, days off, missed punches and today are left out).
        if (! $isToday && in_array($day['state'], ['present', 'duty', 'half_day', 'absent'], true)) {
            $into['due']++;
            $into['attended'] += ['present' => 1.0, 'duty' => 1.0, 'half_day' => 0.5, 'absent' => 0.0][$day['state']];
        }
    }

    /** @param  array<string, mixed>  $counts */
    private static function rate(array $counts): ?int
    {
        return $counts['due'] > 0 ? (int) round($counts['attended'] / $counts['due'] * 100) : null;
    }
}
