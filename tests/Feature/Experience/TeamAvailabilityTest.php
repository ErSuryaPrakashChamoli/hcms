<?php

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\Holiday;
use App\Domain\Attendance\Models\HolidayCalendar;
use App\Domain\Attendance\Models\HolidayCalendarRule;
use App\Domain\Attendance\Models\TimeOfficeRequest;
use App\Domain\Attendance\Services\HolidayResolver;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Experience\Services\AvailabilityAnalysis;
use App\Domain\Experience\Services\HomeComposer;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\UserAccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Services\CurrentEmployee;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\Home;
use App\Livewire\Experience\TeamAvailability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Attendance/AttendanceTestHelpers.php';

/* Owner, 2026-12-27: attendance on Home. Today from the first punch only, earlier days as processed, for the
   organisation, a team or oneself, by company and by day, week, month or chosen dates. */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-16 11:00:00', 'Asia/Kolkata')); // a Wednesday
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->manager = employeeWithUser(null, ['attendance.view', 'attendance.approve', 'leave.view', 'leave.approve']);
    [$this->asha, $this->ravi, $this->mina] = [employeeWithUser($this->manager), employeeWithUser($this->manager), employeeWithUser($this->manager)];
    $this->stranger = employeeWithUser();
    $this->schedule = weeklySchedule(generalShift());
    foreach ([$this->manager, $this->asha, $this->ravi, $this->mina, $this->stranger] as $employee) {
        assignSchedule($employee, $this->schedule);
    }
    $this->analysis = app(AvailabilityAnalysis::class);
    $this->day = fn (Employee $e, string $date, string $status, array $extra = []) => AttendanceRecord::create(['employee_id' => $e->id, 'date' => $date, 'status' => $status, 'processed_at' => now()] + $extra);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(CurrentEmployee::class)->forget();
        app(AccessScopes::class)->forget();
    };
    $this->focus = fn ($user, string $view, string $from, ?string $to = null, array $companies = []) => $this->analysis->analyse($user, $view, $companies, ['focus' => [Carbon::parse($from), Carbon::parse($to ?? $from)]]);
});

it('counts today from the first punch only, and never calls anyone absent today', function () {
    punch($this->asha, '2026-12-16 09:40:00', 'in');
    $type = LeaveType::query()->first() ?? LeaveType::create(['name' => 'Casual leave', 'code' => 'CL']);
    LeaveRequest::create(['employee_id' => $this->mina->id, 'leave_type_id' => $type->id, 'from_date' => '2026-12-16', 'to_date' => '2026-12-16', 'days' => 1,
        'dates' => [['date' => '2026-12-16', 'session' => 'full', 'days' => 1]], 'reason' => 'x', 'status' => 'approved']);

    ($this->as)($this->manager->user);
    $data = ($this->focus)($this->manager->user, 'team', '2026-12-16');
    $people = collect($data['people'])->keyBy('id');

    expect($people)->toHaveCount(3)->not->toHaveKey($this->stranger->id)
        ->and($people[$this->asha->id]['day']['state'])->toBe('present')
        ->and($people[$this->asha->id]['day']['in']->format('H:i'))->toBe('09:40')
        ->and($people[$this->asha->id]['day']['late'])->toBe(40)
        ->and($people[$this->ravi->id]['day']['state'])->toBe('not_in')
        ->and($people[$this->mina->id]['day']['state'])->toBe('leave')
        ->and($data['ranges']['focus'])->toMatchArray(['present' => 1, 'not_in' => 1, 'leave' => 1, 'absent' => 0, 'late' => 1, 'early' => 0, 'rate' => null]);

    // Leaving keeps them present, with the time they left. A punch out alone is not a first punch in.
    ($this->as)($this->admin);
    punch($this->asha, '2026-12-16 10:30:00', 'out');
    punch($this->ravi, '2026-12-16 10:30:00', 'out');
    $people = collect(($this->focus)($this->admin, 'organisation', '2026-12-16')['people'])->keyBy('id');
    expect($people[$this->asha->id]['day']['state'])->toBe('present')
        ->and($people[$this->asha->id]['day']['out']->format('H:i'))->toBe('10:30')
        ->and($people[$this->ravi->id]['day']['state'])->toBe('not_in')
        ->and($people)->toHaveKey($this->stranger->id);
});

