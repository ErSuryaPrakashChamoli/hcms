<?php

namespace App\Domain\Leave\Services;

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\TimeOfficeRequest;
use App\Domain\Attendance\Services\AttendanceMonthCloses;
use App\Domain\Attendance\Services\AttendanceProcessor;
use App\Domain\Attendance\Services\HolidayResolver;
use App\Domain\Attendance\Services\ShiftResolver;
use App\Domain\Attendance\Support\RequestRules;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Entitlements\Enums\Capability;
use App\Domain\Entitlements\Services\Entitlements;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Experience\Services\SelfServiceLock;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Events\LeaveEvent;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Leave requests: validate against policy and balance, approve/reject/cancel, post to ledger, reprocess attendance. */
final class Leaves
{
    public function __construct(
        private readonly LeaveEntitlements $entitlements,
        private readonly LeaveDayCounter $counter,
        private readonly LeaveBalances $balances,
        private readonly LeaveYear $years,
        private readonly AttendanceProcessor $attendance,
        private readonly AuditRecorder $audit,
        private readonly Timeline $timeline,
        private readonly LeaveEligibility $eligibility,
    ) {}

    /**
     * @param  bool|null  $private  HROne parity RQ-4: the employee's answer to "Make this leave visible to colleagues?" (true =
     *                              not visible); the leave type's privacy rule decides when the policy fixes it, and null
     *                              keeps the request visible, as before (LeavePrivacy::decide).
     * @param  string|null  $startTime  HCM programme: an hourly type's start and end ("14:00"), or only its $hours (see hourlyDay)
     */
    public function request(Employee $employee, LeaveType $type, Carbon|string $from, Carbon|string $to, string $reason, string $fromSession = 'full', string $toSession = 'full', ?EmployeeDocument $document = null, ?User $requester = null, ?string $idempotencyKey = null, ?string $contact = null, ?bool $private = null, ?string $startTime = null, ?string $endTime = null, ?float $hours = null): LeaveRequest
    {
        // SaaS.3: shadow entitlement observation (never blocks; see Entitlements).
        app(Entitlements::class)->observe(Capability::Leave, 'leave.request');
        $from = Carbon::parse($from)->startOfDay();
        $to = Carbon::parse($to)->startOfDay();

        // A retried API call with the same key returns the original request instead of a second one.
        if ($idempotencyKey !== null && ($existing = LeaveRequest::query()->where('employee_id', $employee->id)->where('idempotency_key', $idempotencyKey)->first())) {
            return $existing;
        }

        if ($to->lt($from)) {
            throw new RuntimeException('The end date must not be before the start date.');
        }
        // HROne setup parity P4: the employee request lock (overdue tasks / lock period) refuses the employee's own request.
        app(SelfServiceLock::class)->assertOpen($employee, 'leave', $requester);
        // HROne setup parity (TO-4): the attendance policy's request lock during attendance and payroll processing.
        app(RequestRules::class)->assertNotLocked($employee, $from, 'Leave');
        app(RequestRules::class)->assertShiftAllows($employee, $from, $to, 'leave', 'Leave');

        $eligibility = $this->eligibility->check($employee, $type, $from);
        if (! $eligibility->eligible) {
            throw new RuntimeException($eligibility->reason);
        }
        $rule = $eligibility->rule;
        // HCM programme: an hourly type is one date with a time span; its quantity and balance are hours.
        $hourly = $type->isHourly();

        if (! $hourly && ($fromSession !== 'full' || $toSession !== 'full') && ! ($type->allow_half_day && $rule['half_day_allowed'])) {
            throw new RuntimeException('Half days are not allowed for this leave type.');
        }

        if ((int) $rule['min_notice_days'] > 0 && $from->lt(now()->startOfDay()->addDays((int) $rule['min_notice_days']))) {
            throw new RuntimeException("{$type->name} needs at least {$rule['min_notice_days']} day(s) notice.");
        }

        if ($hourly) {
            $dates = [$this->hourlyDay($employee, $from, $to, $startTime, $endTime, $hours)];
            $fromSession = $toSession = LeaveRequest::HOURS;
        } else {
            $dates = $this->counter->dates($employee, $from, $to, $fromSession, $toSession);
        }
        $days = $this->counter->total($dates);
        $unit = $hourly ? 'hour(s)' : 'day(s)';

        if ($days <= 0) {
            throw new RuntimeException('The selected span contains no working days.');
        }
        if ($type->min_request_units !== null && $days < $type->min_request_units) {
            throw new RuntimeException("{$type->name} must be requested for at least {$type->min_request_units} {$unit}.");
        }
        if ($type->max_request_units !== null && $days > $type->max_request_units) {
            throw new RuntimeException("{$type->name} can be requested for at most {$type->max_request_units} {$unit} at a time.");
        }
        if (! $hourly && (int) $rule['max_consecutive_days'] > 0 && $days > (int) $rule['max_consecutive_days']) {
            throw new RuntimeException("{$type->name} allows at most {$rule['max_consecutive_days']} consecutive day(s).");
        }

        $needsDocument = $type->requires_document || (! $hourly && (int) $rule['document_required_after_days'] > 0 && $days > (int) $rule['document_required_after_days']);
        if ($needsDocument && $document === null) {
            throw new RuntimeException($type->requires_document ? "{$type->name} requires a supporting document." : "A supporting document is required for more than {$rule['document_required_after_days']} day(s).");
        }

        $this->assertLockedDays($employee, $dates);
        $this->assertNotPresent($employee, $dates);
        $this->assertTypeRules($employee, $type, $rule, $from, $to, $days, $requester ?? auth()->user());
        // HROne parity RQ-4: a private leave shows as "Away" to colleagues. Set only when private, so a visible request
        // is stored (and audited) exactly as before.
        $private = LeavePrivacy::decide($rule, $private);

        return DB::transaction(function () use ($employee, $type, $from, $to, $fromSession, $toSession, $dates, $days, $reason, $document, $requester, $rule, $idempotencyKey, $contact, $private) {
            // Serialise concurrent requests for this employee, then re-check overlap and balance under the lock.
            $this->balances->lockEmployee($employee);
            $this->assertNoOverlap($employee, $dates);
            $this->assertBalance($employee, $type, $dates, $rule, $days);

            $request = new LeaveRequest([
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'from_date' => $from,
                'to_date' => $to,
                'from_session' => $fromSession,
                'to_session' => $toSession,
                'days' => $days,
                'dates' => $dates,
                'reason' => $reason,
                'contact_details' => $contact,
                'status' => 'pending',
                'document_id' => $document?->id,
                'requested_by' => ($requester ?? auth()->user())?->id,
                'idempotency_key' => $idempotencyKey,
            ] + ($private ? ['is_private' => true] : []));
            $request->withAuditReason($reason)->save();

            foreach ($this->periods($request) as $period) {
                $this->balances->recompute($employee, $type, $period);
            }

            // HCM programme: hourly leave says so (its `days` are hours), with its times.
            $timing = $request->isHourly() ? array_filter(['unit' => 'hours', 'start_time' => $dates[0]['start_time'] ?? null, 'end_time' => $dates[0]['end_time'] ?? null]) : [];
            $this->audit->record(AuditAction::LeaveRequested, 'leave', $request, reason: $reason, metadata: ['leave_type' => $type->code, 'days' => $days, 'from' => $from->toDateString(), 'to' => $to->toDateString()] + $timing);
            LeaveEvent::dispatch('leave.requested', $employee, $request, ['leave_type' => $type->code, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days, 'reason' => $reason] + $timing);

            if (! $type->requires_approval) {
                return $this->approve($request, 'Auto-approved: this leave type needs no approval', $requester ?? auth()->user());
            }

            return $request;
        });
    }

