<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Attendance\Services\AttendanceMonthPopulation;
use App\Domain\Attendance\Services\AttendanceOutput;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollEntryLine;
use App\Domain\Payroll\Models\PayrollRun;
use Carbon\CarbonImmutable;

/**
 * Owner, 2026-12-30: what a calculated month says, for Run payroll: where the money goes, why net pay moved from the last
 * closed month, what each department costs, the months before it, every person in it, and each time it was calculated.
 *
 * Read-only, inside the reader's access scope, from the run's own entries and lines: nothing is worked out again. The parts
 * of the split add up to the employer cost and the steps of the bridge to the net pay, to the paisa.
 */
final class PayrollRunStory
{
    /** Line codes of the statutory parts; any other deduction or employer contribution is "other". */
    private const PARTS = [
        'pf' => ['PF_EE', 'PF_ER', 'PF_ADMIN', 'VPF'],
        'esi' => ['ESI_EE', 'ESI_ER'],
        'tax' => ['TDS', 'PT'],
    ];

    public function __construct(private readonly PayrollRunReview $review) {}

    /** @return array{split: list<array{key: string, label: string, amount: float, share: float}>, cost: float, bridge: ?array<string, mixed>, departments: list<array<string, mixed>>, trend: list<array{label: string, net: float, current: bool}>, history: list<array<string, mixed>>} */
    public function of(PayrollRun $run): array
    {
        $run->loadMissing('period');
        $entries = $run->entries()->get(['id', 'employee_id', 'net_pay', 'employer_cost']);
        $previous = $this->review->previousRun($run);

        return $this->split($run, (float) $entries->sum('net_pay')) + [
            'bridge' => $previous === null ? null : $this->bridge($entries->pluck('net_pay', 'employee_id')->map(fn ($v) => (float) $v)->all(), $previous),
            'departments' => $this->departments($run, $entries),
            'trend' => $this->trend($run),
            'history' => $this->history($run),
        ];
    }

    /**
     * Everybody in the run with last closed month's net pay beside this month's.
     *
     * @return list<array{id: int, code: string, name: string, department: ?string, paid_days: float, lop_days: float, earnings: float, deductions: float, net: float, before: ?float, change: ?float, status: string, issue: ?string, tags: list<string>}>
     */
    public function people(PayrollRun $run): array
    {
        $run->loadMissing('period');
        $previous = $this->review->previousRun($run);
        $before = $previous === null ? [] : PayrollEntry::query()->where('payroll_run_id', $previous->id)->pluck('net_pay', 'employee_id')->map(fn ($v) => (float) $v)->all();
        $entries = $run->entries()->with(['employee.person'])->get(['id', 'employee_id', 'paid_days', 'lop_days', 'total_earnings', 'total_deductions', 'net_pay', 'status', 'exceptions']);
        $departments = $this->departmentOf($run, $entries->pluck('employee_id')->all());
        $added = PayrollAdjustment::query()->where('payroll_period_id', $run->payroll_period_id)->whereIn('status', ['approved', 'pending'])->pluck('employee_id')->flip()->all();

        return $entries->map(function (PayrollEntry $e) use ($before, $previous, $departments, $added) {
            $id = (int) $e->employee_id;
            $net = (float) $e->net_pay;
            $was = $before[$id] ?? null;
            $change = $was === null ? null : round($net - $was, 2);
            $tags = array_keys(array_filter([
                'issues' => $e->status !== 'ok',
                'changed' => $change !== null && PayrollRunReview::unusual($was, $change),
                'new' => $previous !== null && $was === null,
                'lop' => (float) $e->lop_days > 0,
                'added' => isset($added[$id]),
            ]));

            return ['id' => (int) $e->id, 'code' => (string) $e->employee?->employee_code, 'name' => (string) ($e->employee?->person?->full_name ?? ''), 'department' => $departments[$id] ?? null,
                'paid_days' => (float) $e->paid_days, 'lop_days' => (float) $e->lop_days, 'earnings' => (float) $e->total_earnings, 'deductions' => (float) $e->total_deductions,
                'net' => $net, 'before' => $was, 'change' => $change, 'status' => (string) $e->status, 'issue' => ($e->exceptions[0]['message'] ?? null), 'tags' => $tags];
        })->sortBy([fn (array $a, array $b) => abs($b['change'] ?? 0) <=> abs($a['change'] ?? 0), fn (array $a, array $b) => strnatcasecmp($a['code'], $b['code'])])->values()->all();
    }

