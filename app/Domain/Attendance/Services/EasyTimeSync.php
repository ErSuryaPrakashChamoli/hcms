<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Imports\AttendanceSheetImports;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendancePunch;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Services\FeatureFlags;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * 2026-12-22: HumIQ reads EasyTime Pro (ZKTeco) punches from its database (`iclock_transaction`) into attendance.
 *
 * - The connection is the server's (config/database.php); the database in it belongs to one client. Markedge switches the
 *   platform-controlled feature attendance.easytime on for that organisation (Platform → Tenants → EasyTime), for one
 *   organisation at a time; switching it to another is switching it off here and on there. One EasyTime device per
 *   organisation.
 * - Rows are read in id order from the device's "Read punches from" date (first day of the month of the first read when
 *   blank), optionally for some EasyTime devices only; `sync_state.cursor` is the last row read, so a row uploaded late
 *   is still read. Changing the date or the devices reads again from the start: what is there already is a duplicate.
 * - Every row goes through PunchIngestion::ingest (dedupe, unknown codes kept as failed punches, check-in policy); the
 *   days of each employee are then worked out once (by the queue worker, or this process when none runs).
 * - A punch kept as failed for an unknown code is the employee's once the code is known (rematch), on the next read.
 */
final class EasyTimeSync
{
    public const ADAPTER = 'easytime';

    public const FEATURE = 'attendance.easytime';

    private const COLUMNS = ['id', 'emp_code', 'punch_time', 'punch_state', 'verify_type', 'terminal_sn', 'terminal_alias', 'latitude', 'longitude'];

    public function __construct(private readonly TenantContext $tenants, private readonly PunchIngestion $ingestion, private readonly FeatureFlags $flags) {}

    /** Whether the current organisation may read the EasyTime database set up on this server. */
    public function allowed(): bool
    {
        return $this->tenants->current() !== null && $this->flags->enabled(self::FEATURE) && $this->configured();
    }

    /** Whether this server has an EasyTime connection at all. */
    public function configured(): bool
    {
        $connection = config('database.connections.'.$this->connectionName());

        return is_array($connection) && (filled($connection['host'] ?? null) || ($connection['driver'] ?? null) === 'sqlite');
    }

    /** @return Collection<int, Tenant> the organisations EasyTime is switched on for (one, unless set by hand) */
    public function readers(): Collection
    {
        // Each organisation's own switch, as allowed() reads it (no read across organisations' rows).
        return Tenant::query()->orderBy('id')->get()->filter(fn (Tenant $tenant) => $this->flags->enabledFor($tenant, self::FEATURE))->values();
    }

    /**
     * Markedge switches EasyTime on or off for an organisation (operator and reason, on both audit trails). On for one
     * organisation at a time: the database belongs to one client. Returns false when it already was so.
     */
    public function switchFor(Tenant $tenant, bool $on, ?User $actor, ?string $reason): bool
    {
        if ($on && ($other = $this->readers()->first(fn (Tenant $t) => ! $t->is($tenant))) !== null) {
            throw new RuntimeException("EasyTime is on for {$other->name}. Switch it off there first.");
        }

        return $this->flags->setForTenant($tenant, self::FEATURE, $on, $actor, $reason);
    }

    /**
     * Read the punches added since the last read (at most $max rows; 0 = all) into attendance.
     *
     * @return array{read: int, accepted: int, duplicates: int, failed: int, unknown: list<string>, matched: int, more: bool, error: ?string, processing: ?string}
     */
    public function sync(AttendanceDevice $device, ?int $max = null): array
    {
        $this->guard($device);
        $lock = Cache::lock('easytime-sync:'.$this->tenants->id().':'.$device->getKey(), 900);
        if (! $lock->get()) {
            throw new RuntimeException('A read of this device is already running.');
        }

        try {
            // A system read, as a device push is: who pressed Read now does not narrow which employees the codes match.
            return AccessScope::withoutScoping(fn () => $this->run($device, $max ?? (int) config('humiq.attendance.easytime.max_rows', 5000)));
        } finally {
            $lock->release();
        }
    }