    public function approve(LeaveRequest $request, ?string $note = null, ?User $actor = null): LeaveRequest
    {
        $request->loadMissing(['employee', 'leaveType']);
        $actor ??= auth()->user();

        return DB::transaction(function () use ($request, $note, $actor) {
            $this->balances->lockEmployee($request->employee);
            $this->assertPending($request->refresh());

            // Another approval may have used the balance since the request was made.
            if ($request->leaveType->category !== 'unpaid') {
                $rule = $this->eligibility->check($request->employee, $request->leaveType, $request->from_date)->rule ?? LeaveEntitlements::DEFAULTS;
                $this->assertBalance($request->employee, $request->leaveType, $request->dates ?? [], $rule, (float) $request->days, $request);
            }

            $request->withAuditReason($note)->update(['status' => 'approved', 'reviewed_by' => $actor?->id, 'reviewed_at' => now(), 'review_note' => $note]);

            if ($request->leaveType->category !== 'unpaid') {
                foreach ($this->daysByPeriod($request) as $period => $days) {
                    $this->balances->post($request->employee, $request->leaveType, $period, 'usage', -$days, $request, $request->reason);
                }
            } else {
                foreach ($this->periods($request) as $period) {
                    $this->balances->recompute($request->employee, $request->leaveType, $period);
                }
            }

            $this->audit->record(AuditAction::LeaveApproved, 'leave', $request, reason: $note, actor: $actor, metadata: ['days' => (float) $request->days]);
            $this->timeline->record($request->employee, 'leave', "{$request->leaveType->name} approved: ".($request->isHourly() ? $request->quantityLabel() : "{$request->days} day(s)"), $request->from_date, null, $request);
            $this->reprocessAttendance($request);

            LeaveEvent::dispatch('leave.approved', $request->employee, $request, ['leave_type' => $request->leaveType->code, 'from' => $request->from_date->toDateString(), 'to' => $request->to_date->toDateString(), 'days' => (float) $request->days, 'note' => $note]);

            return $request;
        });
    }

