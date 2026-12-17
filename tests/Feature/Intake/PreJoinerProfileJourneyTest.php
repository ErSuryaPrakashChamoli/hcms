<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Actions\ChangeStatutoryIdentityAction;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Exceptions\ProfileChangeRefused;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\People\Models\Person;
use App\Domain\People\Models\PersonAddress;
use App\Domain\People\Models\ProfileChangeRequest;
use App\Domain\People\Services\ProfileChanges;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\MyCompensation;
use App\Filament\Pages\MyJoining;
use App\Filament\Pages\MyPayslips;
use App\Filament\Pages\MyProfile;
use App\Filament\Pages\People;
use App\Filament\Pages\RunPayroll;
use App\Filament\Resources\Employees\EmployeeResource;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Launch closure, journey 2 (2026-12-17): a pre-joiner edits their own profile before joining day. They sign in with
| broad roles, yet hold only the pre-boarding permissions; they change the parts of their profile the organisation
| opened for self-service, each change saved through the People actions and audited in their name (or waiting for HR
| when the part needs approval); everything else — other people's records, pay, payroll, HR-only facts of their own
| record, parts not opened — stays out of reach, and their own identifiers stay masked unless revealed (audited).
*/

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    $this->company = Company::factory()->create(['name' => 'Acme India']);
    $this->joiner = app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Rao', 'personal_email' => 'asha@home.test'],
        ['joining_date' => '2026-12-21'], ['company_id' => $this->company->id]);
    app(ChangeStatutoryIdentityAction::class)->handle($this->joiner, ['pan' => 'ABCDE1234F'], $this->hr);
    $this->colleague = app(HireEmployeeAction::class)->handle(['first_name' => 'Ravi', 'last_name' => 'Iyer', 'personal_email' => 'ravi@home.test'],
        ['joining_date' => '2026-01-05'], ['company_id' => $this->company->id]);

    // Roles far beyond pre-boarding: the limit, not the roles, decides until joining day.
    $this->user = tenantUser($this->tenant, ['employee.view', 'employee.update', 'employee.self', 'employee.self_sensitive', 'document.own',
        'task.view', 'compensation.view', 'payroll.view', 'payroll.run'], ['email' => 'asha.signin@acme.test']);
    $this->joiner->forceFill(['user_id' => $this->user->id])->save();
    $this->user = $this->user->fresh();

    // The organisation opens contact details (applied at once) and addresses (HR approves) to self-service.
    $matrix = (array) app(SettingsRepository::class)->get('profile.self_edit.sections', config('humiq.settings')['profile.self_edit.sections']);
    $matrix['contact'] = ['editable' => true, 'needs_approval' => false];
    $matrix['addresses'] = ['editable' => true, 'needs_approval' => true];
    app(SettingsRepository::class)->set('profile.self_edit.sections', $matrix, 'Joiners keep their contact details current');
});

it('lets a pre-joiner change the details opened to them, saved through the People action and audited in their name', function () {
    expect($this->joiner->fresh()->lifecycle_state)->toBeIn([LifecycleState::PreEmployee, LifecycleState::Preboarding])->and($this->user->isPreJoiner())->toBeTrue();
    $this->actingAs($this->user);
    $this->get(MyProfile::getUrl())->assertOk()->assertSee('Asha');

    Livewire::test(MyProfile::class)->call('setSection', 'personal')
        ->assertActionVisible('editSection', ['section' => 'contact'])
        ->assertActionHidden('editSection', ['section' => 'identifiers'])
        ->callAction('editSection', ['personal_email' => 'asha.rao@home.test', 'change_comment' => 'New personal e-mail'], ['section' => 'contact'])
        ->assertHasNoActionErrors()
        ->assertNotified('Your profile is updated');

    $request = ProfileChangeRequest::query()->where('employee_id', $this->joiner->id)->sole();
    expect($request->status)->toBe('approved')->and($request->route)->toBe('direct')->and((int) $request->requested_by)->toBe($this->user->id)
        ->and(Person::query()->find($this->joiner->person_id)->personal_email)->toBe('asha.rao@home.test');
    $audit = AuditEvent::query()->where('entity_type', Person::class)->where('entity_id', (string) $this->joiner->person_id)->where('action', 'UPDATE')->latest('id')->firstOrFail();
    expect((int) $audit->actor_id)->toBe($this->user->id)->and($audit->reason)->toContain('New personal e-mail')
        ->and($audit->approval_reference)->toBe($request->reference());
});

