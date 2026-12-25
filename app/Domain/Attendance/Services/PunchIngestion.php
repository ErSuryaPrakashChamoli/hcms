<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Adapters\BiometricAdapter;
use App\Domain\Attendance\Events\AttendanceEvent;
use App\Domain\Attendance\Jobs\ProcessAttendanceDay;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendancePunch;
use App\Domain\Employment\Models\Employee;
use App\Domain\Entitlements\Enums\Capability;
use App\Domain\Entitlements\Services\Entitlements;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use InvalidArgumentException;

/**
 * Raw punch ingestion (Phase 2 §5–§8): every source (device adapter, API, web, mobile, manual,
 * import) ends here. A punch is stored once — the fingerprint is unique per tenant at the database
 * — and is never rewritten; processing state is tracked beside the evidence.
 */
final class PunchIngestion
{
    public const SOURCE_TYPES = ['biometric_device', 'mobile', 'web', 'api', 'manual', 'import'];

    /** MS-4: whether any employee of the tenant has a device user id (memoised per ingestion run). */
    private ?bool $deviceIds = null;

    /** @var array<int, array{0: string, 1: string}>|null while deferProcessing() runs: employee id => [first, last work date] */
    private ?array $deferred = null;

    public function __construct(private readonly TenantContext $tenants, private readonly SettingsRepository $settings) {}

