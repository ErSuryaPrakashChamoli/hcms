<?php

use App\Domain\Attendance\Models\Shift;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Actions\ConfirmJoiningAction;
use App\Domain\Employment\Exceptions\JoiningNotReady;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoinerChecks;
use App\Domain\Employment\Services\JoinerRecord;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\EmployeeTimelineEntry;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\CheckJoiner;
use App\Filament\Pages\UpcomingJoiners;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\Employees\RelationManagers\DocumentsRelationManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

require_once __DIR__.'/RecruitmentTestHelpers.php';
require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/*
 * Owner, 2026-12-19: HR checks everything recruitment handed over before the person becomes an employee, and corrects what is
 * wrong there and then (JoinerChecks, "Check details"). Every identifier here is made up.
 */

const JCT_PAN = 'ABCDE1234F';

function jctDetails(array $overrides = []): array
{
    return array_replace([
        'personal' => ['nationality' => 'Indian', 'marital_status' => 'single', 'is_fresher' => false],
        'address' => [['type' => 'current', 'address_line_1' => '12 Test Street', 'city' => 'Bengaluru', 'state_code' => 'KA', 'postal_code' => '560001', 'country_code' => 'IN']],
        'emergency_contact' => [['name' => 'Kiran Verma', 'relation' => 'spouse', 'phone' => '+91 98100 00002']],
        'family' => [['name' => 'Kiran Verma', 'relation' => 'spouse', 'gender' => 'male', 'is_dependent' => true]],
        'education' => [['qualification' => 'B.Tech', 'institution' => 'Sample Institute', 'year_of_completion' => 2018, 'is_highest' => true]],
        'previous_employment' => [['employer' => 'Example Systems', 'designation' => 'Engineer', 'from_date' => '2018-07-01', 'to_date' => '2026-11-30']],
        'statutory' => ['pan' => JCT_PAN, 'uan' => '100200300400'],
    ], $overrides);
}

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-12-18 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->company = Company::factory()->create(['code' => 'ACME', 'name' => 'Acme India']);
    $this->engineering = Department::factory()->create(['code' => 'ENG', 'name' => 'Engineering']);
    $this->rms = rmsConnection([$this->company->id], 'handed_over');
    $this->send = function (string $eventId, array $overrides = [], string $type = 'candidate.handed_over') {
        $data = rmsPayload(['position' => array_replace(['location' => null, 'designation' => null, 'employment_type' => null], $overrides['position'] ?? []),
            'handover' => ['reference' => 'HO-0001', 'handed_over_at' => '2026-12-18T09:00:00Z', 'preboarding_completed_at' => '2026-12-17T09:00:00Z']] + $overrides);
        $body = rmsBody($eventId, $type, $data);
        actAsTenant(null);
        $this->call('POST', '/api/v1/integrations/rms/events', [], [], [], $this->transformHeadersToServerVars(rmsHeaders($this->rms, $body, $eventId)), $body)->assertStatus(202);
        $this->flushHeaders();
        actAsTenant($this->tenant);
        $this->travel(1)->minutes();

        return Employee::query()->where('source', 'rms')->latest('id')->firstOrFail();
    };
    $this->hr = tenantUser($this->tenant, ['employee.*', 'document.*', 'compensation.view', 'company.view']);
    $this->checks = app(JoinerChecks::class);
    $this->states = fn (Employee $e): array => array_map(fn (array $s) => $s['state'], $this->checks->sections($e));
    $this->page = function (Employee $employee, $user = null) {
        $this->actingAs($user ?? $this->hr);
        Filament::getPanel('admin')->boot();

        return Livewire::withQueryParams(['employee' => $employee->id])->test(CheckJoiner::class);
    };
    $this->correct = fn ($page, string $section, array $data, ?int $id = null) => $page->callAction(
        TestAction::make('correct')->arguments(['section' => $section] + ($id === null ? [] : ['id' => $id])), $data);
});

