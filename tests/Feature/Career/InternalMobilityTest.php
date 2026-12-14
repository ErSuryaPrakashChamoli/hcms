<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Career\Services\InternalApplications;
use App\Domain\Career\Services\InternalMobilityAccess;
use App\Domain\Career\Services\InternalOpeningEligibility;
use App\Domain\Career\Services\InternalOpenings;
use App\Domain\Employment\Actions\AssignPositionAction;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use App\Domain\Performance\Services\ImprovementPlans;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Talent\Services\TalentAnalytics;
use App\Filament\Pages\InternalJobs;
use App\Filament\Resources\InternalApplications\InternalApplicationResource;
use App\Filament\Resources\InternalApplications\Pages\ManageInternalApplications;
use App\Filament\Resources\InternalOpenings\InternalOpeningResource;
use App\Filament\Resources\InternalOpenings\Pages\ManageInternalOpenings;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';
require_once __DIR__.'/../Workforce/WorkforceTestHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-10-05 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->approver = tenantUser($this->tenant, ['workforce.view', 'workforce.approve', 'workforce.manage']);
    $this->org = workforceOrg();
    $this->north = Location::factory()->create(['company_id' => $this->org['company']->id, 'name' => 'North']);
    $this->south = Location::factory()->create(['company_id' => $this->org['company']->id, 'name' => 'South']);
    $this->engineer = Designation::query()->create(['name' => 'Platform Engineer', 'code' => 'PENG']);
    $this->analyst = Designation::query()->create(['name' => 'Analyst', 'code' => 'ANL']);
    $this->g1 = Grade::factory()->create(['name' => 'G1', 'code' => 'G1']);
    $this->g2 = Grade::factory()->create(['name' => 'G2', 'code' => 'G2']);

    // The hiring manager holds LEAD; the vacant ENG-1 seat sits under it.
    $this->hiring = activeEmployee(null, ['career.self', 'career.team', 'career.openings_hire', 'workforce.team']);
    $this->lead = openPosition(['code' => 'LEAD', 'title' => 'Lead', 'designation_id' => $this->engineer->id, 'organisation_node_id' => $this->org['department']->id, 'location_id' => $this->north->id], $this->admin, $this->approver, '2026-01-01');
    $this->seat = openPosition(['code' => 'ENG-1', 'title' => 'Platform engineer', 'designation_id' => $this->engineer->id, 'organisation_node_id' => $this->org['department']->id, 'location_id' => $this->north->id, 'parent_position_id' => $this->lead->id], $this->admin, $this->approver, '2026-01-01');
    $this->elsewhere = openPosition(['code' => 'SOUTH-1', 'title' => 'South analyst', 'designation_id' => $this->analyst->id, 'organisation_node_id' => $this->org['department']->id, 'location_id' => $this->south->id], $this->admin, $this->approver, '2026-01-01');
    app(AssignPositionAction::class)->handle($this->hiring, ['position_id' => $this->lead->id], 'transfer', '2026-02-01', 'Seat');

    // Asha (south, analyst, grade G1) reports to Bose; Chen is her colleague in the department.
    $this->boss = activeEmployee(null, ['career.self', 'career.team']);
    $this->asha = activeEmployee($this->boss, ['career.self']);
    $this->chen = activeEmployee($this->boss, ['career.self']);
    app(AssignPositionAction::class)->handle($this->asha, ['designation_id' => $this->analyst->id, 'grade_id' => $this->g1->id, 'location_id' => $this->south->id], 'transfer', '2026-02-01', 'Moved');
    app(AssignPositionAction::class)->handle($this->chen, ['designation_id' => $this->analyst->id, 'department_id' => $this->org['department']->nodeable_id, 'location_id' => $this->south->id], 'transfer', '2026-02-01', 'Moved');

    $this->openings = app(InternalOpenings::class);
    $this->applications = app(InternalApplications::class);
    $this->eligibility = app(InternalOpeningEligibility::class);
    $this->access = app(InternalMobilityAccess::class);
    $this->opening = fn (array $data = []) => $this->openings->create(['position_id' => $this->seat->id, 'hiring_manager_id' => $this->hiring->id, 'closes_on' => '2026-10-31', ...$data], $this->admin, true);
});