    public function reject(LeaveRequest $request, string $note, ?User $actor = null): LeaveRequest
    {
        $request->loadMissing(['employee', 'leaveType']);
        $actor ??= auth()->user();

        return DB::transaction(function () use ($request, $note, $actor) {
            $this->balances->lockEmployee($request->employee);
            $this->assertPending($request->refresh());

            $request->withAuditReason($note)->update(['status' => 'rejected', 'reviewed_by' => $actor?->id, 'reviewed_at' => now(), 'review_note' => $note]);

            foreach ($this->periods($request) as $period) {
                $this->balances->recompute($request->employee, $request->leaveType, $period);
            }

            $this->audit->record(AuditAction::LeaveRejected, 'leave', $request, reason: $note, actor: $actor);
            LeaveEvent::dispatch('leave.rejected', $request->employee, $request, ['leave_type' => $request->leaveType->code, 'note' => $note]);

            return $request;
        });
    }

    /**
     * Cancel a request. Pending requests are withdrawn. Approved leave is reversed with compensating
     * ledger entries — unless the leave type's cancellation policy requires approval (then it moves
     * to cancel_requested and stays effective) or forbids self-cancellation (only leave.manage may).
     */
    public function cancel(LeaveRequest $request, string $reason, ?User $actor = null): LeaveRequest
    {
        $request->loadMissing(['employee', 'leaveType']);
        $actor ??= auth()->user();

        if (in_array($request->status, ['approved', 'cancel_requested'], true) && ! ($actor?->can('leave.manage') ?? false)) {
            $policy = $request->leaveType->cancellation_policy ?? 'self';

            if ($policy === 'not_allowed') {
                throw new RuntimeException('Approved '.$request->leaveType->name.' can only be cancelled by HR.');
            }
            if ($policy === 'approval') {
                return $this->requestCancellation($request, $reason, $actor);
            }
        }

        return $this->reverse($request, $reason, $actor);
    }

    /** Employee asks to cancel approved leave; the leave stays effective until the cancellation is decided. */
    public function requestCancellation(LeaveRequest $request, string $reason, ?User $actor = null): LeaveRequest
    {
        return DB::transaction(function () use ($request, $reason, $actor) {
            $this->balances->lockEmployee($request->employee);
            if ($request->refresh()->status !== 'approved') {
                throw new RuntimeException('Only approved leave can have a cancellation requested.');
            }
            $this->assertLockedDays($request->employee, $request->dates ?? []);

            $request->withAuditReason($reason)->update(['status' => 'cancel_requested', 'cancel_requested_at' => now(), 'cancel_reason' => $reason]);
            $this->audit->record(AuditAction::LeaveCancelRequested, 'leave', $request, reason: $reason, actor: $actor);
            LeaveEvent::dispatch('leave.cancel_requested', $request->employee, $request, ['leave_type' => $request->leaveType->code, 'reason' => $reason]);

            return $request;
        });
    }

    public function approveCancellation(LeaveRequest $request, ?string $note = null, ?User $actor = null): LeaveRequest
    {
        $request->loadMissing(['employee', 'leaveType']);
        if ($request->status !== 'cancel_requested') {
            throw new RuntimeException('There is no cancellation request to approve.');
        }
        $actor ??= auth()->user();
        $request->forceFill(['cancellation_reviewed_by' => $actor?->id, 'cancellation_reviewed_at' => now()]);

        return $this->reverse($request, $request->cancel_reason ?? $note ?? 'Cancellation approved', $actor, $note);
    }