it('does not let a joiner from recruitment join, by any way, until HR has checked every section', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    expect(($this->states)($employee))->toBe(['employment' => 'open', 'personal' => 'open', 'address' => 'open', 'emergency_contact' => 'open', 'family' => 'open',
        'education' => 'open', 'previous_employment' => 'open', 'statutory' => 'open', 'documents' => 'checked']);

    expect(fn () => app(ConfirmJoiningAction::class)->handle($employee, '2026-12-18'))->toThrow(JoiningNotReady::class, 'Check details): Employment details')
        ->and(fn () => app(LifecycleEngine::class)->transition($employee, LifecycleState::Joined, '2026-12-18', 'Skip the check'))->toThrow(JoiningNotReady::class)
        ->and($employee->refresh()->lifecycle_state->isPreJoining())->toBeTrue();

    $sections = $this->checks->sections($employee);
    $this->checks->confirm($employee, ['personal' => $sections['personal']['fingerprint']], $this->hr);
    expect(fn () => app(ConfirmJoiningAction::class)->handle($employee->refresh(), '2026-12-18'))->toThrow(JoiningNotReady::class, 'Employment details, Address');

    // Joining on another day than planned moves the plan's dates; what was checked stays checked.
    rmsDetailsChecked($employee);
    expect(app(ConfirmJoiningAction::class)->handle($employee->refresh(), '2026-12-18')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('asks for a section again when anything in it changes after the check, whoever changed it', function () {
    $employee = rmsDetailsChecked(($this->send)('evt-1', ['onboarding' => jctDetails()]));
    expect($this->checks->open($employee))->toBe([]);

    // The same hand-over again changes nothing; a changed one reopens just that section.
    ($this->send)('evt-2', ['onboarding' => jctDetails()]);
    expect($this->checks->open($employee))->toBe([]);
    ($this->send)('evt-3', ['onboarding' => jctDetails(['statutory' => ['pan' => 'FGHIJ5678K', 'uan' => '100200300400']])], 'candidate.updated');
    expect(($this->states)($employee)['statutory'])->toBe('changed')->and($this->checks->open($employee))->toBe(['KYC and statutory details']);

    $employee->person->update(['nationality' => 'Nepali']);
    $employee->person->familyMembers()->delete();
    expect(($this->states)($employee))->toMatchArray(['personal' => 'changed', 'family' => 'empty', 'address' => 'checked']);
});

it('confirms only what the person saw, only with the right, and only inside their access', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $seen = fn (string $section) => [$section => (string) $this->checks->sections($employee)[$section]['fingerprint']];
    $old = $seen('personal');
    $employee->person->update(['nationality' => 'Nepali']);
    expect(fn () => $this->checks->confirm($employee, $old, $this->hr))->toThrow(RuntimeException::class, 'changed while you were looking at it');

    $viewer = tenantUser($this->tenant, ['employee.view']);
    $lifecycle = tenantUser($this->tenant, ['employee.view', 'employee.lifecycle']);
    $elsewhere = tenantUser($this->tenant, ['employee.*']);
    app(AccessScopes::class)->assign($elsewhere, ['company' => [Company::factory()->create()->id]]);
    expect(fn () => $this->checks->confirm($employee, $seen('personal'), $viewer))->toThrow(RuntimeException::class, 'lifecycle right')
        ->and(fn () => $this->checks->confirm($employee, $seen('personal'), $elsewhere))->toThrow(RuntimeException::class, 'outside your access')
        ->and(fn () => $this->checks->confirm($employee, $seen('statutory'), $lifecycle))->toThrow(RuntimeException::class, 'statutory numbers')
        ->and($this->checks->confirm($employee, $seen('personal'), $lifecycle))->toBe(['Personal details']);

    $entry = EmployeeTimelineEntry::query()->where('title', 'Joining details checked')->sole();
    expect($entry->description)->toBe('Personal details.');
});

it('leaves everyone else as before: switched off, entered by HR, or a returning employee', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    RecruitmentHandOver::query()->sole()->update(['returning' => true]);
    expect($this->checks->applies($employee))->toBeFalse();
    RecruitmentHandOver::query()->sole()->update(['returning' => false]);
    expect(array_column(app(JoiningReadiness::class)->requirements($employee), 'key'))->toBe(['checked']);

    app(SettingsRepository::class)->set(JoinerChecks::SETTING, false, 'Not needed here');
    expect(app(JoiningReadiness::class)->requirements($employee))->toBe([])->and($this->checks->applies(activeEmployee()))->toBeFalse();
});

