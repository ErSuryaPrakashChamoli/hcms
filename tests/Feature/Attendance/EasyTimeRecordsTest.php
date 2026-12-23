<?php

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Services\EasyTimeSync;
use App\Domain\Employment\Models\Employee;
use App\Filament\Pages\EasyTimeRecords;
use App\Filament\Pages\TimeOfficeDesk;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/* 2026-12-22: EasyTime Pro's own records on Attendance → EasyTime, read-only. EasyTime is an in-memory stand-in. */

function easyTimeRecordsDatabase(): void
{
    config(['database.connections.easytime' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
    DB::purge('easytime');
    $schema = Schema::connection('easytime');
    $schema->create('iclock_transaction', function (Blueprint $t) {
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
    $schema->create('iclock_terminal', function (Blueprint $t) {
        $t->string('sn');
        $t->string('alias');
        $t->integer('terminal_tz')->nullable();
        $t->string('ip_address')->nullable();
        $t->dateTime('last_activity')->nullable();
        $t->integer('user_count')->nullable();
        $t->integer('transaction_count')->nullable();
    });
    $schema->create('personnel_employee', function (Blueprint $t) {
        $t->string('emp_code');
        $t->string('first_name')->nullable();
        $t->string('last_name')->nullable();
        $t->integer('department_id')->nullable();
        $t->date('hire_date')->nullable();
        $t->boolean('is_active')->default(true);
        $t->string('ssn')->nullable();
    });
    $schema->create('personnel_department', function (Blueprint $t) {
        $t->integer('id');
        $t->string('dept_name');
    });
    $db = DB::connection('easytime');
    $db->table('iclock_terminal')->insert(['sn' => 'VGU001', 'alias' => '1st Floor', 'terminal_tz' => 330, 'ip_address' => '192.168.1.136', 'last_activity' => '2026-12-02 11:58:00', 'user_count' => 2, 'transaction_count' => 3]);
    $db->table('personnel_department')->insert(['id' => 1, 'dept_name' => 'Finance']);
    $db->table('personnel_employee')->insert([
        ['emp_code' => 'FA0021', 'first_name' => 'Asha', 'last_name' => 'Rao', 'department_id' => 1, 'hire_date' => '2024-04-01', 'is_active' => true, 'ssn' => 'SECRET-1'],
        ['emp_code' => 'NOBODY', 'first_name' => 'Ravi', 'last_name' => 'Kumar', 'department_id' => 1, 'hire_date' => null, 'is_active' => true, 'ssn' => 'SECRET-2'],
    ]);
}

function easyTimeRecordsPunch(int $id, string $code, string $at, int $verify = 15): void
{
    DB::connection('easytime')->table('iclock_transaction')->insert(['id' => $id, 'emp_code' => $code, 'punch_time' => $at, 'punch_state' => '255', 'verify_type' => $verify, 'terminal_sn' => 'VGU001', 'terminal_alias' => '1st Floor']);
}

beforeEach(function () {
    $this->travelTo('2026-12-02 12:00:00');
    easyTimeRecordsDatabase();
    $this->tenant = provisionTenant();
    app(EasyTimeSync::class)->switchFor($this->tenant, true, platformAdmin(), 'EasyTime database of this client');
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->employee = Employee::factory()->create(['employee_code' => 'FA0021']);
    $this->device = AttendanceDevice::create(['name' => 'EasyTime', 'code' => 'EASYTIME', 'adapter' => 'easytime', 'status' => 'active', 'settings' => ['sync_from' => '2026-12-01']]);

    easyTimeRecordsPunch(1, 'FA0021', '2026-12-02 09:01:07');
    easyTimeRecordsPunch(2, 'NOBODY', '2026-12-02 09:05:00', verify: 1);
    easyTimeRecordsPunch(3, 'FA0021', '2026-12-01 18:00:00');
    app(EasyTimeSync::class)->sync($this->device);
    easyTimeRecordsPunch(4, 'FA0021', '2026-12-02 11:30:00'); // not read yet
});

it('shows today\'s EasyTime punches with what HumIQ made of each', function () {
    Livewire::test(EasyTimeRecords::class)
        ->assertOk()
        ->assertSee('1st Floor')->assertSee('192.168.1.136')
        ->assertSee('02 Dec 2026, 09:01:07')->assertSee('Asha Rao')->assertSee('Face')->assertSee('Fingerprint')
        ->assertSee('Added')->assertSee($this->employee->refresh()->load('person')->display_name)
        ->assertSee('Unknown code')
        ->assertSee('Not read yet')
        ->assertDontSee('01 Dec 2026, 18:00:00'); // only today until the date is changed

    Livewire::test(EasyTimeRecords::class)
        ->filterTable('date', ['from' => '2026-12-01', 'until' => '2026-12-01'])
        ->assertSee('01 Dec 2026, 18:00:00')->assertDontSee('02 Dec 2026, 09:01:07');

    Livewire::test(EasyTimeRecords::class)
        ->searchTable('Ravi')
        ->assertSee('NOBODY')->assertDontSee('Asha Rao');
});

it('shows EasyTime\'s employees with the HumIQ employee each code belongs to, never their identity numbers', function () {
    Livewire::withQueryParams(['show' => 'employees'])->test(EasyTimeRecords::class)
        ->assertOk()
        ->assertSee('Asha Rao')->assertSee('Finance')->assertSee('FA0021 · ')
        ->assertSee('Ravi Kumar')->assertSee('Not in HumIQ')
        ->assertSee('02 Dec 2026, 11:30')
        ->assertDontSee('SECRET-1');
});

it('is there only where EasyTime is switched on, for whoever manages attendance', function () {
    expect(EasyTimeRecords::canAccess())->toBeTrue();
    $desk = Livewire::test(TimeOfficeDesk::class)->assertOk();
    expect(collect($desk->instance()->deskSections())->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->all())->toContain('EasyTime records');

    $this->actingAs(tenantUser($this->tenant, ['attendance.view']));
    expect(EasyTimeRecords::canAccess())->toBeFalse();
    Livewire::test(EasyTimeRecords::class)->assertForbidden();

    $other = provisionTenant('Other');
    actAsTenant($other);
    $this->actingAs(tenantUser($other, ['*']));
    expect(EasyTimeRecords::canAccess())->toBeFalse();
    Livewire::test(EasyTimeRecords::class)->assertForbidden();
});

it('says so when EasyTime does not answer', function () {
    Schema::connection('easytime')->rename('iclock_transaction', 'iclock_transaction_gone');

    Livewire::test(EasyTimeRecords::class)->assertOk()->assertSee('EasyTime did not answer');
});
