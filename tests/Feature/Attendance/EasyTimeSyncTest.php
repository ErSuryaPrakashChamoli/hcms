<?php

use App\Domain\Attendance\Adapters\EasyTimeAdapter;
use App\Domain\Attendance\Jobs\ProcessAttendanceDay;
use App\Domain\Attendance\Jobs\ProcessAttendanceRange;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendancePunch;
use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Services\EasyTimeSync;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Platform\Services\FeatureFlags;
use App\Filament\Resources\AttendanceDevices\AttendanceDeviceResource;
use App\Filament\Resources\AttendanceDevices\Pages\ManageAttendanceDevices;
use App\Filament\Resources\Tenants\Pages\ListTenants;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

require_once __DIR__.'/AttendanceTestHelpers.php';

/* 2026-12-22: HumIQ reads EasyTime Pro punches (iclock_transaction) into attendance. EasyTime is an in-memory stand-in. */

function easyTimeRow(int $id, string $code, string $at, string $terminal = 'VGU001', string $state = '255'): void
{
    DB::connection('easytime')->table('iclock_transaction')->insert(['id' => $id, 'emp_code' => $code, 'punch_time' => $at, 'punch_state' => $state, 'verify_type' => 15, 'terminal_sn' => $terminal, 'terminal_alias' => 'Floor']);
}