it('sends a pre-joiner\'s change that needs approval to HR, never applied by the joiner themself', function () {
    $this->actingAs($this->user);
    $request = app(ProfileChanges::class)->submit($this->joiner->fresh(), $this->user, 'addresses',
        ['current' => ['country_code' => 'IN', 'address_line_1' => '22 MG Road', 'city' => 'Bengaluru'], 'same_as_current' => true], 'Moving to Bengaluru for the job');

    expect($request->status)->toBe('pending')->and(PersonAddress::query()->where('person_id', $this->joiner->person_id)->count())->toBe(0)
        ->and(fn () => app(ProfileChanges::class)->approve($request, $this->user))->toThrow(ProfileChangeRefused::class);

    $this->actingAs($this->hr);
    app(ProfileChanges::class)->approve($request->fresh(), $this->hr, 'Matches the offer letter');
    expect(PersonAddress::query()->where('person_id', $this->joiner->person_id)->where('type', 'current')->value('city'))->toBe('Bengaluru');
    $audit = AuditEvent::query()->where('entity_type', PersonAddress::class)->where('action', 'CREATE')->latest('id')->firstOrFail();
    expect((int) $audit->actor_id)->toBe($this->hr->id)->and($audit->approval_reference)->toBe($request->reference());
});

it('keeps a pre-joiner out of other people\'s records, pay, payroll and the parts of their profile not opened to them', function () {
    $this->actingAs($this->user);
    expect($this->user->hasPermission('employee.view'))->toBeFalse()->and($this->user->hasPermission('compensation.view'))->toBeFalse()
        ->and($this->user->hasPermission('payroll.view'))->toBeFalse()->and($this->user->can('view', $this->colleague))->toBeFalse();

    foreach ([EmployeeResource::getUrl('index'), EmployeeResource::getUrl('view', ['record' => $this->colleague]), People::getUrl(),
        RunPayroll::getUrl(), MyCompensation::getUrl(), MyPayslips::getUrl()] as $url) {
        $this->get($url)->assertRedirect(MyJoining::getUrl());
    }

    $changes = app(ProfileChanges::class);
    expect(fn () => $changes->submit($this->colleague->fresh(), $this->user, 'contact', ['personal_email' => 'x@y.test'], 'Not mine'))
        ->toThrow(ProfileChangeRefused::class, 'your own record only')
        ->and(fn () => $changes->submit($this->joiner->fresh(), $this->user, 'identifiers', ['pan' => 'ZZZZZ9999Z'], 'Typo'))
        ->toThrow(ProfileChangeRefused::class, 'cannot be changed here')
        ->and(fn () => $changes->submit($this->joiner->fresh(), $this->user, 'professional', ['designation_id' => 1], 'Promote me'))
        ->toThrow(ProfileChangeRefused::class);

    // HR-only facts of the joiner's own record cannot ride along with a permitted change.
    ['employee_code' => $code, 'lifecycle_state' => $state] = $this->joiner->fresh()->only(['employee_code', 'lifecycle_state']);
    $changes->submit($this->joiner->fresh(), $this->user, 'contact',
        ['personal_email' => 'asha.again@home.test', 'employee_code' => 'HACK-1', 'joining_date' => '2020-01-01', 'lifecycle_state' => 'active'], 'E-mail');
    $joiner = $this->joiner->fresh();
    expect($joiner->employee_code)->toBe($code)->and($joiner->joining_date->toDateString())->toBe('2026-12-21')
        ->and($joiner->lifecycle_state)->toBe($state);

    // A colleague's request is never shown or withdrawn from the joiner's page.
    $this->actingAs($this->hr);
    $colleagueUser = tenantUser($this->tenant, ['employee.self'], ['email' => 'ravi.signin@acme.test']);
    $this->colleague->forceFill(['user_id' => $colleagueUser->id])->save();
    $theirs = $changes->submit($this->colleague->fresh(), $colleagueUser->fresh(), 'addresses',
        ['current' => ['country_code' => 'IN', 'address_line_1' => '1 Lake View', 'city' => 'Chennai'], 'same_as_current' => true], 'Moved');
    $this->actingAs($this->user);
    Livewire::test(MyProfile::class)->callAction('withdrawChange', [], ['request' => $theirs->id])->assertNotified('Not withdrawn');
    expect($theirs->fresh()->status)->toBe('pending');
});

it('keeps a pre-joiner\'s own identifiers masked, shown in full only through an audited reveal', function () {
    $this->actingAs($this->user);
    $views = fn () => AuditEvent::query()->where('action', 'VIEW')->get()->filter(fn (AuditEvent $e) => ($e->metadata['scope'] ?? null) === 'self_reveal')->count();

    $page = Livewire::test(MyProfile::class)->call('setSection', 'personal')->assertDontSee('ABCDE1234F');
    expect($views())->toBe(0);
    $page->call('reveal', 'pan')->assertSee('ABCDE1234F');
    expect($views())->toBe(1);

    // Without employee.self_sensitive in the pre-boarding list, nothing is revealed.
    config(['humiq.preboarding.permissions' => array_values(array_diff(config('humiq.preboarding.permissions'), ['employee.self_sensitive']))]);
    $limited = User::query()->find($this->user->id);
    $this->actingAs($limited);
    Livewire::test(MyProfile::class)->call('setSection', 'personal')->call('reveal', 'pan')->assertSet('revealed', [])->assertDontSee('ABCDE1234F');
    expect($views())->toBe(1);
});