it('takes the role and organisation from a free position seat and lets hiring managers open only seats under them', function () {
    $opening = ($this->opening)(['description' => 'Run the platform']);
    expect($opening->status)->toBe('open')->and($opening->designation_id)->toBe($this->engineer->id)->and($opening->location_id)->toBe($this->north->id)
        ->and($opening->title)->toBe('Platform engineer')->and($opening->published_by)->toBe($this->admin->id)
        ->and(fn () => $opening->update(['title' => 'Changed']))->toThrow(RuntimeException::class, 'keeps its role')
        ->and(fn () => $opening->delete())->toThrow(RuntimeException::class, 'never deleted')
        ->and(NotificationDelivery::query()->where('user_id', $this->hiring->user->id)->where('event', 'career.opening.published')->exists())->toBeTrue();

    $mine = $this->openings->create(['position_id' => $this->seat->id, 'hiring_manager_id' => $this->boss->id, 'closes_on' => '2026-10-31'], $this->hiring->user);
    expect($mine->hiring_manager_id)->toBe($this->hiring->id)->and($mine->status)->toBe('draft')
        ->and(array_keys($this->openings->positionOptions($this->hiring->user)))->toBe([$this->seat->id])
        ->and(fn () => $this->openings->create(['position_id' => $this->elsewhere->id, 'closes_on' => '2026-10-31'], $this->hiring->user))->toThrow(RuntimeException::class, 'positions under them')
        ->and(fn () => $this->openings->create(['designation_id' => $this->engineer->id, 'organisation_node_id' => $this->org['department']->id, 'closes_on' => '2026-10-31'], $this->hiring->user))->toThrow(RuntimeException::class, 'positions under them')
        ->and(fn () => $this->openings->create(['position_id' => $this->seat->id, 'closes_on' => '2026-10-31'], $this->asha->user))->toThrow(RuntimeException::class, 'published with')
        ->and(fn () => $this->openings->create(['position_id' => $this->seat->id, 'opens_on' => '2026-10-10', 'closes_on' => '2026-10-09'], $this->admin))->toThrow(RuntimeException::class, 'cannot close before');

    // A filled seat cannot be offered.
    app(AssignPositionAction::class)->handle($this->chen, ['position_id' => $this->seat->id], 'transfer', '2026-10-01', 'Filled');
    expect(fn () => $this->openings->publish($mine, $this->hiring->user))->toThrow(RuntimeException::class, 'no free seat')
        ->and($this->openings->positionOptions($this->admin))->not->toHaveKey($this->seat->id);
});

