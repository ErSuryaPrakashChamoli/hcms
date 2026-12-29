<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\AttendanceArrear;
use App\Domain\Attendance\Models\AttendancePenalty;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Support\AttendanceDay;
use App\Domain\Attendance\Support\RequestRules;
use App\Domain\Configuration\Services\PolicyResolver;
use App\Domain\Employment\Models\Employee;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The payroll-ready contract (Phase 2 §41): quantities per employee per day for a period. Payroll
 * consumes this; Attendance never computes earnings, deductions or statutory amounts.
 */
final class AttendanceOutput
{
    /** @return Collection<int, AttendanceDay> */
    public function forEmployee(Employee $employee, Carbon|string $from, Carbon|string $to): Collection
    {
        $from = Carbon::parse($from)->toDateString();
        $to = Carbon::parse($to)->toDateString();
        // HP-1: applied late-mark penalties, as days per date.
        $penalties = AttendancePenalty::query()->where('employee_id', $employee->getKey())->where('status', 'applied')
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->get(['date', 'days'])
            ->groupBy(fn (AttendancePenalty $p) => $p->date->toDateString())->map(fn ($rows) => min(1.0, (float) $rows->sum('days')));

        return AttendanceRecord::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->orderBy('date')
            ->get()
            ->map(fn (AttendanceRecord $r) => AttendanceDay::fromRecord($r, (float) ($penalties[$r->date->toDateString()] ?? 0)));
    }

    /**
     * Data import DI-35 ("Override previous month overtime", decision D35-2): approved overtime minutes added (or taken back)
     * on days already locked or closed, dated before $before and waiting (pending, not held) — the quantity a later month
     * takes with its own overtime — and the arrears that carry them. Nothing waiting gives 0 minutes.
     *
     * @return array{minutes: int, ids: list<int>}
     */
    public function overtimeArrears(Employee $employee, Carbon|string $before): array
    {
        $rows = AttendanceArrear::query()->where('employee_id', $employee->getKey())->where('status', 'pending')->where('overtime_minutes', '!=', 0)
            ->whereDate('date', '<', Carbon::parse($before)->toDateString())->orderBy('date')->get(['id', 'overtime_minutes']);

        return ['minutes' => (int) $rows->sum('overtime_minutes'), 'ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->values()->all()];
    }

    /**
     * HROne parity PO-3: the dates that have a processed attendance record, per employee, in [from, to] — in one query per
     * 500 employees, for pre-run readiness counts (quantities stay with forEmployee()). The reader's access scope applies.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, list<string>> employee id => dates (Y-m-d)
     */
    public function processedDates(array $employeeIds, Carbon|string $from, Carbon|string $to): array
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        $out = [];
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            foreach (AttendanceRecord::query()->whereIn('employee_id', $chunk)
                ->whereDate('date', '>=', Carbon::parse($from)->toDateString())->whereDate('date', '<=', Carbon::parse($to)->toDateString())
                ->toBase()->get(['employee_id', 'date']) as $row) {
                $out[(int) $row->employee_id][substr((string) $row->date, 0, 10)] = true;
            }
        }