beforeEach(function () {
    $this->travelTo('2026-12-02 12:00:00');
    config(['database.connections.easytime' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
    DB::purge('easytime');
    Schema::connection('easytime')->create('iclock_transaction', function (Blueprint $t) {
        $t->integer('id')->primary();
        $t->string('emp_code');
        $t->dateTime('punch_time');
        $t->string('punch_state')->nullable();
        $t->integer('verify_type')->nullable();
        $t->string('terminal_sn')->nullable();
        $t->string('terminal_alias')->nullable();
        $t->float('latitude')->nullable();
        $t->float('longitude')->nullable();
    });
    Schema::connection('easytime')->create('iclock_terminal', function (Blueprint $t) {
        $t->string('sn');
        $t->string('alias');
        $t->integer('terminal_tz')->nullable();
    });
    DB::connection('easytime')->table('iclock_terminal')->insert([['sn' => 'VGU001', 'alias' => '1st Floor', 'terminal_tz' => 330], ['sn' => 'VGU002', 'alias' => '3rd Floor', 'terminal_tz' => 330]]);

    $this->tenant = provisionTenant();
    $this->operator = platformAdmin();
    app(EasyTimeSync::class)->switchFor($this->tenant, true, $this->operator, 'EasyTime database of this client');
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->employee = Employee::factory()->create(['employee_code' => 'FA0021']);
    $this->device = AttendanceDevice::create(['name' => 'EasyTime', 'code' => 'EASYTIME', 'adapter' => 'easytime', 'status' => 'active', 'settings' => ['sync_from' => '2026-12-01']]);
    $this->sync = app(EasyTimeSync::class);
});

it('reads each EasyTime punch once, on the device clock, from the chosen date, and carries on where it stopped', function () {
    easyTimeRow(1, 'FA0021', '2026-11-30 09:00:00');        // before "Read punches from"
    easyTimeRow(2, 'FA0021', '2026-12-01 09:01:07.0000000');
    easyTimeRow(3, 'FA0021', '2026-12-01 18:05:00', state: '1');
    easyTimeRow(4, 'NOBODY', '2026-12-01 09:30:00');

    $result = $this->sync->sync($this->device);

    expect($result)->toMatchArray(['read' => 3, 'accepted' => 2, 'duplicates' => 0, 'failed' => 1, 'unknown' => ['NOBODY'], 'more' => false, 'error' => null]);
    $first = AttendancePunch::query()->where('employee_id', $this->employee->id)->orderBy('punched_at')->first();
    expect($first->punched_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-01 03:31:07') // 09:01:07 at +05:30
        ->and($first->source_timezone)->toBe('+05:30')
        ->and($first->external_id)->toBe('2@2026-12-01 09:01:07')
        ->and($first->direction)->toBe('auto')
        ->and($first->source_type)->toBe('biometric_device')
        ->and(AttendancePunch::query()->where('employee_id', $this->employee->id)->orderByDesc('punched_at')->value('direction'))->toBe('out')
        ->and(AttendancePunch::query()->whereNull('employee_id')->value('processing_status'))->toBe('failed') // kept to retry
        ->and($this->device->refresh()->sync_state)->toMatchArray(['cursor' => 4, 'from' => '2026-12-01', 'accepted' => 2]);

    // Nothing new: nothing read, and the device is not "heard from" (the silence alert still works).
    $seen = $this->device->last_seen_at;
    $this->travel(5)->minutes();
    expect($this->sync->sync($this->device->refresh())['read'])->toBe(0)
        ->and($this->device->refresh()->last_seen_at->equalTo($seen))->toBeTrue();

    // A punch the device uploaded late has a higher row id: it is still read.
    easyTimeRow(5, 'FA0021', '2026-12-01 13:00:00');
    expect($this->sync->sync($this->device->refresh()))->toMatchArray(['read' => 1, 'accepted' => 1]);

    // Other devices chosen: read again from the date; what is there already is a duplicate.
    $this->device->update(['settings' => ['sync_from' => '2026-12-01', 'terminals' => ['VGU001']]]);
    expect($this->sync->sync($this->device->refresh()))->toMatchArray(['read' => 4, 'accepted' => 0, 'duplicates' => 4])
        ->and(AttendancePunch::query()->count())->toBe(4);
});

it('reads in batches up to the run limit and says there is more', function () {
    config(['humiq.attendance.easytime.batch' => 2]);
    foreach (range(1, 5) as $i) {
        easyTimeRow($i, 'FA0021', '2026-12-01 09:0'.$i.':00');
    }

    expect($this->sync->sync($this->device, 3))->toMatchArray(['read' => 3, 'accepted' => 3, 'more' => true])
        ->and($this->sync->sync($this->device->refresh(), 3))->toMatchArray(['read' => 2, 'accepted' => 2, 'more' => false])
        ->and(AttendancePunch::query()->count())->toBe(5);
});

it('works each employee\'s days out once per read, not once per punch, and the day comes out present', function () {
    Queue::fake();
    easyTimeRow(1, 'FA0021', '2026-12-01 09:01:00');
    easyTimeRow(2, 'FA0021', '2026-12-01 13:00:00');
    easyTimeRow(3, 'FA0021', '2026-12-01 18:05:00');

    $this->sync->sync($this->device);

    Queue::assertNotPushed(ProcessAttendanceDay::class);
    Queue::assertPushed(ProcessAttendanceRange::class, 1);
    Queue::assertPushed(ProcessAttendanceRange::class, fn ($job) => $job->employeeId === $this->employee->id && $job->from === '2026-11-30' && $job->to === '2026-12-01');
});

it('turns the punches into the day on the shift', function () {
    assignSchedule($this->employee, weeklySchedule(generalShift(['timezone' => 'Asia/Kolkata'])));
    easyTimeRow(1, 'FA0021', '2026-12-01 09:01:00');
    easyTimeRow(2, 'FA0021', '2026-12-01 18:05:00');

    $this->sync->sync($this->device);

    $record = AttendanceRecord::query()->where('employee_id', $this->employee->id)->whereDate('date', '2026-12-01')->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('present')
        ->and($record->late_minutes)->toBe(0) // 09:01 on a 09:00 shift, inside the grace
        ->and($record->first_in->utc()->format('H:i'))->toBe('03:31')
        ->and($record->last_out->utc()->format('H:i'))->toBe('12:35');
});

it('keeps the error when EasyTime does not answer and reads from the same row next time', function () {
    easyTimeRow(1, 'FA0021', '2026-12-01 09:01:00');
    Schema::connection('easytime')->rename('iclock_transaction', 'iclock_transaction_gone');

    $result = $this->sync->sync($this->device);

    expect($result['read'])->toBe(0)->and($result['error'])->not->toBeNull()
        ->and($this->device->refresh()->sync_state['error'])->not->toBeNull();

    Schema::connection('easytime')->rename('iclock_transaction_gone', 'iclock_transaction');
    expect($this->sync->sync($this->device->refresh()))->toMatchArray(['read' => 1, 'accepted' => 1, 'error' => null])
        ->and($this->device->refresh()->sync_state['error'])->toBeNull();
});

it('reads EasyTime only for the organisation Markedge switched it on for, one at a time', function () {
    $other = provisionTenant('Other');
    actAsTenant($other);
    $device = AttendanceDevice::create(['name' => 'EasyTime', 'code' => 'EASYTIME', 'adapter' => 'easytime', 'status' => 'active']);
    easyTimeRow(1, 'FA0021', '2026-12-01 09:01:00');

    expect($this->sync->allowed())->toBeFalse()
        ->and(AttendanceDeviceResource::adapterOptions(null))->not->toHaveKey('easytime')
        ->and(fn () => $this->sync->sync($device))->toThrow(RuntimeException::class);

    // Not the organisation's own administrators, and never two organisations at once.
    actAsTenant(null);
    expect(fn () => app(FeatureFlags::class)->setForTenant($other, EasyTimeSync::FEATURE, true, tenantUser($other, ['*']), 'We want it'))->toThrow(RuntimeException::class, 'Only platform operators')
        ->and(fn () => $this->sync->switchFor($other, true, $this->operator, 'Moving EasyTime'))->toThrow(RuntimeException::class, 'Switch it off there first');

    // Moving it: off here, on there (from the platform console, with a reason, on both audit trails).
    Livewire::actingAs($this->operator)->test(ListTenants::class)
        ->callTableAction('easytime', $this->tenant, data: ['enabled' => false, 'reason' => 'Client moved to Other'])->assertHasNoTableActionErrors()
        ->callTableAction('easytime', $other, data: ['enabled' => true, 'reason' => 'Client moved to Other'])->assertHasNoTableActionErrors()
        ->assertNotified('EasyTime switched on');
    expect(app(EasyTimeSync::class)->readers()->pluck('id')->all())->toBe([$other->id]) // a new request
        ->and(AuditEvent::query()->withoutTenancy()->where('action', 'FEATURE_CHANGED')->where('reason', 'Client moved to Other')->count())->toBe(4);

    actAsTenant($other);
    $sync = app(EasyTimeSync::class); // a new request: the switches are read again
    expect($sync->allowed())->toBeTrue()
        ->and($sync->sync($device->refresh()))->toMatchArray(['read' => 1, 'failed' => 1]);
    actAsTenant($this->tenant);
    expect($sync->allowed())->toBeFalse();

    // Switched off everywhere: the scheduled read does nothing.
    actAsTenant(null);
    app(EasyTimeSync::class)->switchFor($other, false, $this->operator, 'Contract ended');
    $this->artisan('humiq:attendance:easytime-sync')->expectsOutputToContain('not switched on')->assertSuccessful();
});

it('gives punches read before their employee was here to the employee once the code is known', function () {
    easyTimeRow(1, 'FA0099', '2026-12-01 09:01:00');
    easyTimeRow(2, 'FA0099', '2026-12-01 18:00:00');
    expect($this->sync->sync($this->device))->toMatchArray(['failed' => 2, 'matched' => 0]);

    // Nobody added: nothing looked at again.
    $this->travel(5)->minutes();
    expect($this->sync->sync($this->device->refresh())['matched'])->toBe(0);

    // The employee joins with that code (or HR records it as the device user id): the next read gives them the punches.
    $this->travel(5)->minutes();
    Queue::fake();
    $joiner = Employee::factory()->create(['employee_code' => 'NEW01', 'device_user_id' => 'FA0099']);
    $this->travel(1)->minutes();
    expect($this->sync->sync($this->device->refresh()))->toMatchArray(['read' => 0, 'matched' => 2])
        ->and(AttendancePunch::query()->where('employee_id', $joiner->id)->where('processing_status', 'normalized')->count())->toBe(2)
        ->and(AttendancePunch::query()->where('processing_status', 'failed')->count())->toBe(0);
    Queue::assertPushed(ProcessAttendanceRange::class, fn ($job) => $job->employeeId === $joiner->id && $job->from === '2026-11-30' && $job->to === '2026-12-01');
});

it('reads from the scheduled command and checks without storing anything', function () {
    easyTimeRow(1, 'FA0021', '2026-12-01 09:01:00');
    easyTimeRow(2, 'NOBODY', '2026-12-01 09:02:00');
    actAsTenant(null);

    $this->artisan('humiq:attendance:easytime-sync', ['--check' => true])->expectsOutputToContain('2 punch(es) to read')->expectsOutputToContain('NOBODY')->assertSuccessful();
    actAsTenant($this->tenant);
    expect(AttendancePunch::query()->count())->toBe(0);
    actAsTenant(null);

    $this->artisan('humiq:attendance:easytime-sync')->expectsOutputToContain('read 2, added 1')->assertSuccessful();
    actAsTenant($this->tenant);
    expect(AttendancePunch::query()->count())->toBe(2);
});

it('offers Read now on the Devices screen and allows one EasyTime device', function () {
    easyTimeRow(1, 'FA0021', '2026-12-01 09:01:00');

    Livewire::test(ManageAttendanceDevices::class)
        ->callTableAction('easytimeRead', $this->device)
        ->assertNotified('1 punch(es) added');
    expect(AttendancePunch::query()->count())->toBe(1);

    Livewire::test(ManageAttendanceDevices::class)
        ->callAction('create', ['name' => 'Second', 'code' => 'ET2', 'adapter' => 'easytime', 'status' => 'active'])
        ->assertHasActionErrors(['adapter']);
});

it('reads EasyTime offsets and punch states', function () {
    expect(EasyTimeAdapter::offset(330))->toBe('+05:30')
        ->and(EasyTimeAdapter::offset(8))->toBe('+08:00')
        ->and(EasyTimeAdapter::offset(-300))->toBe('-05:00')
        ->and(EasyTimeAdapter::offset(null))->toBeNull()
        ->and(EasyTimeAdapter::offset(9999))->toBeNull();

    $punches = (new EasyTimeAdapter)->normalise(['rows' => collect(['0', '1', '2', '3', '4', '5', '255'])->map(fn ($s, $i) => ['id' => $i, 'emp_code' => ' FA1 ', 'punch_time' => '2026-12-01 09:00:00', 'punch_state' => $s])->all()]);
    expect(array_column($punches, 'direction'))->toBe(['in', 'out', 'out', 'in', 'in', 'out', 'auto'])
        ->and($punches[0]['employee_code'])->toBe('FA1')
        ->and($punches[0]['timezone'])->toBeNull();
});
