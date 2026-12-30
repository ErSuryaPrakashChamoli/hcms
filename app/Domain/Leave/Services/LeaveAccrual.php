<?php

namespace App\Domain\Leave\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Leave\Events\LeaveEvent;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Support\Carbon;

/**
 * Accrual, carry-forward and lapse (§25). Idempotent through accrual keys, so the daily command
 * can run any number of times and back-fill missed months.
 */
final class LeaveAccrual
{
    public function __construct(
        private readonly LeaveEntitlements $entitlements,
        private readonly LeaveBalances $balances,
        private readonly LeaveYear $years,
        private readonly AuditRecorder $audit,
    ) {}

    /** Credit everything due up to $asOf for this employee. Returns the number of ledger entries written. */
    public function accrue(Employee $employee, Carbon|string|null $asOf = null): int
    {
        $asOf = Carbon::parse($asOf ?? now())->startOfDay();
        $period = $this->years->periodFor($asOf);
        $periodStart = $this->years->start($period);
        $joined = $employee->joining_date?->copy()->startOfDay();
        $written = 0;

        if ($joined === null || $joined->gt($asOf)) {
            return 0;
        }

        // The newest opening balance of the leave year per leave type: credits it covers are not posted.
        $openings = LeaveLedgerEntry::query()->where('employee_id', $employee->id)->where('period_year', $period)->where('type', 'opening')
            ->orderBy('id')->toBase()->get(['id', 'leave_type_id', 'entry_date', 'accrual_key'])->keyBy('leave_type_id');

        foreach ($this->entitlements->for($employee, $asOf) as $code => $rule) {
            $type = LeaveType::query()->where('code', $code)->where('status', 'active')->first();

            if ($type === null || (float) $rule['days'] <= 0) {
                continue;
            }
            $rule['opening'] = $openings->get($type->id);

            $written += match ($rule['accrual_frequency']) {
                'monthly' => $this->periodic($employee, $type, $rule, $period, $periodStart, $joined, $asOf, 12),
                'quarterly' => $this->periodic($employee, $type, $rule, $period, $periodStart, $joined, $asOf, 4),
                'half_yearly' => $this->periodic($employee, $type, $rule, $period, $periodStart, $joined, $asOf, 2),
                default => $this->annual($employee, $type, $rule, $period, $periodStart, $joined),
            };
        }

        return $written;
    }