it('applies eligibility rules: tenure, grade band, notice, improvement plan, conditions and visibility', function () {
    $reasons = fn (InternalOpening $o, $employee) => $this->eligibility->reasons($o, $employee->refresh());

    $open = ($this->opening)(['min_tenure_months' => 12]);
    expect($reasons($open, $this->asha))->toBe([])->and($this->eligibility->eligible($open, $this->asha))->toBeTrue();

    expect($reasons(($this->opening)(['min_tenure_months' => 24]), $this->asha))->toBe(['Under 24 months of service'])
        ->and($reasons(($this->opening)(['grade_ids' => [$this->g2->id]]), $this->asha))->toBe(['Grade outside the band'])
        ->and($reasons(($this->opening)(['grade_ids' => [$this->g1->id, $this->g2->id]]), $this->asha))->toBe([])
        ->and($reasons(($this->opening)(['conditions' => [['field' => 'location_id', 'operator' => 'equals', 'value' => $this->north->id]]]), $this->asha))->toBe(['Other conditions not met'])
        ->and(fn () => ($this->opening)(['conditions' => [['field' => 'salary', 'operator' => 'equals', 'value' => 1]]]))->toThrow(RuntimeException::class, 'unknown field')
        ->and(fn () => ($this->opening)(['min_tenure_months' => -1]))->toThrow(RuntimeException::class, 'Minimum service');

    // Visibility: only the chosen units see it.
    $units = ($this->opening)(['visibility' => 'units', 'visible_node_ids' => [$this->org['department']->id]]);
    expect($this->eligibility->visibleTo($units, $this->asha))->toBeFalse()
        ->and($this->eligibility->visibleTo($units, $this->chen))->toBeTrue()
        ->and(fn () => $this->applications->apply($units, null, $this->asha->user))->toThrow(RuntimeException::class, 'not eligible');

    // Already in the seat.
    $south = $this->openings->create(['position_id' => $this->elsewhere->id, 'closes_on' => '2026-10-31'], $this->admin, true);
    $inSeat = activeEmployee(null, ['career.self']);
    app(AssignPositionAction::class)->handle($inSeat, ['position_id' => $this->elsewhere->id], 'transfer', '2026-02-01', 'Seat');
    expect($reasons($south, $inSeat))->toContain('Already in this position');

    // Notice period (or an open exit case) and an improvement plan in progress, each switchable per opening.
    $lenient = ($this->opening)(['exclude_on_notice' => false, 'exclude_on_improvement_plan' => false]);
    forceLifecycle($this->asha, LifecycleState::NoticePeriod);
    expect($reasons($open, $this->asha))->toBe(['On notice'])->and($reasons($lenient, $this->asha))->toBe([])
        ->and(fn () => $this->applications->apply($open, null, $this->asha->user))->toThrow(RuntimeException::class, 'not eligible');
    forceLifecycle($this->asha, LifecycleState::Active);

    app(ImprovementPlans::class)->open($this->asha->refresh(), $this->boss, 'Missed targets', [['objective' => 'Close five deals']], '2026-10-01', '2026-11-30', null, $this->admin);
    expect($reasons($open, $this->asha))->toBe(['On an improvement plan'])->and($reasons($lenient, $this->asha))->toBe([]);

    // The self-service page lists only what the employee may apply for.
    $this->actingAs($this->chen->user);
    $this->get(InternalJobs::getUrl())->assertOk()->assertSee('Platform engineer')->assertSee('Open for you');
    $this->actingAs($this->asha->user);
    expect(collect(Livewire::test(InternalJobs::class)->instance()->openings())->pluck('id')->all())->toBe([$lenient->id]);
});