    /**
     * What a read would bring, without storing anything: rows waiting, the codes nobody here has and the time span.
     *
     * @return array{waiting: int, codes: int, matched: int, unknown: list<string>, first: ?string, last: ?string, terminals: array<string, string>}
     */
    public function preview(AttendanceDevice $device): array
    {
        $this->guard($device);
        [$from, $terminals, $cursor] = $this->scope($device);
        $db = $this->connection();
        $query = fn () => $this->rows($db, $from, $terminals, $cursor);

        $span = $query()->selectRaw('COUNT(*) AS n, MIN(punch_time) AS first, MAX(punch_time) AS last')->first();
        $codes = $query()->distinct()->pluck('emp_code')->map(fn ($c) => trim((string) $c))->filter()->unique()->values();
        $unknown = AccessScope::withoutScoping(fn () => $codes->reject(fn (string $code) => $this->ingestion->resolveEmployee($code) !== null)->values());

        return [
            'waiting' => (int) ($span->n ?? 0),
            'codes' => $codes->count(),
            'matched' => $codes->count() - $unknown->count(),
            'unknown' => $unknown->all(),
            'first' => $span->first ?? null,
            'last' => $span->last ?? null,
            'terminals' => $db->table('iclock_terminal')->orderBy('alias')->pluck('alias', 'sn')->map(fn ($a) => trim((string) $a))->all(),
        ];
    }

    /** @return array{read: int, accepted: int, duplicates: int, failed: int, unknown: list<string>, matched: int, more: bool, error: ?string, processing: ?string} */
    private function run(AttendanceDevice $device, int $max): array
    {
        [$from, $terminals, $cursor, $scope] = $this->scope($device);
        $max = $max > 0 ? $max : PHP_INT_MAX;
        $batch = max(1, (int) config('humiq.attendance.easytime.batch', 500));
        $totals = ['read' => 0, 'accepted' => 0, 'duplicates' => 0, 'failed' => 0, 'unknown' => [], 'matched' => 0, 'more' => false, 'error' => null, 'processing' => null];
        $ranges = [];

        try {
            $totals['matched'] = $this->rematch($device, $ranges);
            $db = $this->connection();
            $zones = $this->zones($db);
            while ($totals['read'] < $max) {
                $limit = min($batch, $max - $totals['read']);
                $rows = $this->rows($db, $from, $terminals, $cursor)->orderBy('id')->limit($limit)->get(self::COLUMNS);
                if ($rows->isEmpty()) {
                    break;
                }
                $payload = $rows->map(fn ($row) => (array) $row + ['tz' => $zones[trim((string) $row->terminal_sn)] ?? $zones['']])->all();

                $found = $this->ingestion->deferProcessing(function () use ($device, $payload, &$totals) {
                    $result = $this->ingestion->ingest($device, ['rows' => $payload]);
                    foreach (['accepted', 'duplicates', 'failed'] as $key) {
                        $totals[$key] += $result[$key];
                    }
                    $totals['unknown'] = array_values(array_unique([...$totals['unknown'], ...$result['unknown']]));
                });
                foreach ($found as $employeeId => [$first, $last]) {
                    $ranges[$employeeId] = isset($ranges[$employeeId]) ? [min($ranges[$employeeId][0], $first), max($ranges[$employeeId][1], $last)] : [$first, $last];
                }

                $cursor = (int) $rows->last()->id;
                $totals['read'] += $rows->count();
                $this->remember($device, ['cursor' => $cursor, 'scope' => $scope, 'from' => $from]);
                if ($rows->count() < $limit) {
                    break;
                }
                $totals['more'] = $totals['read'] >= $max;
            }
        } catch (Throwable $e) {
            report($e);
            $totals['error'] = mb_substr($e->getMessage(), 0, 300);
        }

        if ($ranges !== []) {
            $totals['processing'] = AttendanceSheetImports::recalculate($ranges);
        }
        $this->remember($device, [
            'cursor' => $cursor, 'scope' => $scope, 'from' => $from,
            'ran_at' => now()->toIso8601String(),
            'read' => $totals['read'], 'accepted' => $totals['accepted'], 'duplicates' => $totals['duplicates'], 'failed' => $totals['failed'],
            'unknown' => array_slice($totals['unknown'], 0, 50), 'matched' => $totals['matched'], 'more' => $totals['more'], 'error' => $totals['error'],
        ]);

        return $totals;
    }