it('shows on duty, weekly offs and holidays today', function () {
    TimeOfficeRequest::create(['employee_id' => $this->asha->id, 'type' => 'on_duty', 'session' => 'full', 'from_date' => '2026-12-16', 'to_date' => '2026-12-16', 'status' => 'approved', 'reason' => 'Client']);
    $calendar = HolidayCalendar::create(['name' => 'India', 'code' => 'IN', 'year' => 2026]);
    HolidayCalendarRule::create(['name' => 'Everyone', 'holiday_calendar_id' => $calendar->id, 'priority' => 1, 'conditions' => []]);
    $states = fn () => collect(($this->focus)($this->admin, 'organisation', now('Asia/Kolkata')->toDateString())['people'])->pluck('day.state', 'id');

    expect($states()[$this->asha->id])->toBe('duty')->and($states()[$this->ravi->id])->toBe('not_in');
    Holiday::create(['holiday_calendar_id' => $calendar->id, 'date' => '2026-12-16', 'name' => 'Founders day', 'type' => 'public']);
    expect($states()[$this->ravi->id])->toBe('off')->and($states()[$this->asha->id])->toBe('duty');

    // The bulk answer is the one-person answer.
    $bulk = app(HolidayResolver::class)->holidaysOn(Employee::query()->with('person')->get(), Carbon::parse('2026-12-16'));
    expect($bulk[$this->ravi->id]->name)->toBe(app(HolidayResolver::class)->holidayOn($this->ravi, Carbon::parse('2026-12-16'))->name);

    $this->travelTo(Carbon::parse('2026-12-20 11:00:00', 'Asia/Kolkata')); // Sunday
    expect($states()[$this->ravi->id])->toBe('off');
});

it('reads earlier days as attendance decided them', function () {
    ($this->day)($this->asha, '2026-12-14', 'present', ['late_minutes' => 20]);
    ($this->day)($this->asha, '2026-12-15', 'half_day', ['early_leave_minutes' => 90]);
    ($this->day)($this->ravi, '2026-12-14', 'absent');
    ($this->day)($this->ravi, '2026-12-15', 'incomplete');
    ($this->day)($this->mina, '2026-12-14', 'present', ['is_half_day_leave' => true]);
    ($this->day)($this->mina, '2026-12-15', 'unpaid_leave');

    ($this->as)($this->manager->user);
    $data = ($this->focus)($this->manager->user, 'team', '2026-12-14', '2026-12-15');
    expect($data['ranges']['focus'])->toMatchArray(['people' => 6, 'present' => 1, 'half_day' => 2, 'absent' => 1, 'missed' => 1, 'leave' => 1, 'late' => 1, 'early' => 1, 'rate' => 50])
        ->and($data['days']['2026-12-14'])->toMatchArray(['present' => 1, 'half_day' => 1, 'absent' => 1])
        ->and(($this->focus)($this->manager->user, 'team', '2026-12-11')['ranges']['focus'])->toMatchArray(['not_processed' => 3, 'absent' => 0]);

    // Days before joining and after leaving are not theirs.
    $this->ravi->forceFill(['joining_date' => '2026-12-15'])->saveQuietly();
    expect(($this->focus)($this->manager->user, 'team', '2026-12-14', '2026-12-15')['ranges']['focus'])->toMatchArray(['people' => 5, 'absent' => 0]);
});

it('gives the organisation to those who run leave and time office, the team to managers, and oneself to everyone', function () {
    expect(array_keys($this->analysis->views($this->admin)))->toBe(['organisation']);
    foreach ([[['attendance.view', 'leave.manage', 'leave.view'], true], [['attendance.view', 'attendance.manage', 'leave.view'], true], [['attendance.view', 'leave.view', 'analytics.executive'], true],
        [['attendance.view', 'attendance.approve', 'leave.view', 'leave.approve'], false], [['attendance.view', 'attendance.manage'], false], [['leave.manage', 'leave.view'], false]] as [$permissions, $may]) {
        expect($this->analysis->mayOrganisation(tenantUser($this->tenant, $permissions)))->toBe($may);
    }

    ($this->as)($this->manager->user);
    expect(array_keys($this->analysis->views($this->manager->user)))->toBe(['team', 'me'])
        ->and(fn () => ($this->focus)($this->manager->user, 'organisation', '2026-12-16'))->toThrow(AuthorizationException::class);

    ($this->as)($this->asha->user);
    expect(array_keys($this->analysis->views($this->asha->user)))->toBe(['me'])
        ->and(array_column(($this->focus)($this->asha->user, 'me', '2026-12-16')['people'], 'id'))->toBe([$this->asha->id])
        ->and(fn () => ($this->focus)($this->asha->user, 'team', '2026-12-16'))->toThrow(AuthorizationException::class);
});