it('runs the application lifecycle, audited, and hands a selection over to a transfer request', function () {
    $opening = ($this->opening)();

    $this->actingAs($this->asha->user);
    Livewire::test(InternalJobs::class)->callAction('applyFor', data: ['note' => 'I have run the platform on call for a year'], arguments: ['opening' => $opening->id])->assertNotified('Application sent');
    $application = InternalApplication::query()->where('employee_id', $this->asha->id)->sole();
    expect($application->status)->toBe('applied')->and($application->manager_informed)->toBeTrue()
        ->and(fn () => $this->applications->apply($opening, null, $this->asha->user))->toThrow(RuntimeException::class, 'already applied')
        ->and(fn () => $this->applications->move($application, 'shortlisted', null, $this->asha->user))->toThrow(RuntimeException::class, 'Only the people who run')
        ->and(fn () => $this->applications->move($application, 'shortlisted', null, $this->boss->user))->toThrow(RuntimeException::class, 'Only the people who run')
        ->and(fn () => $application->delete())->toThrow(RuntimeException::class);

    $this->applications->move($application, 'shortlisted', null, $this->hiring->user);
    $this->applications->move($application, 'interview', 'Panel on Friday', $this->hiring->user);
    expect(fn () => $this->applications->move($application, 'shortlisted', null, $this->hiring->user))->toThrow(RuntimeException::class, 'cannot move')
        ->and(fn () => $this->applications->move($application, 'rejected', '', $this->hiring->user))->toThrow(RuntimeException::class, 'Say why')
        ->and(fn () => $this->applications->move($application, 'withdrawn', 'x', $this->hiring->user))->toThrow(RuntimeException::class, 'Choose shortlisted');
    $this->applications->move($application, 'selected', null, $this->hiring->user);
    expect($application->refresh()->status)->toBe('selected')->and($application->status_changed_by)->toBe($this->hiring->user->id)
        ->and(NotificationDelivery::query()->where('user_id', $this->asha->user->id)->where('event', 'career.application.status_changed')->count())->toBe(3)
        ->and(AuditEvent::query()->where('entity_type', InternalApplication::class)->where('entity_id', (string) $application->id)->count())->toBeGreaterThanOrEqual(4);

    // The hiring manager is neither HR nor Asha's line manager: the transfer request refuses them.
    expect(fn () => $this->applications->startTransfer($application, '2026-10-20', null, null, $this->hiring->user, true))->toThrow(RuntimeException::class, 'cannot request transfers');

    $this->actingAs($this->admin);
    Livewire::test(ManageInternalApplications::class)->callTableAction('transfer', $application, data: ['effective_date' => '2026-10-20', 'report_to_hiring_manager' => true])
        ->assertNotified('Transfer requested');
    $request = TransferRequest::query()->findOrFail($application->refresh()->transfer_request_id);
    expect($request->status)->toBe('pending')->and($request->employee_id)->toBe($this->asha->id)
        ->and($request->changes)->toMatchArray(['designation_id' => $this->engineer->id, 'location_id' => $this->north->id, 'department_id' => $this->org['department']->nodeable_id])
        ->and($request->new_manager_id)->toBe($this->hiring->id)
        ->and(fn () => $this->applications->startTransfer($application, '2026-10-20', null, null, $this->admin))->toThrow(RuntimeException::class, 'already started')
        ->and(fn () => $this->applications->withdraw($application, null, $this->asha->user))->toThrow(RuntimeException::class, 'transfer was already started')
        ->and(fn () => $this->openings->cancel($opening, 'Budget cut', $this->admin))->toThrow(RuntimeException::class, 'close it instead');

    // Withdrawing frees the slot for a new application; cancelling rejects what is live and tells each employee.
    $this->applications->apply($opening, null, $this->chen->user);
    $chens = InternalApplication::query()->where('employee_id', $this->chen->id)->sole();
    expect(fn () => $this->applications->withdraw($chens, null, $this->asha->user))->toThrow(RuntimeException::class, 'Only the employee');
    $this->applications->withdraw($chens, 'Changed my mind', $this->chen->user);
    expect($chens->refresh()->status)->toBe('withdrawn')->and($chens->active_key)->toBeNull();
    $again = $this->applications->apply($opening, null, $this->chen->user);

    $other = ($this->opening)();
    $late = $this->applications->apply($other, null, $this->chen->user);
    $this->openings->cancel($other, 'Seat frozen', $this->admin);
    expect($late->refresh()->status)->toBe('rejected')->and($late->status_note)->toBe('Seat frozen')->and($other->refresh()->status)->toBe('cancelled')
        ->and(fn () => $this->applications->apply($other, null, $this->asha->user))->toThrow(RuntimeException::class, 'not taking applications');

    $this->openings->close($opening, null, $this->admin);
    expect(fn () => $this->applications->apply($opening, null, $this->boss->user))->toThrow(RuntimeException::class, 'not taking applications');
    // Applications already in are still decided after closing.
    $this->applications->move($again, 'rejected', 'Another person was selected', $this->hiring->user);
    expect($again->refresh()->status)->toBe('rejected');
});