    /**
     * "Correct joining date" (JoiningDateCorrections): the leave year's credits as the policy gives them from the corrected
     * date. $employee carries the new date; $old is the one the credits on file were worked out from. Credits not on file yet
     * are posted as accrue() posts them; those on file are brought to the new figure by one entry per leave type, never
     * edited. A leave type whose credits are not what the policy gave (`check`: changed by hand, another policy, capped) is
     * left for HR. Credits an opening balance covers stay as they are. Without $write nothing is posted (the preview).
     *
     * @return list<array{code: string, name: string, days: float, check: bool}> only the leave types that change
     */
    public function joiningMoved(Employee $employee, Carbon $old, bool $write = false, ?string $reason = null): array
    {
        $asOf = now()->startOfDay();
        $period = $this->years->periodFor($asOf);
        $start = $this->years->start($period);
        $new = $employee->joining_date->copy()->startOfDay();
        $old = $old->copy()->startOfDay();
        $prefix = "joined-{$period}-";
        $changes = [];

        foreach ($this->entitlements->for($employee, $asOf) as $code => $rule) {
            $type = LeaveType::query()->where('code', $code)->where('status', 'active')->first();
            if ($type === null || (float) $rule['days'] <= 0) {
                continue;
            }
            $slices = ['monthly' => 12, 'quarterly' => 4, 'half_yearly' => 2][$rule['accrual_frequency']] ?? null;
            $plan = fn (Carbon $joined): array => match (true) {
                $joined->gt($asOf) => [],
                $slices !== null => $this->periodicPlan($rule, $period, $start, $joined, $asOf, $slices),
                default => $this->annualPlan($rule, $period, $start, $joined),
            };
            [$before, $after] = [$plan($old), $plan($new)];

            $entries = LeaveLedgerEntry::query()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->where('period_year', $period)
                ->orderBy('id')->toBase()->get(OpeningBalances::COLUMNS);
            ['opening' => $opening, 'current' => $current] = OpeningBalances::split($entries);
            $keys = array_keys($before + $after);
            $posted = $current->where('type', 'accrual')->whereIn('accrual_key', $keys);
            $onFile = $posted->pluck('accrual_key')->all();
            $sum = fn (array $slices): float => round(array_sum(array_column(array_intersect_key($slices, array_flip($onFile)), 'days')), 2);
            $given = round((float) $posted->sum(fn (object $e) => (float) $e->days)
                + (float) $current->where('type', 'accrual')->filter(fn (object $e) => str_starts_with((string) $e->accrual_key, $prefix) || ($slices !== null && str_starts_with((string) $e->accrual_key, "rounding-{$slices}-{$period}")))->sum(fn (object $e) => (float) $e->days), 2);

            $correction = 0.0;
            $check = false;
            if (abs($sum($after) - $sum($before)) >= 0.005) {
                $check = abs($given - $sum($before)) >= 0.005;
                $correction = $check ? 0.0 : round($sum($after) - $given, 2);
            }
            $cap = (float) ($rule['credit_cap'] ?? 0);
            $room = $cap > 0 ? max(0.0, $cap - (float) $this->balances->balance($employee, $type, $period)->available()) : null;
            if ($room !== null && $correction > 0) {
                $correction = min($correction, $room);
            }
            $known = $entries->pluck('accrual_key')->filter()->all();
            $fresh = round(array_sum(array_map(fn (string $key) => in_array($key, $known, true) || ($opening !== null && OpeningBalances::covers($opening, $after[$key]['date'])) ? 0.0 : $after[$key]['days'], array_keys($after))), 2);
            if ($room !== null) {
                $fresh = min($fresh, max(0.0, $room - max(0.0, $correction)));
            }

            if ($write && abs($correction) >= 0.005) {
                $key = $prefix.($entries->filter(fn (object $e) => str_starts_with((string) $e->accrual_key, $prefix))->count() + 1);
                $entry = $this->balances->post($employee, $type, $period, 'accrual', $correction, null, 'Joining date corrected: '.$old->format('j M Y').' to '.$new->format('j M Y'), $key, $asOf->toDateString());
                if ($entry !== null) {
                    $this->audit->record(AuditAction::LeaveBalanceAdjusted, 'leave', $entry, changes: [['field' => "{$type->code} credited ({$period})", 'before' => self::figure($given), 'after' => self::figure($given + $correction)]],
                        reason: $reason, entityLabel: $employee->auditLabel().' · '.$type->code, metadata: ['employee_id' => $employee->id, 'entry_type' => 'accrual', 'correction' => 'joining_date']);
                }
            }
            $days = round($correction + $fresh, 2);
            if ($check || abs($days) >= 0.005) {
                $changes[] = ['code' => (string) $type->code, 'name' => (string) $type->name, 'days' => $days, 'check' => $check];
            }
        }
        if ($write) {
            $this->accrue($employee, $asOf);
        }

        return $changes;
    }

    /**
     * Close $period for the employee: carry forward up to the limit, lapse the rest. HROne parity TX-8a: $codes limits
     * the close to those leave types (the "Carry forward leaves" screen); null closes every type, as always.
     *
     * @param  list<string>|null  $codes
     */
    public function closeYear(Employee $employee, int $period, ?array $codes = null): int
    {
        $written = 0;
        $nextStart = $this->years->start($period + 1);

        foreach ($this->yearEnd($employee, $period, $codes) as ['type' => $type, 'carry' => $carry, 'lapse' => $lapse]) {
            if ($carry > 0 && ($entry = $this->balances->post($employee, $type, $period + 1, 'carry_forward', $carry, null, "Carried forward from {$period}", "cf-{$period}", $nextStart->toDateString()))) {
                $written++;
                $this->audit->record(AuditAction::LeaveCarriedForward, 'leave', $entry, reason: "Year-end {$period}", metadata: ['employee_id' => $employee->id, 'leave_type' => $type->code, 'days' => $carry]);
                LeaveEvent::dispatch('leave.carried_forward', $employee, $entry, ['leave_type' => $type->code, 'days' => $carry, 'period' => $period + 1]);
            }

            if ($lapse > 0 && ($entry = $this->balances->post($employee, $type, $period, 'lapse', -$lapse, null, "Lapsed at end of {$period}", "lapse-{$period}", $this->years->end($period)->toDateString()))) {
                $written++;
                $this->audit->record(AuditAction::LeaveExpired, 'leave', $entry, reason: "Year-end {$period}", metadata: ['employee_id' => $employee->id, 'leave_type' => $type->code, 'days' => $lapse, 'kind' => 'lapse']);
            }
        }

        return $written;
    }