    /**
     * Punches read before their employee was here (unknown code, kept as failed) belong to the employee once the code is
     * known: an employee code or device user id added since. Looked at only when an employee was added or changed since
     * the last look; the employees' days join $ranges to be worked out with the rest.
     *
     * @param  array<int, array{0: string, 1: string}>  $ranges
     */
    private function rematch(AttendanceDevice $device, array &$ranges): int
    {
        // A system step: the reader's own access scope (Read now) does not narrow it; the organisation's scope stays.
        $failed = AttendancePunch::query()->withoutGlobalScope(AccessScope::class)->where('attendance_device_id', $device->getKey())->where('processing_status', 'failed')->whereNull('employee_id');
        $lookedAt = $device->sync_state['matched_at'] ?? null;
        $now = now();
        if (! (clone $failed)->exists() || ($lookedAt !== null && ! Employee::query()->where('updated_at', '>=', Carbon::parse($lookedAt))->exists())) {
            $this->remember($device, ['matched_at' => $now->toIso8601String()]);

            return 0;
        }

        $byCode = [];
        (clone $failed)->select(['id', 'payload', 'punched_at', 'source_timezone'])->lazyById(1000)->each(function (AttendancePunch $punch) use (&$byCode) {
            $byCode[trim((string) ($punch->payload['employee_code'] ?? ''))][] = $punch;
        });

        $matched = 0;
        $resolver = app(PunchIngestion::class); // a fresh lookup: whether anyone has a device user id may have changed
        foreach ($byCode as $code => $punches) {
            $employee = $resolver->resolveEmployee((string) $code);
            if ($employee === null) {
                continue;
            }
            foreach (array_chunk($punches, 500) as $chunk) {
                AttendancePunch::query()->withoutGlobalScope(AccessScope::class)->whereKey(array_map(fn (AttendancePunch $p) => $p->getKey(), $chunk))
                    ->update(['employee_id' => $employee->getKey(), 'processing_status' => 'normalized', 'processing_error' => null]);
            }
            foreach ($punches as $punch) {
                $local = app(AttendanceTimezone::class)->local($employee, $punch->punched_at); // the work date on the employee's clock
                [$first, $last] = $ranges[$employee->getKey()] ?? [$local->copy()->subDay()->toDateString(), $local->toDateString()];
                $ranges[$employee->getKey()] = [min($first, $local->copy()->subDay()->toDateString()), max($last, $local->toDateString())];
            }
            $matched += count($punches);
        }
        $this->remember($device, ['matched_at' => $now->toIso8601String()]);

        return $matched;
    }

    private function guard(AttendanceDevice $device): void
    {
        if ($device->adapter !== self::ADAPTER) {
            throw new InvalidArgumentException("Device [{$device->code}] is not an EasyTime device.");
        }
        if (! $this->allowed()) {
            throw new RuntimeException('EasyTime is not set up for this organisation.');
        }
    }

    /**
     * What the device reads: from which date, which EasyTime devices, and the row it stopped at (0 when the date or the
     * devices changed since).
     *
     * @return array{0: string, 1: list<string>, 2: int, 3: string}
     */
    private function scope(AttendanceDevice $device): array
    {
        $settings = $device->settings ?? [];
        $state = $device->sync_state ?? [];
        $from = filled($settings['sync_from'] ?? null) ? Carbon::parse($settings['sync_from'])->toDateString()
            : ($state['from'] ?? now()->startOfMonth()->toDateString());
        $terminals = collect((array) ($settings['terminals'] ?? []))->map(fn ($sn) => trim((string) $sn))->filter()->unique()->sort()->values()->all();
        $scope = hash('sha256', json_encode([$from, $terminals]));
        $cursor = ($state['scope'] ?? null) === $scope ? (int) ($state['cursor'] ?? 0) : 0;

        return [$from, $terminals, $cursor, $scope];
    }

    /** @param list<string> $terminals */
    private function rows(ConnectionInterface $db, string $from, array $terminals, int $cursor): Builder
    {
        return $db->table('iclock_transaction')
            ->where('id', '>', $cursor)
            ->where('punch_time', '>=', $from.' 00:00:00')
            ->when($terminals !== [], fn ($q) => $q->whereIn('terminal_sn', $terminals));
    }

    /**
     * Each EasyTime device's offset in minutes (iclock_terminal.terminal_tz); '' is the database server's own, for rows
     * of a device that is no longer listed.
     *
     * @return array<string, int|null>
     */
    private function zones(ConnectionInterface $db): array
    {
        $server = null;
        if ($db->getDriverName() === 'sqlsrv') {
            $server = (int) $db->selectOne('SELECT DATEPART(TZOFFSET, SYSDATETIMEOFFSET()) AS o')->o;
        }

        return ['' => $server] + $db->table('iclock_terminal')->pluck('terminal_tz', 'sn')
            ->mapWithKeys(fn ($tz, $sn) => [trim((string) $sn) => is_numeric($tz) ? (int) $tz : $server])->all();
    }

    /** @param array<string, mixed> $state */
    private function remember(AttendanceDevice $device, array $state): void
    {
        $device->forceFill(['sync_state' => $state + ($device->sync_state ?? [])])->saveQuietly();
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->connectionName());
    }

    private function connectionName(): string
    {
        return (string) config('humiq.attendance.easytime.connection', 'easytime');
    }
}
