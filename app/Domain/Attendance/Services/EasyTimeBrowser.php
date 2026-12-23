<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Adapters\EasyTimeAdapter;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendancePunch;
use App\Domain\Employment\Models\Employee;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 2026-12-22: EasyTime Pro's own records, read-only, for the organisation EasyTime is switched on for (Attendance →
 * EasyTime): its punches (iclock_transaction), employees (personnel_employee) and devices (iclock_terminal), each row
 * with what HumIQ made of it. Nothing here writes to either database. Only what a time office needs is read: no
 * passwords, identity numbers or phone numbers.
 */
final class EasyTimeBrowser
{
    /** EasyTime's verify_type (how the person was recognised). */
    public const VERIFIED_BY = [0 => 'Any', 1 => 'Fingerprint', 2 => 'User ID', 3 => 'Password', 4 => 'Card', 15 => 'Face', 25 => 'Palm'];

    /** EasyTime's punch_state (the state key pressed; 255 = none). */
    public const STATES = ['0' => 'Check in', '1' => 'Check out', '2' => 'Break out', '3' => 'Break in', '4' => 'Overtime in', '5' => 'Overtime out'];

    private const PUNCH_SORTS = ['punch_time' => 'punch_time', 'emp_code' => 'emp_code', 'terminal_alias' => 'terminal_alias'];

    private const EMPLOYEE_SORTS = ['emp_code' => 'emp_code', 'name' => 'first_name', 'hire_date' => 'hire_date'];

    public function __construct(private readonly EasyTimeSync $sync) {}

    /**
     * @param  array{from?: ?string, until?: ?string, terminal?: ?string}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function punches(array $filters, ?string $search, ?string $sort, ?string $direction, int $page, int $perPage): LengthAwarePaginator
    {
        $db = $this->connection();
        $query = $db->table('iclock_transaction')
            ->when($filters['from'] ?? null, fn (Builder $q, $d) => $q->where('punch_time', '>=', Carbon::parse($d)->toDateString().' 00:00:00'))
            ->when($filters['until'] ?? null, fn (Builder $q, $d) => $q->where('punch_time', '<', Carbon::parse($d)->addDay()->toDateString().' 00:00:00'))
            ->when($filters['terminal'] ?? null, fn (Builder $q, $sn) => $q->where('terminal_sn', $sn))
            ->when(filled($search), fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('emp_code', 'like', '%'.trim((string) $search).'%')
                ->orWhereIn('emp_code', $this->codesNamed($db, (string) $search))));

        $total = (clone $query)->count();
        $rows = $query->orderBy(self::PUNCH_SORTS[$sort ?? ''] ?? 'punch_time', $direction === 'asc' ? 'asc' : 'desc')->orderBy('id', $direction === 'asc' ? 'asc' : 'desc')
            ->forPage($page, $perPage)
            ->get(['id', 'emp_code', 'punch_time', 'punch_state', 'verify_type', 'terminal_sn', 'terminal_alias'])
            ->map(fn ($row) => (array) $row);

        $names = $this->easyTimeNames($db, $rows->pluck('emp_code'));
        $inHumIq = $this->punchStanding($rows);
        $records = $rows->mapWithKeys(fn (array $row) => [(int) $row['id'] => [
            'id' => (int) $row['id'],
            'emp_code' => trim((string) $row['emp_code']),
            'name' => $names[trim((string) $row['emp_code'])] ?? null,
            'punch_time' => EasyTimeAdapter::localTime($row['punch_time']),
            'state' => self::STATES[trim((string) $row['punch_state'])] ?? null,
            'verified_by' => is_numeric($row['verify_type']) ? (self::VERIFIED_BY[(int) $row['verify_type']] ?? 'Type '.$row['verify_type']) : null,
            'terminal_alias' => trim((string) $row['terminal_alias']) ?: trim((string) $row['terminal_sn']),
            ...($inHumIq[(int) $row['id']] ?? ['in_humiq' => 'Not read yet', 'in_humiq_tone' => 'gray', 'employee' => null]),
        ]]);

        return new LengthAwarePaginator($records, $total, $perPage, $page);
    }

    /**
     * @param  array{department?: ?string}  $filters
     * @return LengthAwarePaginator<string, array<string, mixed>>
     */
    public function employees(array $filters, ?string $search, ?string $sort, ?string $direction, int $page, int $perPage): LengthAwarePaginator
    {
        $db = $this->connection();
        $query = $db->table('personnel_employee')
            ->when($filters['department'] ?? null, fn (Builder $q, $id) => $q->where('department_id', (int) $id))
            ->when(filled($search), fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('emp_code', 'like', '%'.trim((string) $search).'%')
                ->orWhere('first_name', 'like', '%'.trim((string) $search).'%')->orWhere('last_name', 'like', '%'.trim((string) $search).'%')));