it('narrows to one or several companies, counts a move on the day, and stays in the viewer\'s scope', function () {
    $home = (int) $this->asha->currentPosition->company_id;
    [$b, $c] = Company::factory()->count(2)->create()->all();
    $move = function (Employee $e, Company $to, string $from) {
        EmployeePosition::query()->where('employee_id', $e->id)->update(['effective_to' => Carbon::parse($from)->subDay()->toDateString()]);
        EmployeePosition::create(['employee_id' => $e->id, 'company_id' => $to->id, 'effective_from' => $from, 'change_type' => 'transfer']);
    };
    $move($this->ravi, $b, '2026-12-15');
    $move($this->mina, $c, '2026-01-01');
    $ids = fn (array $companies, string $from = '2026-12-16') => collect(($this->focus)($this->admin, 'organisation', $from, $from, $companies)['people'])->pluck('id')->sort()->values()->all();

    expect(array_keys($this->analysis->companies($this->admin, 'organisation')))->toEqualCanonicalizing([$home, $b->id, $c->id])
        ->and($ids([$b->id]))->toBe([$this->ravi->id])
        ->and($ids([$b->id, $c->id]))->toBe([$this->ravi->id, $this->mina->id])
        ->and($ids([]))->toHaveCount(5)
        ->and($ids([$b->id], '2026-12-14'))->toBe([])
        ->and(($this->focus)($this->admin, 'organisation', '2026-12-16')['companies'][$home]['headcount'])->toBe(3);

    // HR limited to one company sees that company only.
    $hr = tenantUser($this->tenant, ['attendance.*', 'leave.*']);
    UserAccessScope::create(['user_id' => $hr->id, 'dimension' => 'company', 'scope_id' => $c->id]);
    ($this->as)($hr);
    expect(array_column(($this->focus)($hr, 'organisation', '2026-12-16')['people'], 'id'))->toBe([$this->mina->id])
        ->and(array_keys($this->analysis->companies($hr, 'organisation')))->toBe([$c->id]);
});

it('works the card: views, periods, dates and companies, whatever the browser sends', function () {
    ($this->day)($this->asha, '2026-12-14', 'absent');
    punch($this->ravi, '2026-12-16 09:05:00', 'in');
    ($this->as)($this->manager->user);
    $card = Livewire::withoutLazyLoading()->test(TeamAvailability::class, ['prefer' => 'team']);
    $card->assertOk()->assertSeeInOrder(['Today', 'of 3 present today', 'Last 7 days', 'December to date', 'People'])->assertSee($this->ravi->display_name)
        ->call('filterPeople', 'not_in')->assertDontSee($this->ravi->display_name)->assertSee($this->asha->display_name);
    foreach (['week' => '14 Dec – 16 Dec 2026', 'month' => 'December 2026', 'dates' => '10 Dec – 16 Dec 2026'] as $period => $label) {
        $card->call('setPeriod', $period)->assertSee($label);
    }
    $card->set('from', '2026-12-01')->set('to', '2026-12-05')->assertSee('1 Dec – 5 Dec 2026')->call('step', 1)->assertSee('6 Dec – 10 Dec 2026')
        ->call('setPeriod', 'day')->set('date', '2026-12-14')->assertSee('Mon, 14 Dec 2026')->call('filterPeople', 'absent')->assertSee($this->asha->display_name)
        ->set('date', '2030-01-01')->assertSee('Today')->set('date', 'nonsense')->assertSee('Today')->set('date', '1990-01-01')->assertSee('1 Dec 2024');

    // A view they do not have falls back to their own; an unknown period or company changes nothing.
    $card->call('toToday')->call('setView', 'organisation')->assertSee('of 3 present today')->assertDontSee($this->stranger->display_name)
        ->set('period', 'decade')->assertOk()->set('companies', [999999, 'x', ['y']])->assertSee('of 3 present today')
        ->call('setView', 'me')->assertSee('First punch')->assertDontSee($this->asha->display_name);
});

it('lists whoever needs a look first, and says when nobody was marked present', function () {
    punch($this->asha, '2026-12-16 08:55:00', 'in');
    punch($this->mina, '2026-12-16 09:40:00', 'in');
    ($this->as)($this->manager->user);
    $order = fn ($card) => array_column($card->viewData('people'), 'id');
    $card = Livewire::withoutLazyLoading()->test(TeamAvailability::class, ['prefer' => 'team']);
    expect($order($card))->toBe([$this->ravi->id, $this->mina->id, $this->asha->id]); // not in, late, on time

    ($this->day)($this->asha, '2026-12-14', 'absent');
    ($this->day)($this->ravi, '2026-12-14', 'half_day');
    ($this->day)($this->mina, '2026-12-14', 'present');
    expect($order($card->call('setPeriod', 'week')))->toBe([$this->asha->id, $this->ravi->id, $this->mina->id]); // lowest attendance

    ($this->as)($this->admin);
    $warning = 'Nobody was marked present on these days.';
    Livewire::withoutLazyLoading()->test(TeamAvailability::class, ['prefer' => 'organisation'])->assertDontSee($warning);
    AttendanceRecord::query()->update(['status' => 'absent']);
    Livewire::withoutLazyLoading()->test(TeamAvailability::class, ['prefer' => 'organisation'])->assertDontSee($warning) // people are in today
        ->set('date', '2026-12-15')->assertSee($warning);
});

