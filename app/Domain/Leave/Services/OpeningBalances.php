<?php

namespace App\Domain\Leave\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opening balances as on a date (owner, 2026-12-18: "let the user choose what leave balance to assign to whom; from the
 * next month it must work as per policy"). The balance given is what the employee has at the close of that day:
 *
 * - it replaces everything already posted for the leave year up to that day, the policy's credit of that month, and every
 *   manual adjustment made before it whatever its date (a wrong upload never comes back under a balance given later);
 * - the policy credits again from the month after (LeaveAccrual asks covers());
 * - the newest one given counts, whatever its date, so a balance is put right by giving it again;
 * - credits and leave after the day, and adjustments made afterwards, count on top as usual.
 *
 * The ledger is append-only, so what is replaced stays on file: one "before" adjustment takes it back, and split() leaves
 * both out of a balance's figures (Accrued 0 after a reset, not Accrued 18 and Adjusted -18).
 *
 * An opening keyed "opening-{year}" is the older kind (LeaveAdjustments::opening at the start of the leave year, or an
 * as-on balance uploaded before this rule): credits from its own date on are added to it, as they were.
 */
final class OpeningBalances
{
    /** The ledger columns split() needs. */
    public const COLUMNS = ['id', 'employee_id', 'leave_type_id', 'type', 'days', 'entry_date', 'accrual_key', 'reference_type'];

    public function __construct(
        private readonly LeaveBalances $balances,
        private readonly LeaveYear $years,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * Set an employee's balances as on a date. A leave type whose balance is already exactly this is left alone.
     *
     * @param  array<int, float>  $days  leave type id => balance
     * @return array{set: array<int, LeaveLedgerEntry>, kept: list<int>} leave type ids: the openings posted, and those left alone
     */
    public function set(Employee $employee, array $days, CarbonInterface|string $on, string $note): array
    {
        foreach ($days as $value) {
            if ($value < 0) {
                throw new RuntimeException('An opening balance cannot be negative; use an adjustment.');
            }
        }
        $date = Carbon::parse($on)->toDateString();
        $period = $this->years->periodFor($date);
        $types = LeaveType::query()->whereIn('id', array_keys($days))->get()->keyBy('id');

        return DB::transaction(function () use ($employee, $days, $date, $period, $types, $note) {
            // Under the employee's lock, so nothing is posted between the reads and the entries.
            $this->balances->lockEmployee($employee);
            $ledger = $this->entries([$employee->id], $period, array_keys($days))->groupBy('leave_type_id');
            $set = [];
            $kept = [];
            $changes = [];
            foreach ($days as $typeId => $value) {
                $type = $types->get($typeId) ?? throw new RuntimeException('That leave type does not exist.');
                $entries = $ledger->get($typeId) ?? collect();
                $value = round((float) $value, 2);
                $held = self::replacedTotal($entries, $date);
                if (self::stands($entries, $value, $date)) {
                    $kept[] = (int) $typeId;

                    continue;
                }
                $key = "opening-{$period}-on-".($entries->where('type', 'opening')->count() + 1);
                if ($held != 0.0) {
                    // Straight to the ledger: the opening posted next works the balance out once, for both.
                    LeaveLedgerEntry::create(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'period_year' => $period, 'entry_date' => $date, 'type' => 'adjustment',
                        'days' => -$held, 'accrual_key' => $key.'-before', 'note' => 'Replaced by the opening balance as on '.Carbon::parse($date)->format('j M Y'), 'created_by' => auth()->id(),
                        'operation_id' => Context::get('audit.operation_id')]);
                }
                $set[(int) $typeId] = $this->balances->post($employee, $type, $period, 'opening', $value, null, $note, $key, $date)
                    ?? throw new RuntimeException('The opening balance could not be posted. Try again.');
                $changes[] = ['field' => "{$type->code} balance as on {$date}", 'before' => sprintf('%.2f', $held), 'after' => sprintf('%.2f', $value)];
            }
            if ($set !== []) {
                $this->audit->record(AuditAction::LeaveBalanceAdjusted, 'leave', reset($set), changes: $changes, reason: $note, entityLabel: $employee->auditLabel(),
                    metadata: ['employee_id' => $employee->id, 'entry_type' => 'opening', 'as_on' => $date]);
            }

            return ['set' => $set, 'kept' => $kept];
        });
    }

    /**
     * What setting these balances would do, per leave type id: 'same' (already exactly this) or the date (Y-m-d) of the
     * opening balance it replaces, or null when there is none.
     *
     * @param  array<int, float>  $days
     * @return array<int, array{same: bool, replaces: ?string}>
     */
    public function standing(int $employeeId, array $days, CarbonInterface|string $on): array
    {
        $date = Carbon::parse($on)->toDateString();
        $ledger = $this->entries([$employeeId], $this->years->periodFor($date), array_keys($days))->groupBy('leave_type_id');
        $out = [];
        foreach ($days as $typeId => $value) {
            $entries = $ledger->get($typeId) ?? collect();
            $current = self::newest($entries);
            $out[$typeId] = ['same' => self::stands($entries, round((float) $value, 2), $date), 'replaces' => $current === null ? null : self::dateOf($current)];
        }

        return $out;
    }

    /**
     * Leave approved in HumIQ for days after the date, which an opening balance does not take off by itself.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array<int, float>> employee id => leave type id => days
     */
    public function approvedAfter(array $employeeIds, CarbonInterface|string $on): array
    {
        $date = Carbon::parse($on)->toDateString();
        $period = $this->years->periodFor($date);
        $out = [];
        LeaveRequest::query()->whereIn('employee_id', $employeeIds)->where('status', 'approved')->whereDate('to_date', '>', $date)
            ->get(['id', 'employee_id', 'leave_type_id', 'dates'])->each(function (LeaveRequest $request) use (&$out, $date, $period) {
                foreach ($request->dates ?? [] as $day) {
                    if ($day['date'] > $date && $this->years->periodFor($day['date']) === $period) {
                        $out[$request->employee_id][$request->leave_type_id] = round(($out[$request->employee_id][$request->leave_type_id] ?? 0) + (float) $day['days'], 2);
                    }
                }
            });

        return $out;
    }

    /** The day the policy credits again after an opening balance as on $on: the first of the next month. */
    public static function creditsFrom(CarbonInterface|string $on): Carbon
    {
        return Carbon::parse($on)->startOfMonth()->addMonth();
    }

    /** Whether a policy credit due on $date is already in this opening balance (so it is not posted). */
    public static function covers(object $opening, CarbonInterface $date): bool
    {
        return self::asOn($opening)
            ? $date->toDateString() < self::creditsFrom(self::dateOf($opening))->toDateString()
            : $date->toDateString() < self::dateOf($opening);
    }

    /**
     * A leave year's entries of one employee and leave type, split by the newest opening balance: those the balance is
     * made of (the opening and what came on top), and the earlier ones it replaced, which add up to nothing.
     *
     * @param  Collection<int, object>  $entries  ledger rows or models with the COLUMNS
     * @return array{opening: ?object, current: Collection<int, object>, earlier: Collection<int, object>}
     */
    public static function split(Collection $entries): array
    {
        $opening = self::newest($entries);
        if ($opening === null) {
            return ['opening' => null, 'current' => $entries, 'earlier' => collect()];
        }
        [$earlier, $current] = $entries->partition(fn (object $entry) => self::replaced($entry, self::dateOf($opening), (int) $opening->id, self::asOn($opening) ? null : (string) $opening->accrual_key));

        // What was replaced always adds up to nothing; anything else is shown in full rather than left out.
        return abs((float) $earlier->sum(fn (object $e) => (float) $e->days)) >= 0.005
            ? ['opening' => $opening, 'current' => $entries, 'earlier' => collect()]
            : ['opening' => $opening, 'current' => $current->values(), 'earlier' => $earlier->values()];
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<int>|null  $typeIds
     * @return Collection<int, object>
     */
    public function entries(array $employeeIds, int $period, ?array $typeIds = null): Collection
    {
        return LeaveLedgerEntry::query()->whereIn('employee_id', $employeeIds)->where('period_year', $period)
            ->when($typeIds !== null, fn ($q) => $q->whereIn('leave_type_id', $typeIds))
            ->orderBy('id')->toBase()->get(self::COLUMNS);
    }

    /** The newest opening balance as on $date, with exactly this balance, and nothing dated up to then posted since. */
    private static function stands(Collection $entries, float $days, string $date): bool
    {
        $current = self::newest($entries);

        return $current !== null && self::asOn($current) && self::dateOf($current) === $date && abs((float) $current->days - $days) < 0.005
            && abs(self::replacedTotal($entries, $date) - $days) < 0.005;
    }

    /** What an opening balance as on $date, posted now, would replace. */
    private static function replacedTotal(Collection $entries, string $date): float
    {
        return round((float) $entries->filter(fn (object $entry) => self::replaced($entry, $date, PHP_INT_MAX, null))->sum(fn (object $e) => (float) $e->days), 2);
    }

    /** @param  string|null  $older  the key of an opening of the older kind (which replaced only what came before its date) */
    private static function replaced(object $entry, string $date, int $openingId, ?string $older): bool
    {
        $on = self::dateOf($entry);
        $key = (string) $entry->accrual_key;
        if ($older !== null) {
            return ($older !== '' && $key === $older.'-before') || ((int) $entry->id < $openingId && $on < $date);
        }

        return (int) $entry->id < $openingId && ($on <= $date || $entry->type === 'opening'
            || ($entry->type === 'accrual' && ($on < self::creditsFrom($date)->toDateString() || str_starts_with($key, 'rounding-')))
            // By hand, or the "before" of an earlier opening: a donation or a short leave has a reference and goes by its date.
            || ($entry->type === 'adjustment' && $entry->reference_type === null));
    }

    private static function newest(Collection $entries): ?object
    {
        return $entries->where('type', 'opening')->sortBy('id')->last();
    }

    private static function asOn(object $opening): bool
    {
        return preg_match('/^opening-\d+-on-\d+$/', (string) $opening->accrual_key) === 1;
    }

    private static function dateOf(object $entry): string
    {
        return $entry->entry_date instanceof \DateTimeInterface ? $entry->entry_date->format('Y-m-d') : substr((string) $entry->entry_date, 0, 10);
    }
}
