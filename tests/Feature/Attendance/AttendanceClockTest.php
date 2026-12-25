<?php

use App\Domain\Attendance\Models\AttendancePunch;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\AttendanceRegularisation;
use App\Domain\Attendance\Services\AttendanceClockRepair;
use App\Domain\Attendance\Services\AttendanceProcessor;
use App\Domain\Attendance\Services\AttendanceTimezone;
use App\Domain\Attendance\Services\PunchCorrections;
use App\Domain\Attendance\Services\PunchIngestion;
use App\Domain\Attendance\Services\Regularisations;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Location;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/AttendanceTestHelpers.php';

/*
 * 2026-12-22: attendance is worked out on the employee's attendance clock (location → shift → company → organisation)
 * instead of the server's UTC, and typed or uploaded times are read on that clock (AttendanceTimezone).
 */

beforeEach(function () {
    $this->travelTo('2026-09-24 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->clock = app(AttendanceTimezone::class);
});

function clockEmployee(?string $locationZone, ?string $companyZone): Employee
{
    $company = Company::factory()->create(['timezone' => $companyZone]);
    $location = Location::factory()->create(['company_id' => $company->id, 'timezone' => $locationZone]);

    return app(HireEmployeeAction::class)->handle(['first_name' => 'Clock', 'last_name' => 'Test'], ['joining_date' => '2026-01-01'], ['company_id' => $company->id, 'location_id' => $location->id]);
}

it('reads the attendance clock from the location, then the shift, the company and the organisation', function () {
    $day = Carbon::parse('2026-09-23');

    expect($this->clock->for(clockEmployee('Asia/Dubai', 'Asia/Kolkata'), generalShift(['timezone' => 'Europe/London']), $day))->toBe('Asia/Dubai')
        ->and($this->clock->for(clockEmployee(null, 'Asia/Kolkata'), generalShift(['code' => 'G2', 'timezone' => 'Europe/London']), $day))->toBe('Europe/London')
        ->and($this->clock->for(clockEmployee(null, 'Asia/Singapore'), null, $day))->toBe('Asia/Singapore');

    $this->tenant->update(['timezone' => 'Asia/Tokyo']);
    actAsTenant($this->tenant->refresh());
    expect($this->clock->for(clockEmployee(null, null), null, $day))->toBe('Asia/Tokyo')
        ->and($this->clock->for(clockEmployee('Not/AZone', null), null, $day))->toBe('Asia/Tokyo');
});

it('reads a typed time on the employee clock and works the day out there', function () {
    $employee = clockEmployee(null, null); // no location or company zone: the organisation's India clock
    assignSchedule($employee, weeklySchedule(generalShift())); // 09:00–18:00 India = 03:30–12:30 UTC

    $in = app(PunchIngestion::class)->record($employee, '2026-09-23 09:05:00', 'in', 'manual');
    app(PunchIngestion::class)->record($employee, '2026-09-23 18:10', 'out', 'import');

    expect($in->punched_at->toIso8601String())->toBe('2026-09-23T03:35:00+00:00')
        ->and($in->source_timezone)->toBe('Asia/Kolkata')
        ->and($in->clockTime()->format('H:i'))->toBe('09:05');

    $record = app(AttendanceProcessor::class)->process($employee, '2026-09-23');
    expect($record->timezone)->toBe('Asia/Kolkata')
        ->and($record->scheduled_start->toIso8601String())->toBe('2026-09-23T03:30:00+00:00')
        ->and($record->status)->toBe('present')
        ->and($record->late_minutes)->toBe(0)
        ->and($record->worked_minutes)->toBe(485);
});

it('keeps a time that carries its own offset, and reads a device time on the offset it gives', function () {
    $employee = clockEmployee(null, null);

    [$exact, $readIn] = $this->clock->moment('2026-09-23T04:00:00Z', $employee);
    expect($exact->toIso8601String())->toBe('2026-09-23T04:00:00+00:00')->and($readIn)->toBeNull()
        ->and(AttendanceTimezone::saysOffset('2026-09-23 09:30:00+05:30'))->toBeTrue()
        ->and(AttendanceTimezone::saysOffset('2026-09-23 09:30:00'))->toBeFalse();

    $device = app(PunchIngestion::class)->record($employee, '2026-09-23 09:30:00', 'in', 'biometric', null, 'D-1', ['source_timezone' => '+04:00']);
    expect($device->punched_at->toIso8601String())->toBe('2026-09-23T05:30:00+00:00')->and($device->source_timezone)->toBe('+04:00')
        ->and($device->clockTime()->format('H:i'))->toBe('09:30');

    $web = app(PunchIngestion::class)->record($employee, Carbon::parse('2026-09-23 12:00:00', 'UTC'), 'out', 'web');
    expect($web->punched_at->toIso8601String())->toBe('2026-09-23T12:00:00+00:00')->and($web->source_timezone)->toBeNull();
});

it('reads regularisation times on the employee clock', function () {
    $employee = clockEmployee(null, null);
    assignSchedule($employee, weeklySchedule(generalShift()));

    $request = app(Regularisations::class)->request($employee, '2026-09-23', 'missed_punch', 'Forgot to punch', '2026-09-23 09:10', '2026-09-23 18:05');

    expect($request->requested_in->toIso8601String())->toBe('2026-09-23T03:40:00+00:00')
        ->and($request->requested_out->toIso8601String())->toBe('2026-09-23T12:35:00+00:00')
        ->and($request->source_timezone)->toBe('Asia/Kolkata')
        ->and($request->clockZone())->toBe('Asia/Kolkata');
});

it('puts a punch after local midnight on the next work date', function () {
    $employee = clockEmployee(null, null);
    assignSchedule($employee, weeklySchedule(generalShift()));
    $at = Carbon::parse('2026-09-23 19:00:00', 'UTC'); // 00:30 on the 24th in India

    expect(collect(app(PunchCorrections::class)->daysOf($employee, $at))->map->toDateString()->all())->toBe(['2026-09-24'])
        ->and($this->clock->local($employee, $at)->toDateTimeString())->toBe('2026-09-24 00:30:00');

    $this->travelTo('2026-09-23 20:00:00'); // 01:30 on the 24th in India
    [$today, $from, $to] = $this->clock->today($employee);
    expect($today)->toBe('2026-09-24')
        ->and($from->toIso8601String())->toBe('2026-09-23T18:30:00+00:00')
        ->and($to->toIso8601String())->toBe('2026-09-24T18:29:59+00:00');
});

it('repairs typed and uploaded times kept on UTC, leaving real moments and locked days alone', function () {
    $employee = clockEmployee(null, null);
    assignSchedule($employee, weeklySchedule(generalShift()));
    $ingestion = app(PunchIngestion::class);
    $legacy = fn (string $at, string $direction, string $source, ?string $external = null, array $meta = []) => $ingestion->record($employee, Carbon::parse($at, 'UTC'), $direction, $source, null, $external, $meta);

    // Before 2026-12-22 a typed "09:05" was kept as 09:05 UTC (14:35 in India).
    $typedIn = $legacy('2026-09-23 09:05:00', 'in', 'manual');
    $typedOut = $legacy('2026-09-23 18:10:00', 'out', 'import');
    $web = $legacy('2026-09-22 03:35:00', 'in', 'web');
    $offsetDevice = $legacy('2026-09-22 12:40:00', 'out', 'biometric', 'E-9', ['payload' => ['punched_at' => '2026-09-22T12:40:00Z']]);
    $lockedIn = $legacy('2026-09-21 09:00:00', 'in', 'import');
    $legacy('2026-09-21 18:00:00', 'out', 'import');
    AttendancePunch::query()->update(['source_timezone' => null]);
    $request = AttendanceRegularisation::query()->create(['employee_id' => $employee->id, 'date' => '2026-09-23', 'type' => 'missed_punch', 'reason' => 'Old request', 'requested_in' => Carbon::parse('2026-09-23 09:10:00', 'UTC'), 'requested_out' => null, 'status' => 'pending']);

    $processor = app(AttendanceProcessor::class);
    foreach (['2026-09-21', '2026-09-22', '2026-09-23'] as $date) {
        $processor->process($employee, $date);
    }
    AttendanceRecord::query()->update(['timezone' => 'UTC']);
    DB::table('attendance_records')->whereDate('date', '2026-09-21')->update(['is_locked' => true]);

    $summary = app(AttendanceClockRepair::class)->run()[$this->tenant->id];

    expect($typedIn->refresh()->punched_at->toIso8601String())->toBe('2026-09-23T03:35:00+00:00')
        ->and($typedIn->source_timezone)->toBe('Asia/Kolkata')
        ->and($typedOut->refresh()->punched_at->toIso8601String())->toBe('2026-09-23T12:40:00+00:00')
        ->and($web->refresh()->punched_at->toIso8601String())->toBe('2026-09-22T03:35:00+00:00')
        ->and($offsetDevice->refresh()->punched_at->toIso8601String())->toBe('2026-09-22T12:40:00+00:00')
        ->and($lockedIn->refresh()->punched_at->toIso8601String())->toBe('2026-09-21T09:00:00+00:00')
        ->and($request->refresh()->requested_in->toIso8601String())->toBe('2026-09-23T03:40:00+00:00')
        ->and($summary['punches'])->toBe(2)
        ->and($summary['regularisations'])->toBe(1);

    $day = AttendanceRecord::query()->whereDate('date', '2026-09-23')->first();
    expect($day->timezone)->toBe('Asia/Kolkata')->and($day->late_minutes)->toBe(0)->and($day->status)->toBe('present')
        ->and(AttendanceRecord::query()->whereDate('date', '2026-09-22')->first()->timezone)->toBe('Asia/Kolkata')
        ->and(AttendanceRecord::query()->whereDate('date', '2026-09-21')->first()->timezone)->toBe('UTC');

    // Once only: a second run finds nothing left to read again.
    $again = app(AttendanceClockRepair::class)->run()[$this->tenant->id];
    expect($again['punches'])->toBe(0)->and($again['regularisations'])->toBe(0)->and($again['days'])->toBe(0);
});
