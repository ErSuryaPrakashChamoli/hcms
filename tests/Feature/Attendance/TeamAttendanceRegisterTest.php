<?php

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Services\TeamAttendanceRegister;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Identity\Models\UserAccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Services\CurrentEmployee;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Models\TenantSetting;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\TeamAttendance;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/* A manager's monthly team attendance register: days × the manager's own people with the attendance calendar's codes,
   totals per person from PaidDayTally, the team worked out on the server, and an audited, permission-gated download. */

beforeEach(function () {
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->manager = employeeWithUser(null, ['attendance.team_register', 'attendance.team_export', 'task.view']);
    $this->asha = employeeWithUser($this->manager);
    $this->ravi = employeeWithUser($this->manager);
    $this->below = employeeWithUser($this->asha);
    $this->stranger = employeeWithUser();
    $this->register = app(TeamAttendanceRegister::class);
    app(SettingsRepository::class)->set('attendance.team_register.indirect', false, 'test'); // direct reports only, unless a test says otherwise

    $day = fn ($employee, string $date, string $status, array $extra = []) => AttendanceRecord::create(['employee_id' => $employee->id, 'date' => $date, 'status' => $status, 'processed_at' => now()] + $extra);
    $day($this->asha, '2026-11-02', 'present');
    $day($this->asha, '2026-11-03', 'absent');
    $day($this->asha, '2026-11-04', 'half_day');
    $day($this->asha, '2026-11-05', 'leave');
    $day($this->asha, '2026-11-06', 'unpaid_leave');
    $day($this->asha, '2026-11-07', 'weekly_off');
    // A half-day holiday: the first half worked, the second half off.
    $day($this->asha, '2026-11-09', 'present', ['calculation_basis' => ['half_holiday' => 'second_half', 'half_statuses' => ['first_half' => 'present', 'second_half' => 'holiday']]]);
    $day($this->below, '2026-11-02', 'present');
    $day($this->stranger, '2026-11-02', 'present');
    $day($this->asha, '2026-12-01', 'present');

    $this->actingAs($this->manager->user);
    app(CurrentEmployee::class)->forget();
});

it('lists the manager\'s direct reports with their codes and totals, never anyone else', function () {
    $register = $this->register->register($this->manager->user, '2026-11');
    $rows = collect($register['rows'])->keyBy('employee_id');

    expect($rows->keys()->sort()->values()->all())->toBe(collect([$this->asha->id, $this->ravi->id])->sort()->values()->all())
        ->and($register['days'])->toHaveCount(30)->and($register['label'])->toBe('November 2026')
        ->and($rows[$this->asha->id]['cells'])->toMatchArray(['2026-11-01' => '–', '2026-11-02' => 'P', '2026-11-03' => 'A', '2026-11-04' => 'HD', '2026-11-05' => 'L',
            '2026-11-06' => 'LWP', '2026-11-07' => 'WO', '2026-11-09' => 'P/HO'])
        ->and($rows[$this->asha->id]['totals'])->toEqual(['present' => 2.0, 'paid_leave' => 1.0, 'unpaid_leave' => 1.0, 'absent' => 1.5, 'half_days' => 1])
        ->and(array_unique($rows[$this->ravi->id]['cells']))->toBe(['2026-11-01' => '–']);

    // The current month: days ahead are blank; days before joining are blank too.
    $december = collect($this->register->register($this->manager->user, '2026-12')['rows'])->keyBy('employee_id');
    expect($december[$this->asha->id]['cells'])->toMatchArray(['2026-12-01' => 'P', '2026-12-02' => '–', '2026-12-14' => '–', '2026-12-15' => '', '2026-12-31' => '']);
    $this->ravi->forceFill(['joining_date' => '2026-12-10'])->saveQuietly();
    expect(collect($this->register->register($this->manager->user, '2026-12')['rows'])->firstWhere('employee_id', $this->ravi->id)['cells'])
        ->toMatchArray(['2026-12-09' => '', '2026-12-10' => '–']);

    expect(fn () => $this->register->register($this->manager->user, '2027-01'))->toThrow(RuntimeException::class, 'Choose a month')
        ->and(fn () => $this->register->register($this->manager->user, '2024-10'))->toThrow(RuntimeException::class, 'Choose a month')
        ->and(fn () => $this->register->register($this->stranger->user, '2026-11'))->toThrow(RuntimeException::class, 'cannot see');
});