it('shows every detail with the numbers whole to those who may see them, records that, and only names them to others', function () {
    $employee = ($this->send)('evt-1', ['position' => ['department' => 'Engineering'], 'onboarding' => jctDetails()]);

    ($this->page)($employee)->assertOk()->assertSee(['Asha', 'Engineering', 'Acme India', '07 Jan 2027', 'Sample Institute', 'Example Systems', 'Karnataka', JCT_PAN, '100200300400', '₹12,00,000'])
        ->assertActionHidden('markJoined');
    expect(AuditEvent::query()->where('action', AuditAction::View)->where('reason', 'joining_check')->count())->toBe(1);

    ($this->page)($employee, tenantUser($this->tenant, ['employee.view', 'employee.lifecycle']))->assertOk()->assertSee(['Recorded', 'Someone who may see statutory numbers checks this section.'])
        ->assertDontSee([JCT_PAN, '100200300400', '12,00,000'])
        ->assertActionHidden(TestAction::make('correct')->arguments(['section' => 'statutory']))
        ->assertActionHidden(TestAction::make('correct')->arguments(['section' => 'personal']));
    expect(AuditEvent::query()->where('action', AuditAction::View)->where('reason', 'joining_check')->count())->toBe(1);
});

it('opens only for people who bring joiners in, and only for a joiner whose details are to be checked', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $this->actingAs($this->hr);
    Filament::getPanel('admin')->boot();
    Livewire::test(UpcomingJoiners::class)->assertTableActionVisible('checkDetails', $employee)->assertTableActionHasUrl('checkDetails', CheckJoiner::getUrl(['employee' => $employee->id]), $employee);

    $elsewhere = tenantUser($this->tenant, ['employee.*']);
    app(AccessScopes::class)->assign($elsewhere, ['company' => [Company::factory()->create()->id]]);
    $this->actingAs(tenantUser($this->tenant, ['employee.view']))->get(CheckJoiner::getUrl(['employee' => $employee->id]))->assertForbidden();
    $this->actingAs($elsewhere)->get(CheckJoiner::getUrl(['employee' => $employee->id]))->assertNotFound();
    $this->actingAs($this->hr)->get(CheckJoiner::getUrl(['employee' => activeEmployee()->id]))->assertNotFound();
    $this->actingAs($this->hr)->get(CheckJoiner::getUrl(['employee' => $employee->id]))->assertOk();
});

it('corrects personal and statutory details on the spot and asks for the check afterwards', function () {
    $employee = rmsDetailsChecked(($this->send)('evt-1', ['onboarding' => jctDetails()]));
    $page = ($this->page)($employee)->assertSee('Everything is checked');

    ($this->correct)($page, 'personal', ['last_name' => 'Verma-Rao', 'date_of_birth' => '1995-03-04'])->assertHasNoActionErrors()->assertNotified('Corrected');
    ($this->correct)($page, 'statutory', ['pan' => 'KLMNO4321P'])->assertHasNoActionErrors();

    expect($employee->person->refresh()->only(['first_name', 'last_name', 'nationality']))->toBe(['first_name' => 'Asha', 'last_name' => 'Verma-Rao', 'nationality' => 'Indian'])
        ->and(EmployeeStatutoryDetail::query()->where('employee_id', $employee->id)->sole()->only(['pan', 'uan']))->toBe(['pan' => 'KLMNO4321P', 'uan' => '100200300400'])
        ->and($this->checks->open($employee))->toBe(['Personal details', 'KYC and statutory details'])
        ->and(AuditEvent::query()->where('reason', 'Corrected while checking the details from recruitment')->count())->toBeGreaterThanOrEqual(2);
    $page->assertSee(['Verma-Rao', 'KLMNO4321P', 'Changed since it was checked'])->assertDontSee(JCT_PAN);

    // A PAN that cannot be one is refused in the form, and nothing changes.
    ($this->correct)($page, 'statutory', ['pan' => 'NOTAPAN']);
    expect(EmployeeStatutoryDetail::query()->where('employee_id', $employee->id)->sole()->pan)->toBe('KLMNO4321P');
});

it('corrects, adds and removes the entries of every list', function (string $section, array $change, array $new) {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $entries = fn () => app(JoinerRecord::class)->entries($employee, $section);
    $first = $entries()->sole();
    $page = ($this->page)($employee);

    ($this->correct)($page, $section, $change, (int) $first->getKey())->assertHasNoActionErrors();
    expect($entries()->sole()->only(array_keys($change)))->toEqual($change);

    $page->callAction(TestAction::make('addEntry')->arguments(['section' => $section]), $new)->assertHasNoActionErrors();
    expect($entries())->toHaveCount(2);

    $page->callAction(TestAction::make('removeEntry')->arguments(['section' => $section, 'id' => (int) $first->getKey()]))->assertHasNoActionErrors();
    expect($entries())->toHaveCount(1)->and($entries()->sole()->getKey())->not->toBe($first->getKey());
})->with([
    'addresses' => ['address', ['city' => 'Mysuru', 'postal_code' => '570001'], ['type' => 'permanent', 'address_line_1' => '7 Sample Road', 'city' => 'Pune', 'state_code' => 'MH', 'postal_code' => '411001', 'country_code' => 'IN']],
    'emergency contacts' => ['emergency_contact', ['name' => 'Kiran V'], ['name' => 'Ravi Verma', 'relation' => 'Father', 'phone' => '+91 98100 00003']],
    'family' => ['family', ['name' => 'Kiran V'], ['name' => 'Ravi Verma', 'relation' => 'father']],
    'education' => ['education', ['institution' => 'Another Institute'], ['qualification' => 'MBA', 'institution' => 'Sample School', 'year_of_completion' => 2021]],
    'previous employment' => ['previous_employment', ['designation' => 'Senior Engineer'], ['employer' => 'Older Systems', 'designation' => 'Trainee', 'from_date' => '2016-07-01', 'to_date' => '2018-06-30']],
]);