    /**
     * The year-end calculation closeYear() posts and the HROne parity TX-8a "Carry forward leaves" preview shows — one
     * calculation for both: for each leave type of the employee's leave policy on the last day of the year (only $codes
     * when given) with a positive closing balance, the closing balance, the days carried into the next year (all of it,
     * none, or up to the limit — TO-7) and the days that lapse. A generator, so the year close posts each type before
     * reading the next, exactly as it always has.
     *
     * $read carries what the preview read beforehand for many employees at once, so nothing is written: `rules` (the
     * entitlements of the employee's leave policy on the last day of the year), `closings` (leave type id => closing
     * balance, from LeaveBalances::closings — the formula recompute() saves) and `types` (code => leave type). Without it
     * the policy is resolved and each balance recomputed here, as the year close always did.
     *
     * @param  list<string>|null  $codes
     * @param  array{rules?: array<string, array<string, mixed>>, closings?: array<int, float>, types?: array<string, LeaveType>}|null  $read
     * @return \Generator<int, array{type: LeaveType, closing: float, carry: float, lapse: float, mode: string, limit: float}>
     */
    public function yearEnd(Employee $employee, int $period, ?array $codes = null, ?array $read = null): \Generator
    {
        $rules = $read['rules'] ?? $this->entitlements->for($employee, $this->years->end($period));

        foreach ($rules as $code => $rule) {
            $code = (string) $code;
            if ($codes !== null && ! in_array($code, $codes, true)) {
                continue;
            }

            $type = $read === null ? LeaveType::query()->where('code', $code)->first() : ($read['types'][$code] ?? null);

            if ($type === null) {
                continue;
            }

            $closing = $read === null ? (float) $this->balances->recompute($employee, $type, $period)->closing : (float) ($read['closings'][$type->id] ?? 0.0);

            if ($closing <= 0) {
                continue;
            }

            // HROne setup parity (TO-7): carry all, none, or up to the limit.
            $mode = (string) ($rule['carry_forward_mode'] ?? 'specific');
            $carry = match ($mode) {
                'all' => $closing, 'zero' => 0.0, default => min($closing, (float) $rule['carry_forward_limit']),
            };

            yield ['type' => $type, 'closing' => $closing, 'carry' => $carry, 'lapse' => $closing - $carry, 'mode' => $mode, 'limit' => (float) $rule['carry_forward_limit']];
        }
    }

    /**
     * Carried-forward days not used within `carry_forward_expiry_months` of the period start expire
     * (ledger entry "expiry", idempotent per period). Usage is consumed from carried days first.
     */
    public function expireCarryForward(Employee $employee, Carbon|string|null $asOf = null): int
    {
        $asOf = Carbon::parse($asOf ?? now())->startOfDay();
        $period = $this->years->periodFor($asOf);
        $written = 0;

        foreach ($this->entitlements->for($employee, $asOf) as $code => $rule) {
            $months = (int) ($rule['carry_forward_expiry_months'] ?? 0);
            if ($months <= 0) {
                continue;
            }
            $expiresOn = $this->years->start($period)->addMonths($months);
            if ($asOf->lt($expiresOn)) {
                continue;
            }
            $type = LeaveType::query()->where('code', $code)->first();
            if ($type === null) {
                continue;
            }

            // Carried days an opening balance replaced are part of that balance, and do not expire on their own.
            $entries = OpeningBalances::split(LeaveLedgerEntry::query()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->where('period_year', $period)
                ->toBase()->get(OpeningBalances::COLUMNS))['current'];
            $carried = (float) $entries->where('type', 'carry_forward')->sum(fn (object $e) => (float) $e->days);
            $usedBefore = -(float) $entries->whereIn('type', ['usage', 'reversal', 'encashment'])->filter(fn (object $e) => substr((string) $e->entry_date, 0, 10) < $expiresOn->toDateString())->sum(fn (object $e) => (float) $e->days);
            $expire = round(max(0, $carried - max(0, $usedBefore)), 2);

            if ($expire > 0 && ($entry = $this->balances->post($employee, $type, $period, 'expiry', -$expire, null, "Carried-forward days expired after {$months} month(s)", "cfexp-{$period}", $expiresOn->toDateString()))) {
                $written++;
                $this->audit->record(AuditAction::LeaveExpired, 'leave', $entry, reason: 'Carry-forward expiry', metadata: ['employee_id' => $employee->id, 'leave_type' => $type->code, 'days' => $expire, 'kind' => 'expiry']);
                LeaveEvent::dispatch('leave.expired', $employee, $entry, ['leave_type' => $type->code, 'days' => $expire, 'period' => $period]);
            }
        }

        return $written;
    }