    /**
     * The days of the pay month: how many of the people employed on each day have it processed.
     *
     * @return list<array{date: string, label: string, day: string, done: int, people: int, state: string}> state: done | part | none | ahead
     */
    public function attendanceDays(int $companyId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $people = app(AttendanceMonthPopulation::class)->filtered($companyId, $start, $end, []);
        $people = collect($people)->map(fn (Employee $e) => [(int) $e->id, $e->joining_date?->toDateString() ?? '', $e->exit_date?->toDateString() ?? '9999-12-31']);
        $done = [];
        foreach (app(AttendanceOutput::class)->processedDates($people->pluck(0)->all(), $start->toDateString(), $end->toDateString()) as $dates) {
            foreach ($dates as $date) {
                $done[$date] = ($done[$date] ?? 0) + 1;
            }
        }
        $days = [];
        $today = today()->toDateString();
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $count = $people->filter(fn (array $p) => $p[1] <= $date && $p[2] >= $date)->count();
            $have = min($count, $done[$date] ?? 0);
            $days[] = ['date' => $date, 'label' => $day->format('D j M'), 'day' => $day->format('j'), 'done' => $have, 'people' => $count,
                'state' => match (true) {
                    $count > 0 && $have === $count => 'done', $have > 0 => 'part', $date >= $today, $count === 0 => 'ahead', default => 'none'
                }];
        }