it('never touches an entry of someone else', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $other = activeEmployee();
    $entry = $other->person->addresses()->create(['type' => 'current', 'address_line_1' => 'Not theirs', 'city' => 'Pune', 'country_code' => 'IN']);

    ($this->page)($employee)->call('mountAction', 'removeEntry', ['section' => 'address', 'id' => $entry->id])->call('callMountedAction')->assertNotFound();
    expect($entry->refresh()->address_line_1)->toBe('Not theirs');
});

it('corrects what they are hired into, with the manager and the shift, and they join on it', function () {
    $sales = Department::factory()->create(['code' => 'SAL', 'name' => 'Sales']);
    $lead = Designation::factory()->create(['code' => 'LEAD', 'name' => 'Team Lead']);
    $hours = ['type' => 'fixed', 'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240];
    Shift::create(['name' => 'General', 'code' => 'GEN'] + $hours);
    $evening = Shift::create(['name' => 'Evening', 'code' => 'EVE', 'start_time' => '14:00:00', 'end_time' => '22:00:00'] + $hours);
    $first = activeEmployee();
    $second = activeEmployee();
    $employee = ($this->send)('evt-1', ['position' => ['department' => 'Engineering', 'shift' => 'General'], 'manager' => ['employee_code' => $first->employee_code], 'onboarding' => jctDetails()]);
    $record = app(JoinerRecord::class);
    expect($record->plannedManager($employee)?->id)->toBe($first->id);

    $page = ($this->page)($employee);
    ($this->correct)($page, 'employment', ['department_id' => $sales->id, 'designation_id' => $lead->id, 'manager_id' => $second->id, 'shift_id' => $evening->id])->assertHasNoActionErrors();

    expect($employee->positions()->sole()->only(['department_id', 'designation_id', 'company_id']))->toBe(['department_id' => $sales->id, 'designation_id' => $lead->id, 'company_id' => $this->company->id])
        ->and($record->plannedManager($employee)?->id)->toBe($second->id)->and($record->plannedShift($employee)?->id)->toBe($evening->id)
        ->and(EmployeeTimelineEntry::query()->where('title', 'Planned employment corrected')->sole()->description)->toContain('Department: Engineering → Sales')->toContain('Shift: General → Evening');
    $page->assertSee(['Sales', 'Team Lead', 'Evening']);

    rmsDetailsChecked($employee->refresh());
    $joined = app(ConfirmJoiningAction::class)->handle($employee->refresh(), '2026-12-18');
    expect($joined->lifecycle_state)->toBe(LifecycleState::Probation)
        ->and($employee->positions()->sole()->only(['department_id']))->toBe(['department_id' => $sales->id])
        ->and($employee->positions()->sole()->effective_from->toDateString())->toBe('2026-12-18')
        ->and($record->plannedManager($employee)?->id)->toBe($second->id);
});

it('checks from the page: one section, then the rest, and then offers "Mark as joined"', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $page = ($this->page)($employee)->assertSee('8 to check');
    $seen = fn () => array_filter(array_map(fn (array $s) => in_array($s['state'], ['open', 'changed'], true) ? $s['fingerprint'] : null, $this->checks->sections($employee)));

    $page->callAction(TestAction::make('confirmChecks')->arguments(['seen' => ['personal' => $seen()['personal']]]))->assertHasNoActionErrors()->assertNotified('Personal details checked')->assertSee('7 to check');
    $page->callAction(TestAction::make('confirmChecks')->arguments(['seen' => $seen()]))->assertHasNoActionErrors()->assertSee('Everything is checked')
        ->assertSee('Checked by '.$this->hr->name)->assertActionVisible('markJoined');
    expect($this->checks->open($employee))->toBe([]);
});