    private function annual(Employee $employee, LeaveType $type, array $rule, int $period, Carbon $periodStart, Carbon $joined): int
    {
        $written = 0;
        foreach ($this->annualPlan($rule, $period, $periodStart, $joined) as $key => $slice) {
            $written += $this->credit($employee, $type, $period, $slice['days'], $key, $slice['date'], 'Annual credit', $rule);
        }

        return $written;
    }

    /** @return array<string, array{days: float, date: Carbon}> accrual key => the year's one credit */
    private function annualPlan(array $rule, int $period, Carbon $periodStart, Carbon $joined): array
    {
        $days = (float) $rule['days'];
        $start = $joined->gt($periodStart) ? $joined : $periodStart;

        $proration = $rule['prorate_on_join'] ? ($rule['proration'] ?? 'monthly') : 'none';

        if ($proration !== 'none' && $joined->gt($periodStart)) {
            if ($proration === 'daily') {
                $periodEnd = $this->years->end($period)->startOfDay();
                $total = (int) $periodStart->diffInDays($periodEnd) + 1;
                $remaining = (int) $joined->diffInDays($periodEnd) + 1;
                $days = round($days * max(0, $remaining) / $total, 2);
            } else {
                // Remaining whole months including the joining month.
                $remainingMonths = 12 - (int) $periodStart->diffInMonths($joined->copy()->startOfMonth());
                $days = round($days * max(0, $remainingMonths) / 12, 2);
            }
        }

        return ["annual-{$period}" => ['days' => self::rounded($days, $rule), 'date' => $start]];
    }

    /**
     * Monthly, quarterly or half-yearly credits, exactly the year's figure shared out (owner, 2026-12-18: 15 a year is 1.25
     * a month and shows as 1.25). The policy's rounding is for a credit made once a year: rounding every month turned 1.25
     * into 1.5 and 15 a year into 18. A figure that does not divide (10 a year) still adds up to the year: each slice is
     * what is due to its end less what was due before it, to two places. Months credited rounded are put right once (correct()).
     */
    private function periodic(Employee $employee, LeaveType $type, array $rule, int $period, Carbon $periodStart, Carbon $joined, Carbon $asOf, int $slices): int
    {
        $plan = $this->periodicPlan($rule, $period, $periodStart, $joined, $asOf, $slices);
        $written = $this->correct($employee, $type, $period, $rule, $plan, $asOf, "rounding-{$slices}-{$period}");
        foreach ($plan as $key => $slice) {
            $written += $this->credit($employee, $type, $period, $slice['days'], $key, $slice['date'], 'Periodic accrual', $rule);
        }

        return $written;
    }

    /** @return array<string, array{days: float, old: float, date: Carbon}> accrual key => the slice due by $asOf */
    private function periodicPlan(array $rule, int $period, Carbon $periodStart, Carbon $joined, Carbon $asOf, int $slices): array
    {
        $perSlice = (float) $rule['days'] / $slices;
        $months = intdiv(12, $slices);
        $joiner = (string) ($rule['joiner_credit'] ?? 'full');
        $due = 0.0;
        $plan = [];

        for ($i = 0; $i < $slices; $i++) {
            $sliceStart = $periodStart->copy()->addMonths($i * $months);

            if ($sliceStart->gt($asOf)) {
                break;
            }

            $sliceEnd = $sliceStart->copy()->addMonths($months)->subDay();
            if ($joined->gt($sliceEnd)) {
                continue; // joined after this slice ended
            }

            // The slice the employee joined in follows the policy's joiner rule (full credit unless configured).
            $joins = $joined->gt($sliceStart);
            $share = $joins ? $this->joinerShare($perSlice, $joiner, $joined, $sliceStart, $sliceEnd) : $perSlice;
            $before = round($due, 2);
            $due += $share;
            $oldShare = $joins ? $this->joinerShare(round($perSlice, 2), $joiner, $joined, $sliceStart, $sliceEnd) : round($perSlice, 2);
            $plan["{$slices}-{$period}-{$i}"] = ['days' => round(round($due, 2) - $before, 2), 'old' => self::rounded($oldShare, $rule), 'date' => $sliceStart->max($joined)];
        }

        return $plan;
    }