it('lists the people below unless switched off, and the access scope always has the last word', function () {
    expect($this->register->teamIds($this->manager->user))->not->toContain($this->below->id);
    TenantSetting::query()->where('key', 'attendance.team_register.indirect')->delete();
    app(SettingsRepository::class)->forget(); // on is the default (owner, 2026-12-27)
    expect($this->register->teamIds($this->manager->user))->toContain($this->below->id, $this->asha->id, $this->ravi->id)
        ->not->toContain($this->manager->id)->not->toContain($this->stranger->id);

    // Scoped to a company none of them is in: direct reports stay (they report to the manager), the person below goes.
    UserAccessScope::create(['user_id' => $this->manager->user->id, 'dimension' => 'company', 'scope_id' => Company::factory()->create()->id]);
    app(AccessScopes::class)->forget();
    expect($this->register->teamIds($this->manager->user))->toBe(collect([$this->asha->id, $this->ravi->id])->sort()->values()->all());

    // A report who leaves the team is no longer listed.
    $this->ravi->reportingRelationships()->update(['effective_to' => '2026-12-01']);
    app(AccessScopes::class)->forget();
    expect($this->register->teamIds($this->manager->user))->toBe([$this->asha->id]);
});

it('downloads the register only with the export right, safe for spreadsheets and audited', function () {
    $this->asha->person->forceFill(['first_name' => '=HYPERLINK("x")', 'preferred_name' => null])->saveQuietly();
    $csv = $this->register->csv($this->manager->user, '2026-11');
    $lines = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));

    expect($lines[0][0])->toBe('Employee code')->and($lines[0][2])->toBe('01 Sun')->and(array_slice($lines[0], -5))->toBe(['Present', 'Leave', 'Unpaid leave', 'Absent', 'Half days'])
        ->and($lines)->toHaveCount(3)
        ->and(collect($lines)->pluck(1)->filter(fn ($name) => str_contains((string) $name, 'HYPERLINK'))->first())->toStartWith("'");

    $audit = AuditEvent::query()->where('action', AuditAction::Export->value)->where('module', 'attendance')->latest('id')->first();
    expect($audit->metadata)->toMatchArray(['export' => 'team_attendance_register', 'month' => '2026-11', 'rows' => 2])
        ->and($audit->actor_id)->toBe($this->manager->user->id);

    $viewOnly = employeeWithUser(null, ['attendance.team_register']);
    employeeWithUser($viewOnly);
    expect($this->register->mayView($viewOnly->user))->toBeTrue()
        ->and(fn () => $this->register->csv($viewOnly->user, '2026-11'))->toThrow(RuntimeException::class, 'cannot download');
});

it('shows managers the page and the download, and keeps everyone else out', function () {
    Filament::getPanel('admin')->boot();
    Livewire::test(TeamAttendance::class)->assertOk()->assertSee('Team attendance')->assertSee($this->asha->person->display_name)
        ->assertDontSee($this->stranger->person->display_name)
        ->set('month', '2026-11')->assertSee('P/HO')
        ->assertActionVisible('download')
        ->callAction('download')->assertFileDownloaded('team-attendance-2026-11.csv');

    expect(config('humiq.roles.manager.permissions'))->toContain('attendance.team_register', 'attendance.team_export');

    $this->actingAs($this->stranger->user);
    $this->get(TeamAttendance::getUrl())->assertForbidden();
    $this->actingAs($this->asha->user);
    $this->get(TeamAttendance::getUrl())->assertForbidden();
});
