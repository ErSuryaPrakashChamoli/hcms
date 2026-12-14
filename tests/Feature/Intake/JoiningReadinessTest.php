<?php

use App\Domain\Configuration\Models\Policy;
use App\Domain\Configuration\Models\PolicyAssignmentRule;
use App\Domain\Configuration\Services\Policies;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Actions\ConfirmJoiningAction;
use App\Domain\Employment\Actions\CreatePreEmployeeAction;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Exceptions\JoiningNotReady;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Integration\Services\ApiKeys;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Exceptions\InvalidLifecycleTransitionException;
use App\Domain\Lifecycle\Models\EmployeeLifecycleTransition;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Onboarding\Models\OnboardingPlan;
use App\Domain\Onboarding\Models\OnboardingTask;
use App\Domain\Organisation\Models\Company;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Workflow\Enums\InstanceStatus;
use App\Domain\Workflow\Services\WorkflowEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
 * Employee intake (docs/architecture/employee-intake.md): one joining rule for every channel. An upcoming joiner — from the
 * hire form, an upload, the API or a recruitment system — becomes an employee only through "Mark as joined", and only once
 * the joining requirements the organisation set are met. Each requirement is off by default (as before).
 */

beforeEach(function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    $this->travelTo('2026-12-14 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->checker = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = Company::factory()->create(['code' => 'ALPHA']);
    $this->settings = app(SettingsRepository::class);
    $this->pan = DocumentType::query()->where('code', 'PAN')->firstOrFail();
    // One document type mandatory for onboarding: PAN.
    DocumentType::query()->where('mandatory_for_onboarding', true)->where('id', '!=', $this->pan->id)->update(['mandatory_for_onboarding' => false]);
    $this->pan->update(['mandatory_for_onboarding' => true]);
});

/** An upcoming joiner as the hire form and uploads make one (a future joining date → pre-boarding). */
function intakeJoiner(array $person = []): Employee
{
    return app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Rao'] + $person, ['joining_date' => '2026-12-21'], ['company_id' => test()->company->id]);
}

function intakePdf(): UploadedFile
{
    return UploadedFile::fake()->create('pan.pdf', 20, 'application/pdf');
}

it('keeps joining as before when the organisation sets no requirement, and records the real joining date', function () {
    $joiner = intakeJoiner();
    expect($joiner->lifecycle_state)->toBe(LifecycleState::Preboarding)
        ->and(app(JoiningReadiness::class)->requirements($joiner))->toBe([]);

    $joined = app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-14', 'Joined early');

    expect($joined->lifecycle_state)->toBe(LifecycleState::Probation)
        ->and($joined->joining_date->toDateString())->toBe('2026-12-14');
});

it('moves the probation and the planned position with the day they really joined', function () {
    $joiner = intakeJoiner();
    $planned = $joiner->probation_end_date->copy();

    $joined = app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-14', 'Joined a week early');

    expect($joined->probation_end_date->toDateString())->toBe($planned->subDays(7)->toDateString())
        ->and($joined->positions()->sole()->effective_from->toDateString())->toBe('2026-12-14');
});

it('gives a recruitment joiner the probation the confirmation policy sets, as a hire through the form gets', function () {
    $policy = Policy::create(['type' => 'confirmation', 'name' => 'Confirmation', 'code' => 'CONF_INTAKE']);
    app(Policies::class)->draft($policy, ['probation_months' => 3]);
    app(Policies::class)->publish($policy, '2020-01-01');
    PolicyAssignmentRule::create(['policy_type' => 'confirmation', 'policy_id' => $policy->id, 'name' => 'All', 'conditions' => []]);

    $joiner = app(CreatePreEmployeeAction::class)->handle([
        'person' => ['first_name' => 'Meera', 'last_name' => 'Iyer'],
        'offer' => ['external_reference' => 'OFF-P', 'expected_joining_date' => '2026-12-21'],
        'position_ids' => ['company_id' => $this->company->id],
        'source' => 'rms',
    ], 'Recruitment hand-over');

    expect($joiner->probation_end_date->toDateString())->toBe('2027-03-21')
        ->and(intakeJoiner(['first_name' => 'Ravi'])->probation_end_date->toDateString())->toBe('2027-03-21');
});