it('keeps applications confidential: the employee, HR in scope, the hiring manager, and the manager only by setting', function () {
    $opening = ($this->opening)();
    $application = $this->applications->apply($opening, 'Private note', $this->asha->user);

    $hrNorth = tenantUser($this->tenant, ['career.openings']);
    app(AccessScopes::class)->assign($hrNorth, ['location' => [$this->north->id]]);
    $hrSouth = tenantUser($this->tenant, ['career.openings']);
    app(AccessScopes::class)->assign($hrSouth, ['location' => [$this->south->id]]);
    $otherHiring = activeEmployee(null, ['career.self', 'career.openings_hire', 'workforce.team']);
    $careerAdmin = tenantUser($this->tenant, ['career.view', 'career.manage', 'talent.view', 'talent.analytics']);
    $sees = fn ($user) => $this->access->visibleApplications($user->fresh())->whereKey($application->id)->exists();

    expect($sees($this->asha->user))->toBeTrue()
        ->and($sees($this->admin))->toBeTrue()
        ->and($sees($hrNorth))->toBeTrue()
        ->and($sees($this->hiring->user))->toBeTrue()
        ->and($sees($this->boss->user))->toBeTrue()
        ->and($sees($hrSouth))->toBeFalse()
        ->and($sees($otherHiring->user))->toBeFalse()
        ->and($sees($this->chen->user))->toBeFalse()
        ->and($sees($careerAdmin))->toBeFalse()
        ->and($this->chen->user->can('view', $application))->toBeFalse()
        ->and($this->boss->user->can('view', $application))->toBeTrue()
        ->and($this->boss->user->can('update', $application))->toBeFalse()
        ->and(NotificationDelivery::query()->where('user_id', $this->boss->user->id)->where('event', 'career.application.manager_informed')->exists())->toBeTrue()
        ->and(NotificationDelivery::query()->where('user_id', $this->hiring->user->id)->where('event', 'career.application.submitted')->exists())->toBeTrue()
        ->and(NotificationDelivery::query()->where('user_id', $this->chen->user->id)->where('event', 'like', 'career.%')->exists())->toBeFalse();

    // Screens follow the same rule.
    $this->actingAs($this->boss->user);
    $this->get(InternalApplicationResource::getUrl('index'))->assertOk()->assertSee($this->asha->employee_code);
    $this->get(InternalOpeningResource::getUrl('index'))->assertForbidden();
    $this->actingAs($this->chen->user);
    $this->get(InternalApplicationResource::getUrl('index'))->assertForbidden();
    $this->get(InternalOpeningResource::getUrl('index'))->assertForbidden();
    $this->actingAs($hrSouth->fresh());
    $this->get(InternalApplicationResource::getUrl('index'))->assertOk()->assertDontSee($this->asha->employee_code);

    // Switching the setting off hides it from the manager at once; an application made while off stays hidden after.
    app(SettingsRepository::class)->set(InternalMobilityAccess::SETTING_MANAGER_INFORMED, false, 'Confidential moves');
    expect($sees($this->boss->user))->toBeFalse();
    $quiet = $this->applications->apply($opening, null, $this->chen->user);
    expect($quiet->manager_informed)->toBeFalse()
        ->and(NotificationDelivery::query()->where('user_id', $this->boss->user->id)->where('event', 'career.application.manager_informed')->count())->toBe(1);
    $this->actingAs($this->boss->user);
    $this->get(InternalApplicationResource::getUrl('index'))->assertForbidden();
    app(SettingsRepository::class)->set(InternalMobilityAccess::SETTING_MANAGER_INFORMED, true, 'Back to the default');
    expect($sees($this->boss->user))->toBeTrue()
        ->and($this->access->visibleApplications($this->boss->user->fresh())->whereKey($quiet->id)->exists())->toBeFalse();

    // Analytics never name anyone and suppress small groups.
    $this->actingAs($this->admin);
    $summary = app(TalentAnalytics::class)->summary();
    expect($summary['internal_applications'])->toBe([['key' => 'applied', 'suppressed' => true]])
        ->and(json_encode($summary))->not->toContain($this->asha->employee_code);
});

it('publishes, edits and closes openings from the screen through the domain service', function () {
    Livewire::test(ManageInternalOpenings::class)
        ->callAction('newOpening', data: ['position_id' => $this->seat->id, 'title' => 'Platform engineer (internal)', 'hiring_manager_id' => $this->hiring->id, 'min_tenure_months' => 6, 'visibility' => 'all',
            'opens_on' => '2026-10-05', 'closes_on' => '2026-10-25', 'publish' => false])
        ->assertHasNoActionErrors()->assertNotified('Draft saved');
    $opening = InternalOpening::query()->where('title', 'Platform engineer (internal)')->sole();
    expect($opening->status)->toBe('draft')->and($opening->eligibility['min_tenure_months'])->toBe(6)->and($opening->hiring_manager_id)->toBe($this->hiring->id);

    Livewire::test(ManageInternalOpenings::class)->callTableAction('publish', $opening)->assertNotified('Opening published');
    Livewire::test(ManageInternalOpenings::class)->callTableAction('extend', $opening, data: ['closes_on' => '2026-11-15'])->assertNotified('Closing date changed');
    Livewire::test(ManageInternalOpenings::class)->callTableAction('close', $opening, data: ['reason' => 'Enough applications'])->assertNotified('Opening closed');
    expect($opening->refresh()->status)->toBe('closed')->and($opening->closes_on->toDateString())->toBe('2026-11-15');

    $this->actingAs($this->hiring->user);
    $this->get(InternalOpeningResource::getUrl('index'))->assertOk()->assertSee('Platform engineer (internal)');
});