    /**
     * Once per leave year and leave type: credits posted before 2026-12-18, when a rounding policy rounded every slice,
     * brought to what the policy gives to date. Only when every slice on file is what that old way gave under the policy
     * as it stands (so a changed policy, a capped credit or a hand-made change is never "corrected"), and only the slices
     * the balance is made of (not those an opening balance replaced). An addition is left out where the policy caps the balance.
     *
     * @param  array<string, array{days: float, old: float, date: Carbon}>  $plan  accrual key => the slice
     */
    private function correct(Employee $employee, LeaveType $type, int $period, array $rule, array $plan, Carbon $asOf, string $key): int
    {
        if (! in_array($rule['credit_round_off'] ?? 'none', ['half', 'whole'], true) || $plan === []) {
            return 0;
        }
        $entries = LeaveLedgerEntry::query()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->where('period_year', $period)
            ->toBase()->get(OpeningBalances::COLUMNS);
        $current = OpeningBalances::split($entries)['current'];
        $isCorrection = fn (object $entry) => str_starts_with((string) $entry->accrual_key, $key);
        if ($current->contains($isCorrection)) {
            return 0;
        }
        $key .= ($earlier = $entries->filter($isCorrection)->count()) > 0 ? '-'.($earlier + 1) : '';
        $posted = $current->where('type', 'accrual')->whereIn('accrual_key', array_keys($plan))
            ->pluck('days', 'accrual_key')->map(fn ($days) => (float) $days)->all();
        if ($posted === []) {
            return 0;
        }
        foreach ($posted as $slice => $days) {
            if (abs($days - $plan[$slice]['old']) >= 0.005) {
                return 0;
            }
        }
        $given = round(array_sum($posted), 2);
        $due = round(array_sum(array_map(fn (string $slice) => $plan[$slice]['days'], array_keys($posted))), 2);
        $change = round($due - $given, 2);
        if (abs($change) < 0.01 || ($change > 0 && (float) ($rule['credit_cap'] ?? 0) > 0)) {
            return 0;
        }

        $note = sprintf('Correction: %s credited with every month rounded; the policy gives %s to date', self::figure($given), self::figure($due));
        $entry = $this->balances->post($employee, $type, $period, 'accrual', $change, null, $note, $key, $asOf->toDateString());
        if ($entry === null) {
            return 0;
        }
        $this->audit->record(AuditAction::LeaveBalanceAdjusted, 'leave', $entry, changes: [['field' => "{$type->code} credited ({$period})", 'before' => self::figure($given), 'after' => self::figure($due)]],
            reason: $note, entityLabel: $employee->auditLabel().' · '.$type->code, metadata: ['employee_id' => $employee->id, 'entry_type' => 'accrual', 'correction' => 'rounding']);

        return 1;
    }

    /** A credit rounded as the policy says (half or whole days), else to two places. */
    private static function rounded(float $days, array $rule): float
    {
        return match ($rule['credit_round_off'] ?? 'none') {
            'half' => round($days * 2) / 2, 'whole' => round($days), default => round($days, 2),
        };
    }

    private static function figure(float $days): string
    {
        return rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
    }

    /**
     * HROne parity CF-09: the credit for the slice an employee joins in. Rule of 15 looks at the day of the month of
     * joining (on or before the 15th: everything); proportionate shares the slice by the days left in it.
     */
    private function joinerShare(float $perSlice, string $rule, Carbon $joined, Carbon $sliceStart, Carbon $sliceEnd): float
    {
        return match ($rule) {
            'rule_of_15' => $joined->day <= 15 ? $perSlice : 0.0,
            'rule_of_15_half' => $joined->day <= 15 ? $perSlice : round($perSlice / 2, 2),
            'exclude' => 0.0,
            'proportionate' => round($perSlice * ((int) $joined->diffInDays($sliceEnd) + 1) / ((int) $sliceStart->diffInDays($sliceEnd) + 1), 2),
            default => $perSlice,
        };
    }

    /**
     * @param  array<string, mixed>  $rule  HROne setup parity (TO-7): never beyond the balance cap (the caller rounds).
     *                                      `opening`: the leave year's newest opening balance; a credit it already
     *                                      covers is not posted (OpeningBalances::covers).
     */
    private function credit(Employee $employee, LeaveType $type, int $period, float $days, string $key, Carbon $date, string $note, array $rule = []): int
    {
        if (isset($rule['opening']) && OpeningBalances::covers($rule['opening'], $date)) {
            return 0;
        }
        $cap = (float) ($rule['credit_cap'] ?? 0);
        if ($cap > 0 && LeaveLedgerEntry::query()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->where('accrual_key', $key)->doesntExist()) {
            $days = min($days, max(0, $cap - (float) $this->balances->balance($employee, $type, $period)->available()));
        }
        if ($days <= 0) {
            return 0;
        }

        $entry = $this->balances->post($employee, $type, $period, 'accrual', $days, null, $note, $key, $date->toDateString());

        if ($entry !== null) {
            LeaveEvent::dispatch('leave.accrued', $employee, $entry, ['leave_type' => $type->code, 'days' => $days, 'period' => $period]);
        }

        return $entry ? 1 : 0;
    }
}