    /**
     * Record one punch. Returns null when it is a duplicate (already stored). Unknown employees are
     * retained as failed punches when `$employee` is null and `$meta['employee_code']` is given.
     *
     * @param  array<string, mixed>  $meta  latitude, longitude, payload, source_timezone, source_type, employee_code, correlation_id,
     *                                      device_identifier, device_platform (HP-1 check-in controls)
     */
    public function record(?Employee $employee, Carbon|string $punchedAt, string $direction = 'auto', string $source = 'manual', ?AttendanceDevice $device = null, ?string $externalId = null, array $meta = [], ?string $note = null): ?AttendancePunch
    {
        // SaaS.3: shadow entitlement observation (never blocks; see Entitlements).
        app(Entitlements::class)->observe(Capability::Attendance, 'attendance.punch.record');
        // 2026-12-22: a wall-clock time (typed, uploaded, a device's local time) is read on its source's zone, else on the
        // employee's attendance clock (AttendanceTimezone); the zone it was read in is kept with the punch.
        [$at, $readIn] = app(AttendanceTimezone::class)->moment($punchedAt, $employee, $meta['source_timezone'] ?? null);
        $sourceTimezone = $readIn ?? ($meta['source_timezone'] ?? null);
        $direction = in_array($direction, ['in', 'out'], true) ? $direction : 'auto';
        $sourceType = $meta['source_type'] ?? ($device ? 'biometric_device' : match ($source) {
            'import' => 'import', 'api' => 'api', 'web' => 'web', 'mobile' => 'mobile', default => 'manual'
        });

        $fingerprint = $this->fingerprint($device, $externalId, $employee?->getKey(), $meta['employee_code'] ?? null, $at, $direction);

        if (AttendancePunch::query()->where('fingerprint', $fingerprint)->exists()) {
            return null;
        }

        // HP-1: geo location, device and source controls of the employee's check-in policy.
        $verdict = $employee !== null ? app(CheckInGuard::class)->check($employee, $at, $sourceType, $meta) : null;
        $rejected = $verdict['rejected'] ?? null;

        try {
            $punch = AttendancePunch::create([
                'employee_id' => $employee?->getKey(),
                'punched_at' => $at,
                'direction' => $direction,
                'source' => $source,
                'source_type' => $sourceType,
                'source_timezone' => $sourceTimezone,
                'attendance_device_id' => $device?->id,
                'external_id' => $externalId,
                'fingerprint' => $fingerprint,
                'latitude' => $meta['latitude'] ?? null,
                'longitude' => $meta['longitude'] ?? null,
                'payload' => $meta['payload'] ?? null,
                'geo_status' => $verdict['geo_status'] ?? null,
                'attendance_geo_fence_id' => $verdict['attendance_geo_fence_id'] ?? null,
                'geo_distance_m' => $verdict['geo_distance_m'] ?? null,
                'device_identifier' => $verdict['device_identifier'] ?? null,
                // HROne setup parity: what the check-in carried, kept with the punch as evidence.
                'photos' => array_values(array_filter((array) ($meta['photos'] ?? []))) ?: null,
                'face_verified' => isset($meta['face_verified']) ? filter_var($meta['face_verified'], FILTER_VALIDATE_BOOL) : null,
                'ip_address' => isset($meta['ip_address']) ? substr((string) $meta['ip_address'], 0, 45) : null,
                'wifi_ssid' => isset($meta['wifi_ssid']) && $meta['wifi_ssid'] !== '' ? mb_substr((string) $meta['wifi_ssid'], 0, 64) : null,
                'wifi_bssid' => isset($meta['wifi_bssid']) && $meta['wifi_bssid'] !== '' ? substr((string) $meta['wifi_bssid'], 0, 32) : null,
                'received_at' => now(),
                'processing_status' => $employee ? ($rejected !== null ? 'rejected' : 'normalized') : 'failed',
                'processing_error' => $employee ? $rejected : 'Unknown employee code ['.($meta['employee_code'] ?? '?').'].',
                'correlation_id' => $meta['correlation_id'] ?? Context::get('request_id'),
                'recorded_by' => auth()->id(),
                'note' => $note,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null; // lost a race with an identical punch: idempotent by design
        }

        if ($employee !== null && $rejected !== null) {
            // Kept as evidence of the attempt; never counted (punchesBetween skips it).
            AttendanceEvent::dispatch('attendance.punch_rejected', $employee, $punch, ['punched_at' => $at->toIso8601String(), 'source_type' => $sourceType, 'reason' => $rejected]);
        } elseif ($employee !== null) {
            AttendanceEvent::dispatch('attendance.punch_received', $employee, $punch, ['punched_at' => $at->toIso8601String(), 'direction' => $direction, 'source_type' => $sourceType]);
            $this->queueProcessing($employee, $at, sourceTimezone: $sourceTimezone);
        }

        return $punch;
    }

    /**
     * Record punches without working each one's day out on its own: a sync of thousands of punches would queue a job per
     * punch. Returns the days to work out once, per employee (the punch's own date and the one before it, where an
     * overnight shift may still be open; never a day after the punch).
     *
     * @return array<int, array{0: string, 1: string}> employee id => [first date, last date]
     */
    public function deferProcessing(callable $work): array
    {
        $outer = $this->deferred;
        $this->deferred = [];
        try {
            $work();

            return $this->deferred;
        } finally {
            $this->deferred = $outer;
        }
    }

    /**
     * Ingest a device payload through its adapter.
     *
     * @return array{accepted: int, duplicates: int, failed: int, unknown: list<string>, dates: list<string>}
     */
    public function ingest(AttendanceDevice $device, array $payload): array
    {
        $adapter = $this->adapter($device->adapter);
        $this->deviceIds = null;
        $result = ['accepted' => 0, 'duplicates' => 0, 'failed' => 0, 'unknown' => [], 'dates' => []];
        $timezone = $device->settings['timezone'] ?? null;

        foreach ($adapter->normalise($payload) as $punch) {
            $code = $punch['employee_code'] ?? '';
            $employee = $this->resolveEmployee((string) $code);

            if (empty($punch['punched_at'])) {
                $result['failed']++;

                continue;
            }

            $stored = $this->record(
                $employee,
                $punch['punched_at'],
                $punch['direction'] ?? 'auto',
                'biometric',
                $device,
                $punch['external_id'] ?? null,
                // EasyTime: a punch may carry its own device's offset; else the device's timezone setting.
                ['latitude' => $punch['latitude'] ?? null, 'longitude' => $punch['longitude'] ?? null, 'payload' => $punch, 'source_timezone' => $punch['timezone'] ?? $timezone, 'source_type' => 'biometric_device', 'employee_code' => $code],
            );

            if ($employee === null) {
                $result['unknown'][] = $code;
                $stored ? $result['failed']++ : $result['duplicates']++;

                continue;
            }

            $stored ? $result['accepted']++ : $result['duplicates']++;
            if ($stored) {
                $result['dates'][] = app(AttendanceTimezone::class)->local($employee, $stored->punched_at)->toDateString();
            }
        }

        // HROne setup parity (TO-8): a device that is heard from again can be reported again after its next silence.
        $device->update(['last_seen_at' => now(), 'settings' => collect($device->settings ?? [])->except('alerted_at')->all() ?: null]);
        $result['unknown'] = array_values(array_unique($result['unknown']));
        $result['dates'] = array_values(array_unique($result['dates']));

        return $result;
    }

    /** Retry a failed punch: re-resolve the employee from the retained payload and queue processing. */
    public function retry(AttendancePunch $punch): AttendancePunch
    {
        if ($punch->processing_status !== 'failed') {
            throw new InvalidArgumentException('Only failed punches can be retried.');
        }

        $this->deviceIds = null;
        $employee = $punch->employee_id
            ? Employee::query()->find($punch->employee_id)
            : $this->resolveEmployee((string) ($punch->payload['employee_code'] ?? ''));

        if ($employee === null) {
            $punch->update(['processing_error' => 'Unknown employee code ['.($punch->payload['employee_code'] ?? '?').'] (retry).']);

            return $punch;
        }

        $punch->update(['employee_id' => $employee->getKey(), 'processing_status' => 'normalized', 'processing_error' => null]);
        $this->queueProcessing($employee, $punch->punched_at, force: true);

        return $punch->refresh();
    }

    /**
     * HROne parity MS-4 (matrix 22 §22.2.1 #10): the employee a device knows by $code — first by the device user id HR
     * recorded on the employee (employees.device_user_id, unique per tenant), then by the employee code exactly as before.
     * While no employee has a device user id, this is the earlier lookup by code alone (no extra query per punch).
     */
    public function resolveEmployee(string $code): ?Employee
    {
        if ($code === '') {
            return null;
        }
        $this->deviceIds ??= Employee::query()->whereNotNull('device_user_id')->exists();
        if ($this->deviceIds && ($employee = Employee::query()->where('device_user_id', $code)->first()) !== null) {
            return $employee;
        }

        return Employee::query()->where('employee_code', $code)->first();
    }

    /** The punches processing counts: refused check-ins and (HROne parity TX-7) excluded punches are left out. */
    public function punchesBetween(Employee $employee, Carbon $from, Carbon $to): Collection
    {
        return AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->whereNotIn('processing_status', AttendancePunch::NOT_COUNTED)
            ->whereBetween('punched_at', [$from, $to])
            ->orderBy('punched_at')->orderBy('id')
            ->get();
    }

    /** Deterministic identity of a punch: device+external id when the source gives one, else employee/code+minute+direction. */
    public function fingerprint(?AttendanceDevice $device, ?string $externalId, ?int $employeeId, ?string $employeeCode, Carbon $at, string $direction): string
    {
        $basis = $device && $externalId
            ? "device:{$device->id}:{$externalId}"
            : 'employee:'.($employeeId ?? 'code:'.$employeeCode).':'.$at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i').":{$direction}";

        return hash('sha256', $this->tenants->id().'|'.$basis);
    }

    private function queueProcessing(Employee $employee, Carbon $at, bool $force = false, ?string $sourceTimezone = null): void
    {
        if (! $force && ! $this->settings->get('attendance.process_on_punch', true)) {
            return;
        }

        // The work date is read on the employee's attendance clock (a punch at 00:30 in India is 19:00 UTC the day before).
        $local = app(AttendanceTimezone::class)->local($employee, $at);
        if ($this->deferred !== null) {
            $from = $local->copy()->subDay()->toDateString();
            $to = $local->toDateString();
            [$first, $last] = $this->deferred[$employee->getKey()] ?? [$from, $to];
            $this->deferred[$employee->getKey()] = [min($first, $from), max($last, $to)];

            return;
        }

        // A punch belongs to the work date whose punch window contains it: the previous date when an
        // overnight shift is still open, otherwise its own date.
        $processor = app(AttendanceProcessor::class);
        $days = [];
        $today = Carbon::parse($local->toDateString());
        foreach ([$today->copy()->subDay(), $today] as $candidate) {
            [$from, $to] = $processor->windowFor($employee, $candidate);
            if ($at->betweenIncluded($from, $to)) {
                $days[] = $candidate;
                break;
            }
        }
        if ($days === []) {
            $days[] = $today;
        }
        foreach ($days as $day) {
            ProcessAttendanceDay::dispatch($employee->getKey(), $day->toDateString(), 'punch');
        }
    }

    private function adapter(string $key): BiometricAdapter
    {
        $driver = config("humiq.attendance.adapters.{$key}.driver") ?? throw new InvalidArgumentException("Unknown attendance adapter [{$key}].");

        return app($driver);
    }
}