it('refuses a joining date still to come and anyone who is not an upcoming joiner', function () {
    $joiner = intakeJoiner();
    expect(fn () => app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-15'))->toThrow(InvalidLifecycleTransitionException::class, 'day still to come');

    $employee = app(HireEmployeeAction::class)->handle(['first_name' => 'Old', 'last_name' => 'Hand'], ['joining_date' => '2025-01-01'], ['company_id' => $this->company->id]);
    expect(fn () => app(ConfirmJoiningAction::class)->handle($employee, '2026-12-14'))->toThrow(InvalidLifecycleTransitionException::class, 'Only an upcoming joiner');
});

it('needs mandatory documents verified by HR, not just uploaded, when the organisation asks for it', function () {
    $this->settings->set(JoiningReadiness::SETTING_VERIFIED, true, 'Verified documents first');
    $joiner = intakeJoiner();

    expect(fn () => app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-14'))->toThrow(JoiningNotReady::class, 'must be verified before joining: PAN card');

    $document = app(Documents::class)->store($joiner->refresh(), intakePdf(), $this->pan);
    expect(fn () => app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14'))->toThrow(JoiningNotReady::class, 'must be verified');
    // Nothing was written by the refused attempts.
    expect($joiner->refresh()->lifecycle_state)->toBe(LifecycleState::Preboarding)->and($joiner->joining_date->toDateString())->toBe('2026-12-21');

    // The uploader cannot verify their own upload; a second HR person does.
    app(Documents::class)->review($document, true, 'Matches', $this->checker);
    expect(app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('needs the listed profile sections filled in', function () {
    $this->settings->set(JoiningReadiness::SETTING_SECTIONS, ['personal'], 'Personal details first');
    $joiner = intakeJoiner();

    try {
        app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-14');
        $this->fail('The joining should have been refused.');
    } catch (JoiningNotReady $e) {
        expect($e->getMessage())->toContain('These details are needed before joining: Personal details')->and($e->requirements)->toBe(['details']);
    }

    $joiner->person->update(['date_of_birth' => '1995-04-02', 'gender' => 'female', 'personal_email' => 'asha@home.test']);
    expect(app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('needs the mandatory preboarding items done, while optional and later items never hold the joining', function () {
    $this->settings->set(JoiningReadiness::SETTING_TASKS, true, 'Preboarding first');
    $joiner = intakeJoiner();
    $plan = OnboardingPlan::query()->where('employee_id', $joiner->id)->first()
        ?? OnboardingPlan::create(['employee_id' => $joiner->id, 'status' => 'in_progress', 'anchor_date' => '2026-12-21', 'started_at' => now()]);
    OnboardingTask::query()->where('onboarding_plan_id', $plan->id)->delete();
    $nda = OnboardingTask::create(['onboarding_plan_id' => $plan->id, 'phase' => 'preboarding', 'title' => 'Sign the NDA', 'is_mandatory' => true, 'status' => 'pending']);
    OnboardingTask::create(['onboarding_plan_id' => $plan->id, 'phase' => 'preboarding', 'title' => 'Pick a laptop', 'is_mandatory' => false, 'status' => 'pending']);
    OnboardingTask::create(['onboarding_plan_id' => $plan->id, 'phase' => 'day_one', 'title' => 'Meet the team', 'is_mandatory' => true, 'status' => 'pending']);

    expect(fn () => app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-14'))->toThrow(JoiningNotReady::class, 'preboarding tasks are still open: Sign the NDA.');

    $nda->update(['status' => 'completed']);
    expect(app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('needs an approved run of the joining-approval workflow, and a rejection sends it back', function () {
    [$nodes, $edges] = linear([['id' => 'approve', 'type' => 'approval', 'name' => 'Joining approval', 'config' => ['mode' => 'single', 'approver' => ['type' => 'user', 'user_id' => $this->checker->id]]]]);
    $workflow = publishWorkflow($nodes, $edges, ['name' => 'Joining approval', 'subject_type' => Employee::class]);
    $this->settings->set(JoiningReadiness::SETTING_APPROVAL, $workflow->id, 'Approve joiners');
    $readiness = app(JoiningReadiness::class);
    $joiner = intakeJoiner();

    expect(fn () => app(ConfirmJoiningAction::class)->handle($joiner, '2026-12-14'))->toThrow(JoiningNotReady::class, 'Joining needs approval: start "Joining approval"')
        ->and($readiness->canRequestApproval($joiner))->toBeTrue();

    $run = $readiness->requestApproval($joiner, $this->hr);
    expect($run->status)->toBe(InstanceStatus::Running)
        ->and($readiness->canRequestApproval($joiner))->toBeFalse()
        ->and(fn () => $readiness->requestApproval($joiner, $this->hr))->toThrow(RuntimeException::class, 'already requested')
        ->and(fn () => app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14'))->toThrow(JoiningNotReady::class, 'waiting for approval');

    app(WorkflowEngine::class)->completeTask($run->tasks()->first(), 'rejected', 'Offer terms changed', $this->checker);
    expect(fn () => app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14'))->toThrow(JoiningNotReady::class, 'was not approved')
        ->and($readiness->canRequestApproval($joiner->refresh()))->toBeTrue();

    $again = $readiness->requestApproval($joiner, $this->hr);
    app(WorkflowEngine::class)->completeTask($again->tasks()->first(), 'approved', 'Fine', $this->checker);
    expect(app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14')->lifecycle_state)->toBe(LifecycleState::Probation);
});

it('guards every way into employment from a pre-joining state, including a bare lifecycle change', function () {
    $this->settings->set('documents.block_joining_without_mandatory', true, 'Documents first');
    $joiner = intakeJoiner();

    foreach ([LifecycleState::Joined, LifecycleState::Probation] as $to) {
        $onboarding = forceLifecycle(intakeJoiner(['first_name' => 'Ravi'.$to->value]), LifecycleState::Onboarding);
        expect(fn () => app(LifecycleEngine::class)->transition($onboarding, $to, now(), 'Skip the checks'))->toThrow(JoiningNotReady::class, 'needed before joining: PAN card');
    }
    expect(fn () => app(LifecycleEngine::class)->transition($joiner, LifecycleState::Joined, now(), 'Skip the checks', ['hire' => 'other']))->toThrow(JoiningNotReady::class);
});

it('records a direct hire of someone who already joined without the joining checks, and says so in the history', function () {
    $this->settings->set('documents.block_joining_without_mandatory', true, 'Documents first');
    $this->settings->set(JoiningReadiness::SETTING_VERIFIED, true, 'Verified documents first');
    $this->settings->set(JoiningReadiness::SETTING_SECTIONS, ['personal', 'bank'], 'Details first');

    // Before, the document switch refused every direct hire: a document can only be filed once the employee exists.
    $hired = app(HireEmployeeAction::class)->handle(['first_name' => 'Day', 'last_name' => 'One'], ['joining_date' => '2026-12-14'], ['company_id' => $this->company->id]);

    expect($hired->lifecycle_state)->toBe(LifecycleState::Probation)
        ->and(EmployeeLifecycleTransition::query()->where('employee_id', $hired->id)->where('to_state', 'joined')->value('metadata'))->toBe(['hire' => 'direct']);
});

it('applies the same rule to a recruitment hand-over, whatever the recruitment system says it verified', function () {
    $this->settings->set(JoiningReadiness::SETTING_VERIFIED, true, 'Verified documents first');
    $joiner = app(CreatePreEmployeeAction::class)->handle([
        'person' => ['first_name' => 'Meera', 'last_name' => 'Iyer'],
        'offer' => ['external_reference' => 'OFF-1', 'expected_joining_date' => '2026-12-21'],
        'position_ids' => ['company_id' => $this->company->id],
        'source' => 'rms',
    ], 'Recruitment hand-over');
    // The document came from the recruitment system marked verified there: in HumIQ it is pending until HR verifies it.
    app(Documents::class)->store($joiner, intakePdf(), $this->pan, uploadComment: 'Verified in RecruitmentEdge');

    expect($joiner->source)->toBe('rms')
        ->and(fn () => app(ConfirmJoiningAction::class)->handle($joiner->refresh(), '2026-12-14'))->toThrow(JoiningNotReady::class, 'must be verified before joining: PAN card');
});

it('answers the API with 422 while a joiner is not ready, and joins them through the same action once they are', function () {
    $this->settings->set(JoiningReadiness::SETTING_VERIFIED, true, 'Verified documents first');
    $joiner = intakeJoiner();
    $key = app(ApiKeys::class)->issue('hris', ['employees.read', 'employees.write'])['plaintext'];
    actAsTenant(null);
    auth()->logout();

    $this->withHeader('X-Api-Key', $key)->postJson("/api/v1/employees/{$joiner->id}/lifecycle", ['state' => 'joined', 'effective_date' => '2026-12-14', 'reason' => 'First day'])
        ->assertStatus(422)->assertJsonPath('message', 'These documents must be verified before joining: PAN card.');

    actAsTenant($this->tenant);
    $this->actingAs($this->hr);
    $document = app(Documents::class)->store($joiner->refresh(), intakePdf(), $this->pan);
    app(Documents::class)->review($document, true, null, $this->checker);
    actAsTenant(null);
    auth()->logout();

    $this->withHeader('X-Api-Key', $key)->postJson("/api/v1/employees/{$joiner->id}/lifecycle", ['state' => 'joined', 'effective_date' => '2026-12-14', 'reason' => 'First day'])
        ->assertOk()->assertJsonPath('data.lifecycle_state', 'probation')->assertJsonPath('data.joining_date', '2026-12-14');
});
