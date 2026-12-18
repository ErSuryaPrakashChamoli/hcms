<?php

namespace App\Domain\Leave\Services;

use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;

/**
 * Owner, 2026-12-18 ("keep a check on leave balance credit and debit"): what a balance row is made of — the employee's
 * policy rule for the leave type, then every ledger entry of the leave year in order with what it added or took off and
 * the balance after it, who posted it and why. It starts at the newest opening balance; what that replaced is listed
 * apart ("earlier"). Read only; Leave → Transactions lists the same entries across employees.
 */
final class LeaveBalanceHistory
{
    /** Ledger entry type => what it is called on screen. */
    private const MOVEMENTS = [
        'opening' => 'Opening balance', 'carry_forward' => 'Carried forward', 'accrual' => 'Credit', 'comp_off_credit' => 'Comp-off credit',
        'adjustment' => 'Adjustment', 'usage' => 'Leave taken', 'reversal' => 'Leave given back', 'encashment' => 'Encashed',
        'lapse' => 'Lapsed', 'expiry' => 'Expired',
    ];

    private const FREQUENCIES = ['monthly' => 'monthly', 'quarterly' => 'every quarter', 'half_yearly' => 'every half year', 'annual' => 'at the start of the year'];

    private const ROUNDING = ['half' => ', rounded to half days', 'whole' => ', rounded to whole days'];

    public function __construct(private readonly LeaveEntitlements $entitlements, private readonly LeaveYear $years) {}

    /**
     * @return array{policy: string, unit: string, entries: list<array{date: string, movement: string, change: float, balance: ?float, note: ?string, by: ?string}>, earlier: list<array{date: string, movement: string, change: float, balance: ?float, note: ?string, by: ?string}>, totals: array<string, float>}
     */
    public function of(LeaveBalance $balance): array
    {
        $balance->loadMissing(['employee.person', 'leaveType']);
        $employee = $balance->employee;
        $type = $balance->leaveType;
        $unit = $type->isHourly() ? 'hours' : 'days';

        $split = OpeningBalances::split(LeaveLedgerEntry::query()->with('creator')
            ->where('employee_id', $balance->employee_id)->where('leave_type_id', $balance->leave_type_id)->where('period_year', $balance->period_year)
            ->orderBy('entry_date')->orderBy('id')->get());
        $row = fn (LeaveLedgerEntry $entry, ?float $after) => ['date' => $entry->entry_date?->format('d M Y') ?? '', 'movement' => $this->movement($entry->type, (float) $entry->days),
            'change' => (float) $entry->days, 'balance' => $after, 'note' => $entry->note, 'by' => $entry->creator?->name];
        // The opening balance first: what was posted the same day came on top of it.
        $current = $split['opening'] === null ? $split['current']
            : ($split['earlier']->isEmpty() ? $split['current'] : collect([$split['opening']])->concat($split['current']->where('id', '!=', $split['opening']->id)));
        $running = 0.0;
        $entries = $current->map(function (LeaveLedgerEntry $entry) use (&$running, $row) {
            $running = round($running + (float) $entry->days, 2);

            return $row($entry, $running);
        })->values()->all();

        $on = min(now()->toDateString(), $this->years->end($balance->period_year)->toDateString());
        $version = $this->entitlements->policyFor($employee, $on);
        $rule = $this->entitlements->fromVersion($version)[$type->code] ?? null;
        $name = $version?->policy?->name ?? 'Leave policy';
        $policy = match (true) {
            $version === null => 'No leave policy applies: nothing is credited.',
            $rule === null || (float) $rule['days'] <= 0 => "{$name}: {$type->name} is not credited.",
            default => sprintf('%s: %s %s a year, credited %s%s.', $name, self::figure((float) $rule['days']), $unit,
                self::FREQUENCIES[$rule['accrual_frequency']] ?? self::FREQUENCIES['annual'], self::rate($rule)),
        };

        return ['policy' => $policy, 'unit' => $unit, 'entries' => $entries, 'earlier' => $split['earlier']->map(fn (LeaveLedgerEntry $entry) => $row($entry, null))->values()->all(), 'totals' => [
            'credited' => round(array_sum(array_map(fn (array $e) => max(0.0, $e['change']), $entries)), 2),
            'taken off' => round(array_sum(array_map(fn (array $e) => min(0.0, $e['change']), $entries)), 2),
            'balance' => $running,
        ]];
    }

    /** " (1.25 a month)", or the rounding of a credit made once a year. */
    private static function rate(array $rule): string
    {
        [$slices, $each] = match ($rule['accrual_frequency']) {
            'monthly' => [12, 'a month'], 'quarterly' => [4, 'a quarter'], 'half_yearly' => [2, 'a half year'], default => [1, ''],
        };

        return $slices > 1 ? ' ('.self::figure((float) $rule['days'] / $slices).' '.$each.')' : (self::ROUNDING[$rule['credit_round_off'] ?? ''] ?? '');
    }

    private function movement(string $type, float $change): string
    {
        return match (true) {
            $type === 'adjustment' => $change < 0 ? 'Taken off' : 'Added',
            $type === 'accrual' && $change < 0 => 'Credit correction',
            default => self::MOVEMENTS[$type] ?? ucfirst(str_replace('_', ' ', $type)),
        };
    }

    public static function figure(float $days): string
    {
        return LeaveType::figure($days);
    }
}
