<?php

namespace App\Domain\Attendance\Support;

use App\Domain\Attendance\Models\AttendanceRecord;

/**
 * Payroll-ready view of one attendance day (Phase 2 §41). Quantities only — no money.
 *
 * @property-read array<string, mixed> $adjustments
 */
final class AttendanceDay
{
    public function __construct(
        public readonly int $employeeId,
        public readonly string $date,
        public readonly string $status,
        public readonly int $scheduledMinutes,
        public readonly int $workedMinutes,
        public readonly int $breakMinutes,
        public readonly int $lateMinutes,
        public readonly int $earlyMinutes,
        public readonly int $overtimeMinutes,
        public readonly int $approvedOvertimeMinutes,
        public readonly string $overtimeStatus,
        public readonly bool $isPaidDay,
        public readonly bool $isHalfDay,
        public readonly bool $isRegularised,
        public readonly bool $isLocked,
        public readonly ?string $calculationVersion,
        public readonly array $adjustments,
        // HP-1: loss-of-pay days a late-mark penalty puts on this day (0, 0.5 or 1). A quantity, never money.
        public readonly float $penaltyDays = 0.0,
    ) {}

    /**
     * How much of the day is paid by attendance alone (1, 0.5 or 0), the same reading payroll makes of a status:
     * absent and full unpaid leave are unpaid, a half day is half paid unless half-day leave covers the other half.
     */
    /** @param  list<string>  $exceptions  an unpaid weekly off (HROne setup parity) counts nothing */
    public static function paidQuantity(string $status, bool $halfDayLeave, array $exceptions = [], bool $halfHoliday = false): float
    {
        // HCM programme M5: on a half-day holiday the holiday half is paid; the working half was worked, on leave or absent.
        if ($halfHoliday) {
            return in_array($status, ['half_day', 'unpaid_leave', 'absent'], true) ? 0.5 : 1.0;
        }

        return match (true) {
            $status === 'weekly_off' && in_array('unpaid_off', $exceptions, true) => 0.0,
            in_array($status, ['absent', 'unpaid_leave'], true) && ! $halfDayLeave => 0.0,
            $status === 'half_day' => $halfDayLeave ? 1.0 : 0.5,
            in_array($status, ['leave', 'unpaid_leave', 'absent'], true) && $halfDayLeave => 0.5,
            $status === 'not_processed' => 0.0,
            default => 1.0,
        };
    }

    public static function fromRecord(AttendanceRecord $record, float $penaltyDays = 0.0): self
    {
        $status = (string) $record->status;
        $paidStatuses = ['present', 'half_day', 'weekly_off', 'holiday', 'leave', 'wfh', 'on_duty', 'field_duty'];
        $halfHoliday = filled($record->calculation_basis['half_holiday'] ?? null);

        return new self(
            employeeId: (int) $record->employee_id,
            date: $record->date->toDateString(),
            status: $status,
            scheduledMinutes: (int) $record->scheduled_minutes,
            workedMinutes: (int) $record->worked_minutes,
            breakMinutes: (int) $record->break_minutes,
            lateMinutes: (int) $record->late_minutes,
            earlyMinutes: (int) $record->early_leave_minutes,
            overtimeMinutes: (int) $record->overtime_minutes,
            approvedOvertimeMinutes: (int) $record->overtime_approved_minutes,
            overtimeStatus: (string) ($record->overtime_status ?? 'none'),
            // HCM programme M5: a half-day holiday's holiday half is always paid; the day is a half day when the working
            // half is absent or unpaid leave.
            isPaidDay: $halfHoliday || (in_array($status, $paidStatuses, true) && ! ($status === 'weekly_off' && in_array('unpaid_off', $record->exceptions ?? [], true))),
            isHalfDay: $halfHoliday ? in_array($status, ['half_day', 'unpaid_leave'], true) : ($status === 'half_day' || (bool) $record->is_half_day_leave),
            isRegularised: (bool) $record->is_regularised,
            isLocked: (bool) $record->is_locked,
            calculationVersion: $record->calculation_version,
            // HROne parity TX-6: 'half_statuses' (first_half / second_half) only on a day HR set by half.
            adjustments: array_filter(['leave_request_id' => $record->leave_request_id, 'half_day_leave' => $record->is_half_day_leave ?: null, 'regularised' => $record->is_regularised ?: null, 'holiday' => $record->holiday_name, 'penalty_days' => $penaltyDays ?: null,
                'half_statuses' => ($record->calculation_basis['half_statuses'] ?? null) ?: null, 'half_holiday' => $halfHoliday ? $record->calculation_basis['half_holiday'] : null,
                // HCM programme: approved hourly leave minutes, paid and unpaid (only on a day that has some).
                'hourly_leave_minutes' => ($record->calculation_basis['hourly_leave_minutes'] ?? null) ?: null, 'unpaid_leave_minutes' => ($record->calculation_basis['unpaid_leave_minutes'] ?? null) ?: null]),
            penaltyDays: $penaltyDays,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'employee_id' => $this->employeeId, 'date' => $this->date, 'status' => $this->status,
            'scheduled_minutes' => $this->scheduledMinutes, 'worked_minutes' => $this->workedMinutes, 'break_minutes' => $this->breakMinutes,
            'late_minutes' => $this->lateMinutes, 'early_minutes' => $this->earlyMinutes,
            'overtime_minutes' => $this->overtimeMinutes, 'approved_overtime_minutes' => $this->approvedOvertimeMinutes, 'overtime_status' => $this->overtimeStatus,
            'is_paid_day' => $this->isPaidDay, 'is_half_day' => $this->isHalfDay, 'is_regularised' => $this->isRegularised, 'is_locked' => $this->isLocked,
            'calculation_version' => $this->calculationVersion, 'adjustments' => $this->adjustments, 'penalty_days' => $this->penaltyDays,
        ];
    }
}