    public function rejectCancellation(LeaveRequest $request, string $note, ?User $actor = null): LeaveRequest
    {
        $request->loadMissing(['employee', 'leaveType']);

        return DB::transaction(function () use ($request, $note, $actor) {
            $this->balances->lockEmployee($request->employee);
            if ($request->refresh()->status !== 'cancel_requested') {
                throw new RuntimeException('There is no cancellation request to reject.');
            }
            $actor ??= auth()->user();
            $request->withAuditReason($note)->update(['status' => 'approved', 'cancellation_reviewed_by' => $actor?->id, 'cancellation_reviewed_at' => now()]);
            $this->audit->record(AuditAction::Rejected, 'leave', $request, reason: $note, actor: $actor, metadata: ['decision' => 'cancellation rejected']);
            LeaveEvent::dispatch('leave.cancellation_rejected', $request->employee, $request, ['leave_type' => $request->leaveType->code, 'note' => $note]);

            return $request;
        });
    }

    private function reverse(LeaveRequest $request, string $reason, ?User $actor, ?string $note = null): LeaveRequest
    {
        return DB::transaction(function () use ($request, $reason, $actor, $note) {
            $this->balances->lockEmployee($request->employee);
            $reviewer = ['cancellation_reviewed_by' => $request->cancellation_reviewed_by, 'cancellation_reviewed_at' => $request->cancellation_reviewed_at];
            $request->refresh();

            if (! $request->isOpen()) {
                throw new RuntimeException('Only pending or approved requests can be cancelled.');
            }
            $this->assertLockedDays($request->employee, $request->dates ?? []);
            $wasApproved = in_array($request->status, LeaveRequest::TAKEN, true);

            $request->withAuditReason($reason)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'review_note' => $note ?? $reason, 'cancel_reason' => $request->cancel_reason ?? $reason] + array_filter($reviewer));

            if ($wasApproved && $request->leaveType->category !== 'unpaid') {
                foreach ($this->daysByPeriod($request) as $period => $days) {
                    $this->balances->post($request->employee, $request->leaveType, $period, 'reversal', $days, $request, "Cancelled: {$reason}");
                }
            } else {
                foreach ($this->periods($request) as $period) {
                    $this->balances->recompute($request->employee, $request->leaveType, $period);
                }
            }

            $this->audit->record(AuditAction::LeaveCancelled, 'leave', $request, reason: $reason, actor: $actor ?? auth()->user(), metadata: ['was_approved' => $wasApproved]);

            if ($wasApproved) {
                $this->reprocessAttendance($request);
            }

            LeaveEvent::dispatch('leave.cancelled', $request->employee, $request, ['leave_type' => $request->leaveType->code, 'reason' => $reason, 'was_approved' => $wasApproved]);

            return $request;
        });
    }

    /** Approved leave covering a date, with its session. */
    /**
     * HROne setup parity (TO-7): the leave type's request rules in the policy — how often and how much (per month, year
     * and tenure), backdated days per role, future dates, a pending resignation, the birthday window and leave types
     * it cannot be taken next to. Each rule applies only when the policy sets it.
     *
     * @param  array<string, mixed>  $rule
     */
    private function assertTypeRules(Employee $employee, LeaveType $type, array $rule, Carbon $from, Carbon $to, float $days, ?User $requester): void
    {
        $role = RequestRules::role($employee, $requester);
        $back = $rule["{$role}_backdated_days"] ?? null;
        $back = is_numeric($back) && $role !== 'employee' ? (int) $back : (is_numeric($rule['backdated_days'] ?? null) ? (int) $rule['backdated_days'] : null);
        if ($back !== null && $from->lt(now()->startOfDay()->subDays($back))) {
            throw new RuntimeException($back > 0 ? "{$type->name} can be applied at most {$back} day(s) back." : "{$type->name} cannot be applied for past days.");
        }
        if (($rule['future_allowed'] ?? 'yes') === 'no' && $to->gt(now()->startOfDay())) {
            throw new RuntimeException("{$type->name} cannot be applied for future days.");
        }
        if (! empty($rule['not_while_resigning']) && ExitCase::query()->where('employee_id', $employee->id)->where('type', 'resignation')->whereIn('status', ['initiated', 'notice'])->exists()) {
            throw new RuntimeException("{$type->name} cannot be applied while a resignation is pending.");
        }
        if (is_numeric($rule['birthday_window_before'] ?? null) || is_numeric($rule['birthday_window_after'] ?? null)) {
            $born = $employee->person?->date_of_birth ?? throw new RuntimeException('Your date of birth is not on record.');
            $birthday = Carbon::parse($born)->setYear($from->year)->startOfDay();
            $windowFrom = $birthday->copy()->subDays((int) ($rule['birthday_window_before'] ?? 0));
            $windowTo = $birthday->copy()->addDays((int) ($rule['birthday_window_after'] ?? 0));
            if ($from->lt($windowFrom) || $to->gt($windowTo)) {
                throw new RuntimeException("{$type->name} can be taken from {$windowFrom->format('d M')} to {$windowTo->format('d M')}.");
            }
        }
        $active = fn () => LeaveRequest::query()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->whereIn('status', ['pending', 'approved', 'cancel_requested']);
        foreach (['year' => [$from->copy()->startOfYear(), $from->copy()->endOfYear()], 'month' => [$from->copy()->startOfMonth(), $from->copy()->endOfMonth()]] as $span => [$start, $end]) {
            $inSpan = $active()->whereDate('from_date', '>=', $start->toDateString())->whereDate('from_date', '<=', $end->toDateString());
            if (($max = (int) ($rule["max_requests_per_{$span}"] ?? 0)) > 0 && (clone $inSpan)->count() >= $max) {
                throw new RuntimeException("{$type->name} can be requested at most {$max} time(s) a {$span}.");
            }
            if (($maxDays = (float) ($rule["max_days_per_{$span}"] ?? 0)) > 0 && (float) (clone $inSpan)->sum('days') + $days > $maxDays) {
                throw new RuntimeException("{$type->name} allows at most {$maxDays} ".($type->isHourly() ? 'hour(s)' : 'day(s)')." a {$span}.");
            }
        }
        if (($tenure = (int) ($rule['max_requests_in_tenure'] ?? 0)) > 0 && $active()->count() >= $tenure) {
            throw new RuntimeException("{$type->name} can be requested at most {$tenure} time(s) in all.");
        }
        $codes = array_values(array_filter((array) ($rule['not_clubbed_with'] ?? [])));
        if ($codes !== []) {
            $next = LeaveRequest::query()->where('employee_id', $employee->id)->whereIn('status', ['pending', 'approved', 'cancel_requested'])
                ->whereHas('leaveType', fn ($q) => $q->whereIn('code', $codes))
                ->where(fn ($q) => $q->whereDate('to_date', $from->copy()->subDay()->toDateString())->orWhereDate('from_date', $to->copy()->addDay()->toDateString()))->first();
            if ($next !== null) {
                throw new RuntimeException("{$type->name} cannot be taken next to {$next->leaveType?->name}.");
            }
        }
    }

    public function approvedOn(Employee $employee, Carbon $date): ?LeaveRequest
    {
        return LeaveRequest::query()
            ->with('leaveType')
            ->where('employee_id', $employee->id)
            ->whereIn('status', LeaveRequest::TAKEN)
            ->whereDate('from_date', '<=', $date->toDateString())
            ->whereDate('to_date', '>=', $date->toDateString())
            ->get()
            // HCM programme: hourly leave is not a leave day (attendance reads it through hourlyOn).
            ->first(fn (LeaveRequest $r) => ! in_array($r->sessionOn($date->toDateString()), [null, LeaveRequest::HOURS], true));
    }

    /**
     * HCM programme: hourly leave on a date (taken, or also pending), oldest first.
     *
     * @return Collection<int, LeaveRequest>
     */
    public function hourlyOn(Employee $employee, Carbon $date, bool $withPending = false): Collection
    {
        return LeaveRequest::query()->with('leaveType')
            ->where('employee_id', $employee->id)->where('from_session', LeaveRequest::HOURS)
            ->whereIn('status', $withPending ? LeaveRequest::ACTIVE : LeaveRequest::TAKEN)
            ->whereDate('from_date', $date->toDateString())
            ->orderBy('id')->get();
    }

    /** @return Collection<int, LeaveRequest> requests taken (approved) that overlap the range, oldest first */
    public function approvedBetween(Employee $employee, Carbon $from, Carbon $to): Collection
    {
        return LeaveRequest::query()
            ->with('leaveType')
            ->where('employee_id', $employee->id)
            ->whereIn('status', LeaveRequest::TAKEN)
            ->whereDate('from_date', '<=', $to->toDateString())
            ->whereDate('to_date', '>=', $from->toDateString())
            ->orderBy('id')
            ->get();
    }

    /** @return array<int, float> period => days */
    private function daysByPeriod(LeaveRequest $request): array
    {
        $byPeriod = [];

        foreach ($request->dates ?? [] as $d) {
            $period = $this->years->periodFor($d['date']);
            $byPeriod[$period] = round(($byPeriod[$period] ?? 0) + (float) $d['days'], 2);
        }

        return $byPeriod;
    }

    /** @return list<int> */
    private function periods(LeaveRequest $request): array
    {
        return array_keys($this->daysByPeriod($request));
    }

    /**
     * Balance check under the employee lock (see inline note on reservation vs approval).
     *
     * @param  list<array{date: string, days: float}>  $dates
     */
    private function assertBalance(Employee $employee, LeaveType $type, array $dates, array $rule, float $days, ?LeaveRequest $self = null): void
    {
        if ($type->category === 'unpaid') {
            return;
        }

        $byPeriod = [];
        foreach ($dates as $d) {
            $period = $this->years->periodFor($d['date']);
            $byPeriod[$period] = ($byPeriod[$period] ?? 0) + (float) $d['days'];
        }

        foreach ($byPeriod as $period => $wanted) {
            $balance = $this->balances->recompute($employee, $type, $period);
            // New requests are checked against closing minus everything pending (reservation); at approval
            // the request is checked against the committed closing balance only, so an earlier request is
            // not blocked by later pending ones.
            $available = $self !== null ? (float) $balance->closing : $balance->available();

            if ($available - $wanted < -(float) $rule['negative_balance_limit'] - 0.0001) {
                throw new RuntimeException($type->isHourly()
                    ? sprintf('Insufficient %s balance: %s available, %s requested.', $type->name, LeaveType::hoursLabel($available), LeaveType::hoursLabel($wanted))
                    : sprintf('Insufficient %s balance: %s available, %s requested.', $type->name, LeaveType::figure($available), LeaveType::figure($wanted)));
            }
        }
    }

    private function assertPending(LeaveRequest $request): void
    {
        if ($request->status !== 'pending') {
            throw new RuntimeException('This request has already been decided.');
        }
    }

    /** @param  list<array{date: string}>  $dates */
    private function assertNoOverlap(Employee $employee, array $dates): void
    {
        $wanted = array_column($dates, 'date');
        // HCM programme: hourly leave clashes with any leave day on its date, and with other hourly leave or short leave
        // only where the times meet. A day's leave still clashes with hourly leave on any of its dates.
        $hourly = ($dates[0]['session'] ?? null) === LeaveRequest::HOURS ? $dates[0] : null;

        $clash = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', LeaveRequest::ACTIVE)
            ->whereDate('from_date', '<=', max($wanted))
            ->whereDate('to_date', '>=', min($wanted))
            ->get()
            ->first(fn (LeaveRequest $r) => array_intersect($wanted, array_column($r->dates ?? [], 'date')) !== []
                && ! ($hourly !== null && $r->isHourly() && ! self::timesMeet($hourly, $r->hourlyEntry() ?? [])));

        if ($clash) {
            throw new RuntimeException('Leave already exists for '.implode(', ', array_intersect($wanted, array_column($clash->dates ?? [], 'date'))).($hourly !== null && $clash->isHourly() ? ' at that time.' : '.'));
        }
        if ($hourly === null) {
            return;
        }
        $short = TimeOfficeRequest::query()->where('employee_id', $employee->id)->where('type', 'short_leave')
            ->whereIn('status', ['pending', ...TimeOfficeRequest::EFFECTIVE])->whereDate('from_date', $hourly['date'])->get(['id', 'start_time', 'end_time']);
        foreach ($short as $request) {
            $times = ['start_time' => $request->start_time ? substr((string) $request->start_time, 0, 5) : null, 'end_time' => $request->end_time ? substr((string) $request->end_time, 0, 5) : null];
            if (self::timesMeet($hourly, array_filter($times))) {
                throw new RuntimeException('A short leave already covers that time.');
            }
        }
    }

    /**
     * Two time spans of one date meet; a span without times (hours only) meets everything. Times are "HH:MM"; a span
     * ending at or before its start runs past midnight (a night shift).
     *
     * @param  array{start_time?: string, end_time?: string}  $a
     * @param  array{start_time?: string, end_time?: string}  $b
     */
    private static function timesMeet(array $a, array $b): bool
    {
        if (! isset($a['start_time'], $a['end_time'], $b['start_time'], $b['end_time'])) {
            return true;
        }
        $span = function (array $s): array {
            [$from, $to] = [self::minuteOf($s['start_time']), self::minuteOf($s['end_time'])];

            return [$from, $to <= $from ? $to + 1440 : $to];
        };
        [$aFrom, $aTo] = $span($a);
        [$bFrom, $bTo] = $span($b);
        // A night span is compared on both sides of midnight.
        foreach ([0, 1440, -1440] as $shift) {
            if ($aFrom < $bTo + $shift && $bFrom + $shift < $aTo) {
                return true;
            }
        }

        return false;
    }

    /** Minutes after midnight of "HH:MM[:SS]". */
    private static function minuteOf(string $time): int
    {
        [$h, $m] = array_map('intval', array_pad(explode(':', $time), 2, '0'));

        return $h * 60 + $m;
    }

    /**
     * HCM programme: the one dated entry of hourly leave. The span lies within the employee's shift that day (its working
     * half on a half-day holiday); fixed unpaid shift breaks inside it are not counted; hours alone (no times) may not
     * exceed the shift's working time; the quantity is in quarter hours.
     *
     * @return array{date: string, session: string, days: float, minutes: int, start_time?: string, end_time?: string}
     */
    private function hourlyDay(Employee $employee, Carbon $from, Carbon $to, ?string $startTime, ?string $endTime, ?float $hours): array
    {
        if (! $from->equalTo($to)) {
            throw new RuntimeException('Hourly leave is for one day.');
        }
        $day = $from->format('d M Y');
        $resolved = app(ShiftResolver::class)->resolve($employee, $from->copy());
        $shift = $resolved['shift'];
        if ($shift === null || $resolved['weekly_off']) {
            throw new RuntimeException("There is no shift on {$day}.");
        }
        $holiday = app(HolidayResolver::class)->holidayOn($employee, $from->copy());
        $working = $holiday?->workingSession();
        if ($holiday !== null && $working === null) {
            throw new RuntimeException("{$day} is a holiday.");
        }
        $timed = filled($startTime) || filled($endTime);
        if (($timed && (blank($startTime) || blank($endTime))) || (! $timed && ! ((float) $hours > 0))) {
            throw new RuntimeException('Give the start and end time.');
        }
        [$start, $end] = $timed ? [self::clock((string) $startTime), self::clock((string) $endTime)] : [null, null];

        if ($shift->isFlexible()) {
            $limit = $working !== null ? intdiv((int) $shift->full_day_minutes, 2) : (int) $shift->full_day_minutes;
            $minutes = $timed ? self::minuteOf($end) - self::minuteOf($start) : (int) round((float) $hours * 60);
            if ($timed && $minutes <= 0) {
                throw new RuntimeException('The end time must be after the start time.');
            }
        } else {
            $shiftFrom = self::minuteOf((string) $shift->start_time);
            $shiftTo = self::minuteOf((string) $shift->end_time) + ($shift->crosses_midnight ? 1440 : 0);
            if ($working !== null) {
                $mid = $shiftFrom + intdiv($shiftTo - $shiftFrom, 2);
                [$shiftFrom, $shiftTo] = $working === 'first_half' ? [$shiftFrom, $mid] : [$mid, $shiftTo];
            }
            // Times after midnight belong to a night shift's second calendar day.
            $at = fn (string $t) => self::minuteOf($t) + ($shift->crosses_midnight && self::minuteOf($t) < self::minuteOf((string) $shift->start_time) ? 1440 : 0);
            $breaks = $shift->breaks()->where('is_paid', false)->whereNotNull('starts_at')->whereNotNull('ends_at')->get()
                ->map(fn ($b) => [$at((string) $b->starts_at), $at((string) $b->ends_at) + ($at((string) $b->ends_at) <= $at((string) $b->starts_at) ? 1440 : 0)]);
            $inBreaks = fn (int $a, int $b) => (int) $breaks->sum(fn (array $br) => max(0, min($b, $br[1]) - max($a, $br[0])));
            if ($timed) {
                [$s, $e] = [$at($start), $at($end)];
                if ($e <= $s) {
                    throw new RuntimeException('The end time must be after the start time.');
                }
                if ($s < $shiftFrom || $e > $shiftTo) {
                    throw new RuntimeException(sprintf('Choose times within your shift on %s (%s–%s).', $day, self::clockOf($shiftFrom), self::clockOf($shiftTo)));
                }
                $minutes = ($e - $s) - $inBreaks($s, $e);
                $limit = $minutes;
            } else {
                $minutes = (int) round((float) $hours * 60);
                $legacyBreak = $breaks->isEmpty() ? (int) ($working !== null ? intdiv($shift->unpaidBreakMinutes(), 2) : $shift->unpaidBreakMinutes()) : 0;
                $limit = ($shiftTo - $shiftFrom) - $inBreaks($shiftFrom, $shiftTo) - $legacyBreak;
            }
        }
        if ($minutes > $limit) {
            throw new RuntimeException('Hourly leave can be at most '.LeaveType::hoursLabel($limit / 60)." on {$day}.");
        }
        if ($minutes <= 0) {
            throw new RuntimeException('The selected time contains no working time.');
        }
        if ($minutes % 15 !== 0) {
            throw new RuntimeException('Hourly leave is taken in steps of 15 minutes.');
        }

        return ['date' => $from->toDateString(), 'session' => LeaveRequest::HOURS, 'days' => round($minutes / 60, 2), 'minutes' => $minutes]
            + ($timed ? ['start_time' => $start, 'end_time' => $end] : []);
    }

    private static function clockOf(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute % 1440, 60), $minute % 60);
    }

    /** "9:5", "09:05" or "09:05:00" as "09:05". */
    private static function clock(string $time): string
    {
        if (! preg_match('/^(\d{1,2}):(\d{1,2})(:\d{2})?$/', trim($time), $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            throw new RuntimeException('Give the start and end time.');
        }

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** @param  list<array{date: string}>  $dates */
    /** HP-1b: under leave.block_on_present_day, a full day of leave cannot fall on a day attendance shows as present. */
    private function assertNotPresent(Employee $employee, array $dates): void
    {
        if (! (bool) app(SettingsRepository::class)->get('leave.block_on_present_day', false)) {
            return;
        }
        $full = array_column(array_filter($dates, fn (array $d) => (float) $d['days'] >= 1.0 && ($d['session'] ?? 'full') !== LeaveRequest::HOURS), 'date');
        if ($full === []) {
            return;
        }
        $present = AttendanceRecord::query()->where('employee_id', $employee->id)->where('status', 'present')
            ->where(function ($q) use ($full) {
                foreach ($full as $day) {
                    $q->orWhereDate('date', $day);
                }
            })->value('date');
        if ($present !== null) {
            throw new RuntimeException('You were present on '.Carbon::parse($present)->format('d M Y').'; leave cannot be taken for that day.');
        }
    }

    private function assertLockedDays(Employee $employee, array $dates): void
    {
        // HP-1: with corrections after lock allowed, the locked day stays as paid and the change becomes an attendance arrear.
        if ((bool) app(SettingsRepository::class)->get('attendance.allow_corrections_after_lock', false)) {
            return;
        }

        $locked = AttendanceRecord::query()
            ->where('employee_id', $employee->id)->where('is_locked', true)
            ->whereIn('date', array_column($dates, 'date'))
            ->exists();

        if ($locked) {
            throw new RuntimeException('One or more of these days are locked for payroll.');
        }
        // HROne parity TX-3: days of a closed attendance month are refused the same way.
        $dates = array_column($dates, 'date');
        if ($dates !== []) {
            app(AttendanceMonthCloses::class)->assertOpen($employee, min($dates), max($dates), 'One or more of these days are in a closed attendance month.');
        }
    }

    private function reprocessAttendance(LeaveRequest $request): void
    {
        foreach ($request->dates ?? [] as $d) {
            if (Carbon::parse($d['date'])->lte(now())) {
                $this->attendance->process($request->employee, $d['date']);
            }
        }
    }
}