        $total = (clone $query)->count();
        $rows = $query->orderBy(self::EMPLOYEE_SORTS[$sort ?? ''] ?? 'emp_code', $direction === 'desc' ? 'desc' : 'asc')
            ->forPage($page, $perPage)
            ->get(['emp_code', 'first_name', 'last_name', 'department_id', 'hire_date', 'is_active'])
            ->map(fn ($row) => (array) $row);

        $codes = $rows->pluck('emp_code')->map(fn ($c) => trim((string) $c));
        $departments = $this->departments($db);
        $lastPunch = $codes->isEmpty() ? collect() : $db->table('iclock_transaction')->whereIn('emp_code', $codes->all())
            ->groupBy('emp_code')->selectRaw('emp_code, MAX(punch_time) AS last')->pluck('last', 'emp_code')->mapWithKeys(fn ($t, $c) => [trim((string) $c) => $t]);
        $people = $this->humIqEmployees($codes);

        $records = $rows->mapWithKeys(fn (array $row) => [trim((string) $row['emp_code']) => [
            'emp_code' => trim((string) $row['emp_code']),
            'name' => trim(trim((string) $row['first_name']).' '.trim((string) $row['last_name'])) ?: null,
            'department' => $departments[(int) $row['department_id']] ?? null,
            'hire_date' => $row['hire_date'] ? Carbon::parse($row['hire_date'])->toDateString() : null,
            'active' => (bool) $row['is_active'],
            'last_punch' => EasyTimeAdapter::localTime($lastPunch[trim((string) $row['emp_code'])] ?? null),
            'employee' => $people[trim((string) $row['emp_code'])] ?? null,
        ]]);