it('waits for every document to be verified or rejected, which HR does on the same page', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $type = DocumentType::query()->where('code', 'PAN')->firstOrFail();
    $file = app(Documents::class)->store($employee, UploadedFile::fake()->create('pan.pdf', 20, 'application/pdf'), $type, uploadComment: 'From recruitment', origin: ['source' => 'rms', 'reference' => 'DOC-1']);
    rmsDetailsChecked($employee);
    expect($this->checks->open($employee))->toBe(['Documents'])
        ->and(fn () => app(ConfirmJoiningAction::class)->handle($employee->refresh(), '2026-12-18'))->toThrow(JoiningNotReady::class, 'Documents');

    ($this->page)($employee)->assertSee('1 to verify')->assertSeeLivewire(DocumentsRelationManager::class)->assertActionHidden('markJoined');
    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $employee, 'pageClass' => EditEmployee::class])
        ->callAction(TestAction::make('verify')->table($file), ['note' => 'Original seen'])->assertHasNoActionErrors()->assertDispatched(DocumentsRelationManager::CHANGED);
    expect($file->refresh()->status)->toBe('verified')->and($this->checks->open($employee))->toBe([]);
});

it('shows each document beside the details, verifies it there, and downloads them all from the top of the page', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    ($this->page)($employee)->assertActionHidden('viewDocuments')->assertActionHidden('downloadAll');
    auth()->logout();
    $file = fn (string $name, string $title, ?string $body = null) => app(Documents::class)->store($employee,
        $body === null ? UploadedFile::fake()->image($name) : UploadedFile::fake()->createWithContent($name, $body), null, $title);
    $pan = $file('pan.pdf', 'PAN card', '%PDF-1.4 pan');
    $photo = $file('aadhaar.jpg', 'Aadhaar front');

    $page = ($this->page)($employee)->assertSet('viewing', null)->assertDontSee('data-document', false)
        ->callAction('viewDocuments')->assertSet('viewing', $photo->id)->assertSee('1 of 2')->assertSee('<img src=', false)
        ->call('showDocument', $pan->id)->assertSet('viewing', $pan->id)->assertSee('2 of 2')->assertSee('<iframe', false)
        ->assertSee('KYC and statutory details')->assertSee('data-document="'.$pan->id.'"', false);

    $page->callAction('verify', ['note' => 'Matches the PAN above'])->assertHasNoActionErrors()->assertDispatched(DocumentsRelationManager::CHANGED)
        ->assertSee('1 to verify')->assertActionHidden('verify')->call('showDocument', $photo->id)->callAction('reject', ['note' => 'Not readable'])->assertHasNoActionErrors()
        ->assertSee('Nothing to verify');
    expect([$pan->refresh()->status, $photo->refresh()->status, $pan->review_note])->toBe(['verified', 'rejected', 'Matches the PAN above']);
    $page->call('closeDocument')->assertSet('viewing', null)->assertDontSee('data-document', false);

    // "View" in the list below shows it beside the details; the top button saves them all.
    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $employee, 'pageClass' => EditEmployee::class, 'beside' => true])
        ->callAction(TestAction::make('viewDocument')->table($pan))->assertDispatched(DocumentsRelationManager::SHOW, id: $pan->id)->assertActionHidden(TestAction::make('downloadAll')->table());
    $url = $page->callAction('downloadAll')->effects['redirect'];
    $this->get($url)->assertOk()->assertDownload(Str::slug($employee->person->display_name.' '.$employee->employee_code).'-documents.zip');
});

it('never opens another person\'s document beside the details, nor any for someone who may not read documents', function () {
    $employee = ($this->send)('evt-1', ['onboarding' => jctDetails()]);
    $other = Employee::factory()->create();
    $theirs = app(Documents::class)->store($other, UploadedFile::fake()->createWithContent('pan.pdf', '%PDF-1.4 x'), null, 'Their PAN');
    $own = app(Documents::class)->store($employee, UploadedFile::fake()->createWithContent('pan.pdf', '%PDF-1.4 y'), null, 'Own PAN');
    ($this->page)($employee)->call('showDocument', $theirs->id)->assertSet('viewing', null)->assertDontSee('Their PAN');

    $noDocuments = tenantUser($this->tenant, ['employee.*', 'company.view']);
    ($this->page)($employee, $noDocuments)->assertActionHidden('viewDocuments')->assertActionHidden('downloadAll')
        ->call('showDocument', $own->id)->assertSet('viewing', null);
});