        return array_map(fn (array $dates) => array_keys($dates), $out);
    }

    /**
     * The processed days of several people, in one query per 500 employees, for a register of the month (a payroll report's
     * day columns). Late-mark penalties are not in it: quantities to pay on stay with forEmployee().
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, AttendanceDay>> employee id => date (Y-m-d) => day
     */
    public function daysByEmployee(array $employeeIds, Carbon|string $from, Carbon|string $to): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $employeeIds))), 500) as $chunk) {
            AttendanceRecord::query()->whereIn('employee_id', $chunk)
                ->whereDate('date', '>=', Carbon::parse($from)->toDateString())->whereDate('date', '<=', Carbon::parse($to)->toDateString())
                ->get()->each(function (AttendanceRecord $record) use (&$out) {
                    $out[(int) $record->employee_id][$record->date->toDateString()] = AttendanceDay::fromRecord($record);
                });
        }

        return $out;
    }

    /**
     * How many of these people had a day in [from, to] processed again after $since (a calculated run may be out of date).
     *
     * @param  Builder|list<int>  $employeeIds  ids, or a query selecting them
     */
    public function peopleProcessedSince(Builder|array $employeeIds, Carbon|string $from, Carbon|string $to, \DateTimeInterface $since): int
    {
        return AttendanceRecord::query()->whereIn('employee_id', $employeeIds)
            ->whereDate('date', '>=', Carbon::parse($from)->toDateString())->whereDate('date', '<=', Carbon::parse($to)->toDateString())
            ->where('processed_at', '>', $since)->distinct()->count('employee_id');
    }

    /**
     * Master-relationships R1: un-punched days recorded absent only because no work schedule, roster or shift applied
     * (the processor's `no_shift` exception). Holidays and the weekly offs a schedule, roster or override names are never
     * in it: the processor records those first. A day covered by leave is not absent, so it is not in it either.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, list<string>> employee id => sorted dates (Y-m-d)
     */
    public function noShiftAbsences(array $employeeIds, Carbon|string $from, Carbon|string $to): array
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        $out = [];
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            AttendanceRecord::query()->whereIn('employee_id', $chunk)
                ->whereDate('date', '>=', Carbon::parse($from)->toDateString())->whereDate('date', '<=', Carbon::parse($to)->toDateString())
                ->where('status', 'absent')->where('exceptions', 'like', '%no_shift%')
                ->get(['id', 'employee_id', 'date', 'exceptions'])
                ->each(function (AttendanceRecord $record) use (&$out) {
                    if (in_array('no_shift', (array) $record->exceptions, true)) {
                        $out[(int) $record->employee_id][] = $record->date->toDateString();
                    }
                });
        }

        return array_map(function (array $dates) {
            sort($dates);

            return array_values(array_unique($dates));
        }, $out);
    }

    /**
     * HROne setup parity (TO-5): days that count for the shift allowance — days present (half days count half) on shifts that
     * earn it; days worked on weekly offs and holidays only when the attendance policy allows it and the day reached its
     * minimum minutes.
     */
    public function shiftAllowanceDays(Employee $employee, Carbon|string $from, Carbon|string $to): float
    {
        $policy = app(PolicyResolver::class)->resolve('attendance', $employee, Carbon::parse($to));
        $offDays = RequestRules::isYes($policy?->setting('shift_allowance_on_off_days'));
        $offMinimum = (int) ($policy?->setting('shift_allowance_off_day_minutes') ?? 0);

        return (float) AttendanceRecord::query()->where('employee_id', $employee->id)
            ->whereDate('date', '>=', Carbon::parse($from)->toDateString())->whereDate('date', '<=', Carbon::parse($to)->toDateString())
            ->whereHas('shift', fn ($q) => $q->where('allowance_eligible', true))->get(['status', 'exceptions', 'worked_minutes'])
            ->sum(function (AttendanceRecord $r) use ($offDays, $offMinimum) {
                $offDayWork = in_array('holiday_work', $r->exceptions ?? [], true);
                if ($offDayWork) {
                    return $offDays && (int) $r->worked_minutes >= $offMinimum ? 1.0 : 0.0;
                }

                return match ($r->status) {
                    'present', 'on_duty' => 1.0, 'half_day' => 0.5, default => 0.0,
                };
            });
    }

    /**
     * HROne parity TX-4 (owner decision TIM-2 / D-TX2): with attendance.paid_day_adjustments.enabled on, HR's paid-day
     * adjustments of the months lying inside [from, to] are applied to paid_days, as quantities only, and two keys are
     * added — paid_days_by_attendance (as processed) and paid_day_adjustment (the change). Switched off (the default), the
     * summary is exactly what it was.
     *
     * @return array{days: int, paid_days: int, half_days: int, absent_days: int, worked_minutes: int, scheduled_minutes: int, late_minutes: int, early_minutes: int, approved_overtime_minutes: int, unprocessed_days: int, penalty_days: float}
     */
    public function summary(Employee $employee, Carbon|string $from, Carbon|string $to): array
    {
        $days = $this->forEmployee($employee, $from, $to);
        $span = Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;

        $summary = [
            'days' => $days->count(),
            'paid_days' => $days->where('isPaidDay', true)->count() - $days->where('isHalfDay', true)->count() * 0.5,
            'half_days' => $days->where('isHalfDay', true)->count(),
            'absent_days' => $days->whereIn('status', ['absent', 'unpaid_leave'])->count(),
            'worked_minutes' => (int) $days->sum('workedMinutes'),
            'scheduled_minutes' => (int) $days->sum('scheduledMinutes'),
            'late_minutes' => (int) $days->sum('lateMinutes'),
            'early_minutes' => (int) $days->sum('earlyMinutes'),
            'approved_overtime_minutes' => (int) $days->sum('approvedOvertimeMinutes'),
            'unprocessed_days' => max(0, $span - $days->count()),
            'penalty_days' => (float) $days->sum('penaltyDays'),
        ];

        $change = app(PaidDayAdjustments::class)->changeWithin($employee, Carbon::parse($from)->toDateString(), Carbon::parse($to)->toDateString(), $days);
        if ($change === null) {
            return $summary;
        }
        $processed = $summary['paid_days'];
        $summary['paid_days'] = max(0.0, round($processed + $change, 2));

        return $summary + ['paid_days_by_attendance' => $processed, 'paid_day_adjustment' => $change];
    }
}