        return $days;
    }

    /** @return array{split: list<array{key: string, label: string, amount: float, share: float}>, cost: float} where the money goes, alone */
    public function money(PayrollRun $run): array
    {
        return $this->split($run, (float) $run->entries()->sum('net_pay'));
    }

    // --- Parts --------------------------------------------------------------------------------------------------------

    /** @return array{split: list<array{key: string, label: string, amount: float, share: float}>, cost: float} */
    private function split(PayrollRun $run, float $net): array
    {
        $lines = PayrollEntryLine::query()->whereIn('payroll_entry_id', $run->entries()->select('id'))->whereIn('type', ['deduction', 'employer_contribution'])
            ->toBase()->selectRaw('type, code, sum(amount) as amount')->groupBy('type', 'code')->get();
        $parts = ['net' => $net, 'tax' => 0.0, 'pf' => 0.0, 'esi' => 0.0, 'deductions' => 0.0, 'employer' => 0.0];
        foreach ($lines as $line) {
            $key = collect(self::PARTS)->search(fn (array $codes) => in_array($line->code, $codes, true));
            $parts[$key ?: ($line->type === 'deduction' ? 'deductions' : 'employer')] += (float) $line->amount;
        }
        $labels = ['net' => 'Paid to employees', 'tax' => 'TDS and professional tax', 'pf' => 'Provident fund', 'esi' => 'ESI', 'deductions' => 'Other deductions', 'employer' => 'Other employer cost'];
        $cost = round(array_sum($parts), 2);
        $split = [];
        foreach ($parts as $key => $amount) {
            if (round($amount, 2) != 0.0) {
                $split[] = ['key' => $key, 'label' => $labels[$key], 'amount' => round($amount, 2), 'share' => $cost > 0 ? round(max(0, $amount) / $cost * 100, 1) : 0.0];
            }
        }

        return ['split' => $split, 'cost' => $cost];
    }

    /**
     * Last closed month's net pay, what moved it, and this month's.
     *
     * @param  array<int, float>  $now  employee id => net pay
     * @return array{from: array{label: string, amount: float}, to: float, steps: list<array{key: string, label: string, people: int, amount: float}>}
     */
    private function bridge(array $now, PayrollRun $previous): array
    {
        $before = PayrollEntry::query()->where('payroll_run_id', $previous->id)->pluck('net_pay', 'employee_id')->map(fn ($v) => (float) $v)->all();
        $steps = ['joined' => [0, 0.0], 'up' => [0, 0.0], 'down' => [0, 0.0], 'left' => [0, 0.0]];
        $add = function (string $key, float $amount) use (&$steps): void {
            $steps[$key] = [$steps[$key][0] + 1, $steps[$key][1] + $amount];
        };
        foreach ($now as $id => $net) {
            $delta = round($net - ($before[$id] ?? 0.0), 2);
            if (! array_key_exists($id, $before)) {
                $add('joined', $net);
            } elseif ($delta != 0.0) {
                $add($delta > 0 ? 'up' : 'down', $delta);
            }
        }
        foreach (array_diff_key($before, $now) as $net) {
            $add('left', -$net);
        }
        $labels = ['joined' => 'New this month', 'up' => 'Paid more', 'down' => 'Paid less', 'left' => 'No longer paid'];

        return ['from' => ['label' => $previous->period->label(), 'amount' => round(array_sum($before), 2)], 'to' => round(array_sum($now), 2),
            'steps' => collect($steps)->filter(fn (array $s) => $s[0] > 0)->map(fn (array $s, string $key) => ['key' => $key, 'label' => $labels[$key], 'people' => $s[0], 'amount' => round($s[1], 2)])->values()->all()];
    }

    /** @return list<array{label: string, people: int, net: float, cost: float, share: float}> the costliest first */
    private function departments(PayrollRun $run, $entries): array
    {
        $of = $this->departmentOf($run, $entries->pluck('employee_id')->all());
        $groups = $entries->groupBy(fn (PayrollEntry $e) => $of[(int) $e->employee_id] ?? 'No department')
            ->map(fn ($rows, $label) => ['label' => (string) $label, 'people' => $rows->count(), 'net' => round((float) $rows->sum('net_pay'), 2), 'cost' => round((float) $rows->sum('employer_cost'), 2)])
            ->sortByDesc('cost')->values();
        $most = (float) ($groups->max('cost') ?? 0);

        return $groups->map(fn (array $g) => $g + ['share' => $most > 0 ? round(max(0, $g['cost']) / $most * 100, 1) : 0.0])->all();
    }

    /** @return array<int, ?string> employee id => department at the end of the pay period */
    private function departmentOf(PayrollRun $run, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            EmployeePosition::query()->whereIn('employee_id', $chunk)->where('company_id', $run->company_id)->where('effective_from', '<=', $run->period->end_date->toDateString().' 23:59:59')
                ->with('department')->orderBy('effective_from')->orderBy('id')->get()
                ->each(function (EmployeePosition $p) use (&$out) {
                    $out[(int) $p->employee_id] = $p->department?->name;
                });
        }

        return $out;
    }

    /** @return list<array{label: string, net: float, current: bool}> up to five closed months and this one */
    private function trend(PayrollRun $run): array
    {
        $months = $this->review->earlierRuns($run)->take(5)->reverse()->map(fn (PayrollRun $r) => ['label' => $r->period->label(), 'net' => (float) $r->total('net'), 'current' => false])->values()->all();

        return [...$months, ['label' => $run->period->label(), 'net' => (float) $run->total('net'), 'current' => true]];
    }

    /** @return list<array{when: mixed, by: string, net: float, employees: int, change: ?float}> each calculation, the latest first */
    private function history(PayrollRun $run): array
    {
        $events = AuditEvent::query()->where('entity_type', PayrollRun::class)->where('entity_id', (string) $run->id)->where('action', AuditAction::PayrollCalculated->value)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(7)->get();
        $rows = [];
        foreach ($events as $i => $event) {
            $net = (float) ($event->metadata['net'] ?? 0);
            $before = $events[$i + 1] ?? null;
            $rows[] = ['when' => $event->occurred_at, 'by' => $event->actor_name ?? 'System', 'net' => $net, 'employees' => (int) ($event->metadata['employees'] ?? 0),
                'change' => $before === null ? null : round($net - (float) ($before->metadata['net'] ?? 0), 2)];
        }

        return array_slice($rows, 0, 6);
    }
}