        return new LengthAwarePaginator($records, $total, $perPage, $page);
    }

    /** @return list<array{sn: string, alias: string, ip: ?string, last_activity: ?string, users: ?int, punches: ?int}> */
    public function devices(): array
    {
        return $this->connection()->table('iclock_terminal')->orderBy('alias')
            ->get(['sn', 'alias', 'ip_address', 'last_activity', 'user_count', 'transaction_count'])
            ->map(fn ($t) => [
                'sn' => trim((string) $t->sn), 'alias' => trim((string) $t->alias), 'ip' => $t->ip_address ? trim((string) $t->ip_address) : null,
                'last_activity' => EasyTimeAdapter::localTime($t->last_activity), 'users' => $t->user_count !== null ? (int) $t->user_count : null,
                'punches' => $t->transaction_count !== null ? (int) $t->transaction_count : null,
            ])->values()->all();
    }

    /** @return array<string, string> serial number => name, for the device filter */
    public function deviceOptions(): array
    {
        return collect($this->devices())->mapWithKeys(fn (array $d) => [$d['sn'] => $d['alias'] ?: $d['sn']])->all();
    }

    /** @return array<int, string> */
    public function departments(?ConnectionInterface $db = null): array
    {
        return ($db ?? $this->connection())->table('personnel_department')->orderBy('dept_name')->pluck('dept_name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => trim((string) $name)])->all();
    }

    /**
     * What HumIQ made of each row: added (to whom), kept for an unknown code, refused or excluded; rows HumIQ has not
     * read have no entry.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{in_humiq: string, in_humiq_tone: string, employee: ?string}>
     */
    private function punchStanding(Collection $rows): array
    {
        $device = AttendanceDevice::query()->where('adapter', EasyTimeSync::ADAPTER)->first();
        if ($device === null || $rows->isEmpty()) {
            return [];
        }
        $ids = $rows->mapWithKeys(fn (array $row) => [(string) EasyTimeAdapter::externalId($row) => (int) $row['id']])->filter();
        $punches = AttendancePunch::query()->with('employee.person')->where('attendance_device_id', $device->getKey())
            ->whereIn('external_id', $ids->keys()->all())->get(['id', 'external_id', 'employee_id', 'processing_status']);

        return $punches->mapWithKeys(fn (AttendancePunch $p) => [$ids[$p->external_id] => match (true) {
            $p->processing_status === 'failed' && $p->employee_id === null => ['in_humiq' => 'Unknown code', 'in_humiq_tone' => 'warning', 'employee' => null],
            $p->processing_status === 'rejected' => ['in_humiq' => 'Refused', 'in_humiq_tone' => 'danger', 'employee' => $p->employee?->display_name],
            $p->processing_status === 'excluded' => ['in_humiq' => 'Excluded', 'in_humiq_tone' => 'gray', 'employee' => $p->employee?->display_name],
            $p->processing_status === 'failed' => ['in_humiq' => 'Failed', 'in_humiq_tone' => 'danger', 'employee' => $p->employee?->display_name],
            default => ['in_humiq' => 'Added', 'in_humiq_tone' => 'success', 'employee' => $p->employee?->display_name],
        }])->all();
    }

    /**
     * The HumIQ employee each EasyTime code belongs to (device user id first, then employee code, as a read matches).
     *
     * @param  Collection<int, string>  $codes
     * @return array<string, string>
     */
    private function humIqEmployees(Collection $codes): array
    {
        if ($codes->isEmpty()) {
            return [];
        }
        $found = [];
        $employees = Employee::query()->with('person')->where(fn ($q) => $q->whereIn('device_user_id', $codes->all())->orWhereIn('employee_code', $codes->all()))
            ->get(['id', 'person_id', 'employee_code', 'device_user_id']);
        foreach ($employees->sortBy(fn (Employee $e) => $e->device_user_id !== null && $codes->contains($e->device_user_id) ? 1 : 0) as $employee) {
            $code = $employee->device_user_id !== null && $codes->contains($employee->device_user_id) ? $employee->device_user_id : $employee->employee_code;
            $found[(string) $code] = trim($employee->employee_code.' · '.($employee->display_name ?? ''), ' ·');
        }

        return $found;
    }

    /**
     * @param  Collection<int, mixed>  $codes
     * @return array<string, string>
     */
    private function easyTimeNames(ConnectionInterface $db, Collection $codes): array
    {
        $codes = $codes->map(fn ($c) => trim((string) $c))->filter()->unique()->values();
        if ($codes->isEmpty()) {
            return [];
        }

        return $db->table('personnel_employee')->whereIn('emp_code', $codes->all())->get(['emp_code', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($e) => [trim((string) $e->emp_code) => trim(trim((string) $e->first_name).' '.trim((string) $e->last_name))])->all();
    }

    /** @return list<string> EasyTime codes whose name contains $search */
    private function codesNamed(ConnectionInterface $db, string $search): array
    {
        $search = trim($search);

        return $db->table('personnel_employee')->where(fn (Builder $q) => $q->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%"))
            ->limit(500)->pluck('emp_code')->map(fn ($c) => trim((string) $c))->all();
    }

    private function connection(): ConnectionInterface
    {
        if (! $this->sync->allowed()) {
            throw new RuntimeException('EasyTime is not switched on for this organisation.');
        }

        return DB::connection((string) config('humiq.attendance.easytime.connection', 'easytime'));
    }
}
