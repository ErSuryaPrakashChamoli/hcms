<?php

use App\Domain\Employment\Actions\ConfirmJoiningAction;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Services\ExperienceNavigation;
use App\Domain\Experience\Services\ModuleCatalogue;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\BulkInvitations;
use App\Domain\Identity\Services\RoleGrants;
use App\Domain\Identity\Services\TemporaryPasswords;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\Home;
use App\Filament\Pages\MyJoining;
use App\Filament\Pages\MyProfile;
use App\Filament\Pages\TaskInbox;
use App\Filament\Pages\UpcomingJoiners;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Http\Middleware\LimitPreJoinerPages;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
| HCM programme (pre-boarding access; owner question WRK-7 settled by the go-live brief): a joiner may sign in before
| joining day, but until they join they hold at most the pre-boarding permissions (humiq.preboarding.permissions) and open
| only My joining, My profile and the task inbox — whatever roles they were given. Before this, an invited joiner got
| everything their roles allowed (directory, organisation pages) before day one.
*/

beforeEach(function () {
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    $this->company = Company::factory()->create(['name' => 'Acme India']);
    $this->joiner = app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Rao', 'personal_email' => 'asha@home.test'],
        ['joining_date' => '2026-12-21'], ['company_id' => $this->company->id]);
});

function joinerSignIn(Employee $joiner, array $permissions): User
{
    $user = tenantUser(test()->tenant, $permissions, ['email' => 'asha.signin@acme.test']);
    $joiner->forceFill(['user_id' => $user->id])->save();

    return $user->fresh();
}

it('limits a joiner to the pre-boarding permissions and pages until they join, whatever their roles', function () {
    $user = joinerSignIn($this->joiner, ['employee.view', 'employee.update', 'employee.self', 'task.view', 'document.own']);

    expect($user->isPreJoiner())->toBeTrue()
        ->and($user->hasPermission('employee.view'))->toBeFalse()->and($user->can('employee.update'))->toBeFalse()
        ->and($user->hasPermission('employee.self'))->toBeTrue()->and($user->hasPermission('task.view'))->toBeTrue();

    $this->actingAs($user);
    $this->get(Home::getUrl())->assertRedirect(MyJoining::getUrl());
    $this->get(EmployeeResource::getUrl('index'))->assertRedirect(MyJoining::getUrl());
    $this->get(MyJoining::getUrl())->assertOk()->assertSee('Welcome, Asha')->assertSee('Monday, 21 December 2026')->assertSee('Acme India');
    $this->get(MyProfile::getUrl())->assertOk();
    $this->get(TaskInbox::getUrl())->assertOk();
    // The menu offers only those pages (launch closure 2026-12-17: it listed People, Organisation, Services …, each of
    // which sent the joiner back to My joining).
    $routes = collect(app(ModuleCatalogue::class)->for($user))->pluck('route');
    expect($routes)->not->toBeEmpty()->and($routes->diff(LimitPreJoinerPages::allowed())->all())->toBe([])
        ->and(app(ExperienceNavigation::class)->sections($user))->not->toContain('organisation')->not->toContain('services')->not->toContain('communication');

    // Joining lifts the limit: the roles decide again.
    $this->travelTo('2026-12-21 10:00:00');
    app(ConfirmJoiningAction::class)->handle($this->joiner->fresh(), '2026-12-21', 'Joined');
    $joined = $user->fresh();
    expect($joined->isPreJoiner())->toBeFalse()->and($joined->hasPermission('employee.view'))->toBeTrue();
    $this->actingAs($joined)->get(MyJoining::getUrl())->assertForbidden();
});

it('shows the joiner what is still needed, without the approval\'s internals', function () {
    app(SettingsRepository::class)->set('documents.block_joining_without_mandatory', true, 'test');
    $user = joinerSignIn($this->joiner, ['employee.self', 'document.own']);
    $this->actingAs($user);

    Livewire::test(MyJoining::class)->assertOk()->assertSee('Before you join')->assertSee('Mandatory documents uploaded');
    expect(collect((new MyJoining)->requirements())->pluck('label')->all())->toContain('Mandatory documents uploaded');
});

it('lets roles decide when the organisation chooses, and never limits a Tenant Super Admin', function () {
    $user = joinerSignIn($this->joiner, ['employee.view']);
    app(SettingsRepository::class)->set('employee.joining.preboarding_access', 'full', 'Joiners use the workspace before day one');
    expect($user->fresh()->isPreJoiner())->toBeFalse()->and($user->fresh()->hasPermission('employee.view'))->toBeTrue();

    app(SettingsRepository::class)->set('employee.joining.preboarding_access', 'limited', 'Back to the default');
    $admin = tenantUser($this->tenant, [], ['email' => 'founder@acme.test']);
    $admin->roles()->attach(Role::query()->where('slug', RoleGrants::SUPER_ADMIN)->sole());
    $founder = app(HireEmployeeAction::class)->handle(['first_name' => 'Founder', 'last_name' => 'Test'], ['joining_date' => '2027-01-04'], ['company_id' => $this->company->id]);
    $founder->forceFill(['user_id' => $admin->id])->save();
    expect($admin->fresh()->isPreJoiner())->toBeFalse();
});

it('invites a joiner to pre-boarding at the personal e-mail from Upcoming joiners, and says why when it cannot', function () {
    Livewire::test(UpcomingJoiners::class)->callAction(TestAction::make('inviteToPreboarding')->table($this->joiner))->assertHasNoActionErrors();

    $user = User::query()->where('email', 'asha@home.test')->sole();
    expect($user->status)->toBe(UserStatus::Invited)->and($this->joiner->fresh()->user_id)->toBe($user->id);
    // Launch closure 2026-12-17 (hands-on journey 2): the invitation gave no role, so the joiner held no permission and
    // My profile answered 403. It gives the Employee role, as every other invitation does; pre-boarding caps it.
    expect($user->roles()->pluck('slug')->all())->toBe(['employee'])
        ->and($user->fresh()->isPreJoiner())->toBeTrue()
        ->and($user->fresh()->hasPermission('employee.self'))->toBeTrue()
        ->and($user->fresh()->hasPermission('employee.view'))->toBeFalse();
    // At the first sign-in the joiner chooses their own password (the invitation's is temporary); then My profile opens.
    $this->actingAs($user->fresh());
    $this->get(MyProfile::getUrl())->assertRedirect();
    app(TemporaryPasswords::class)->replace($user->fresh(), 'Joiner-chosen-2026!');
    // The password change ends the sessions opened before it, so the joiner signs in again: a new session.
    $this->flushSession();
    $this->actingAs($user->fresh());
    $this->get(MyProfile::getUrl())->assertOk();
    $this->get(TaskInbox::getUrl())->assertOk();
    $this->get(EmployeeResource::getUrl('index'))->assertRedirect(MyJoining::getUrl());
    $this->actingAs($this->hr);

    $nobody = app(HireEmployeeAction::class)->handle(['first_name' => 'No', 'last_name' => 'Mail'], ['joining_date' => '2026-12-28'], ['company_id' => $this->company->id]);
    Livewire::test(UpcomingJoiners::class)->callAction(TestAction::make('inviteToPreboarding')->table($nobody))->assertNotified('Not allowed');
    expect($nobody->fresh()->user_id)->toBeNull()
        ->and(app(BulkInvitations::class)->refusal($nobody->fresh(), 'new', $this->hr))->toBe('No work or personal e-mail on file.');
});