it('leads Home at full width, and is an ordinary card once moved down', function () {
    $places = function () {
        $html = $this->get(Home::getUrl())->assertOk()->getContent();
        expect(substr_count($html, 'pos-home-card pos-avail"'))->toBe(1);

        return [strpos($html, 'pos-home-card pos-avail"'), strpos($html, 'pos-ws-cols')];
    };
    [$card, $columns] = $places();
    expect($card)->toBeLessThan($columns);

    app(SettingsRepository::class)->set('home.block_order', 'governance,operations', 'Attendance lower');
    [$card, $columns] = $places();
    expect($card)->toBeGreaterThan($columns);
});

it('is on every Home, and can be switched off like any card', function () {
    foreach (HomeComposer::MAIN as $blocks) {
        expect($blocks)->toContain('availability');
    }
    expect(HomeComposer::blockOptions())->toHaveKey('availability');
    foreach ([$this->admin, $this->manager->user, $this->asha->user] as $user) {
        ($this->as)($user);
        $this->get(Home::getUrl())->assertOk()->assertSeeLivewire(TeamAvailability::class);
    }
});

it('asks a steady number of questions however many people there are', function () {
    $count = function () {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        ($this->focus)($this->admin, 'organisation', '2026-12-16');

        return $n;
    };
    $few = $count();
    for ($i = 0; $i < 6; $i++) {
        employeeWithUser($this->manager);
    }
    $before = $count();
    expect($before)->toBeLessThanOrEqual($few + 8);
});

it('gives a CHRO the organisation and a manager everyone below them', function () {
    $chro = tenantUser($this->tenant, []);
    $chro->roles()->attach(Role::query()->where('slug', 'executive')->sole());
    $chro = $chro->fresh();
    expect($this->analysis->mayOrganisation($chro))->toBeTrue()
        ->and($chro->hasPermission('attendance.manage'))->toBeFalse()->and($chro->hasPermission('leave.manage'))->toBeFalse();
    ($this->as)($chro);
    expect(array_keys($this->analysis->views($chro)))->toContain('organisation')
        ->and(collect(($this->focus)($chro, 'organisation', '2026-12-16')['people'])->pluck('id')->all())->toContain($this->asha->id, $this->stranger->id);

    ($this->as)($this->admin);
    $below = employeeWithUser($this->asha);
    ($this->as)($this->manager->user);
    expect(collect(($this->focus)($this->manager->user, 'team', '2026-12-16')['people'])->pluck('id')->all())
        ->toContain($below->id, $this->asha->id)->not->toContain($this->stranger->id);
});

it('lets an admin give the organisation view alone to anyone, for chosen companies', function () {
    $role = Role::factory()->create(['name' => 'Attendance overview']);
    $role->permissions()->sync(app(PermissionRegistry::class)->idsMatching(['attendance.organisation_view']));
    $vp = employeeWithUser();
    expect($this->analysis->mayOrganisation($vp->user))->toBeFalse();
    $vp->user->roles()->attach($role);
    $user = $vp->user->fresh();

    ($this->as)($user);
    expect(array_keys($this->analysis->views($user)))->toBe(['organisation', 'me'])
        ->and($user->hasPermission('attendance.view'))->toBeFalse()->and($user->hasPermission('analytics.executive'))->toBeFalse()
        ->and(collect(($this->focus)($user, 'organisation', '2026-12-16')['people'])->pluck('id')->all())->toContain($this->asha->id, $this->stranger->id);
    Livewire::withoutLazyLoading()->test(TeamAvailability::class)->assertOk()->assertSee('Organisation');

    // Limited to one company none of them is in: nobody else is counted.
    UserAccessScope::create(['user_id' => $user->id, 'dimension' => 'company', 'scope_id' => Company::factory()->create()->id]);
    ($this->as)($user);
    expect(collect(($this->focus)($user, 'organisation', '2026-12-16')['people'])->pluck('id')->all())->not->toContain($this->asha->id)->not->toContain($this->stranger->id);

    $user->roles()->detach($role);
    expect($this->analysis->mayOrganisation($user->fresh()))->toBeFalse();
});
