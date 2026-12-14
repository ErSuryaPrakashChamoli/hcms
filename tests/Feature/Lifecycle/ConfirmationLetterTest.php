<?php

use App\Domain\Configuration\Models\Policy;
use App\Domain\Configuration\Models\PolicyAssignmentRule;
use App\Domain\Configuration\Services\Policies;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Employment\Models\Employee;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Support\PolicyLetters;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Models\ConfirmationReview;
use App\Domain\Lifecycle\Services\ConfirmationReviews;
use Illuminate\Support\Str;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/*
| Go-live capability review: confirmation letters. A confirmation decision drafts the letter the confirmation policy names
| (`letter_on_confirm`) for that employee, once, as a draft for review (never issued by the decision); with no letter
| named, or no confirmation policy at all, no letter is drafted.
*/

beforeEach(function () {
    $this->travelTo('2026-09-21 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->reviews = app(ConfirmationReviews::class);
    $this->confirmationTemplate = LetterTemplate::create(['name' => 'Confirmation (test)', 'code' => 'CONF_LTR_TEST', 'type' => 'confirmation', 'format' => LetterTemplate::HTML,
        'subject' => 'Confirmation of {{ employee.name }}', 'body' => '<p>Dear {{ employee.first_name }}, your employment is confirmed.</p>', 'requires_approval' => false]);
});

/** A published confirmation policy for everyone, with these settings. */
function confirmationLetterPolicy(array $settings): Policy
{
    $policy = Policy::create(['type' => 'confirmation', 'name' => 'Confirmation letters', 'code' => 'CONF_LTR_'.strtoupper(Str::random(4))]);
    app(Policies::class)->draft($policy, $settings);
    app(Policies::class)->publish($policy, '2020-01-01');
    PolicyAssignmentRule::create(['policy_type' => 'confirmation', 'policy_id' => $policy->id, 'name' => 'All', 'conditions' => []]);

    return $policy;
}

/** A probationer whose probation ends in four days, with the confirmation review opened for them. */
function confirmationLetterReview(): array
{
    $employee = employeeWithUser();
    forceLifecycle($employee, LifecycleState::Probation, ['joining_date' => '2026-03-25', 'probation_end_date' => '2026-09-25']);
    app(ConfirmationReviews::class)->openDue();

    return [$employee->refresh(), ConfirmationReview::query()->where('employee_id', $employee->id)->where('status', 'pending')->sole()];
}

it('drafts exactly one confirmation letter for the confirmed employee, not issued, when the confirmation policy names one', function () {
    confirmationLetterPolicy(['review_lead_days' => 10, 'allow_extend' => true, 'extension_months' => 3, 'letter_on_confirm' => $this->confirmationTemplate->id]);
    [$employee, $review] = confirmationLetterReview();
    [$colleague, $colleagueReview] = confirmationLetterReview();
    expect(Letter::query()->count())->toBe(0);

    $this->reviews->confirm($review, 'Good progress', $this->hr);

    expect($employee->refresh()->lifecycle_state)->toBe(LifecycleState::Confirmed);
    $letter = Letter::query()->sole();
    expect($letter->employee_id)->toBe($employee->id)
        ->and($letter->letter_template_id)->toBe($this->confirmationTemplate->id)
        ->and($letter->type)->toBe('confirmation')
        ->and($letter->process)->toBe('confirmation.letter_on_confirm')
        ->and(PolicyLetters::label($letter))->toBe('Confirmation')
        ->and($letter->source_type)->toBe($review->getMorphClass())
        ->and($letter->source_id)->toBe($review->id)
        ->and($letter->subject)->toBe('Confirmation of '.$employee->person->full_name)
        // Drafted for review only: the decision never issues it, so no document is filed for the employee.
        ->and($letter->status)->toBe('approved')
        ->and($letter->isIssued())->toBeFalse()
        ->and($letter->issued_at)->toBeNull()
        ->and($letter->document_id)->toBeNull()
        ->and(EmployeeDocument::query()->where('employee_id', $employee->id)->count())->toBe(0);

    // The review is decided once: a second decision is refused and drafts nothing more.
    expect(fn () => $this->reviews->confirm($review, 'Again', $this->hr))->toThrow(RuntimeException::class, 'already been decided')
        ->and(Letter::query()->count())->toBe(1);

    // Another decision under the same policy that is not a confirmation (an extension, no extension letter named) drafts nothing.
    $this->reviews->extend($colleagueReview, 2, 'Needs more time', $this->hr);
    expect(Letter::query()->where('employee_id', $colleague->id)->exists())->toBeFalse()
        ->and(Letter::query()->count())->toBe(1);
});

it('drafts a confirmation letter that waits for approval when the template requires approval', function () {
    $this->confirmationTemplate->update(['requires_approval' => true]);
    confirmationLetterPolicy(['review_lead_days' => 10, 'letter_on_confirm' => $this->confirmationTemplate->id]);
    [$employee, $review] = confirmationLetterReview();

    $this->reviews->confirm($review, null, $this->hr);

    $letter = Letter::query()->sole();
    expect($letter->employee_id)->toBe($employee->id)
        ->and($letter->status)->toBe('pending_approval')
        ->and($letter->approved_at)->toBeNull()
        ->and($letter->issued_at)->toBeNull()
        ->and($letter->document_id)->toBeNull();
});

it('drafts no letter on confirmation when the confirmation policy names no letter, or there is no confirmation policy', function () {
    // No confirmation policy at all.
    [$first, $firstReview] = confirmationLetterReview();
    $this->reviews->confirm($firstReview, 'Confirmed', $this->hr);
    expect($first->refresh()->lifecycle_state)->toBe(LifecycleState::Confirmed)
        ->and(Letter::query()->count())->toBe(0);

    // A confirmation policy with the letter switched off (no template named).
    confirmationLetterPolicy(['review_lead_days' => 10, 'allow_extend' => true]);
    [$second, $secondReview] = confirmationLetterReview();
    $this->reviews->confirm($secondReview, 'Confirmed', $this->hr);
    expect($second->refresh()->lifecycle_state)->toBe(LifecycleState::Confirmed)
        ->and(Letter::query()->count())->toBe(0)
        ->and(Employee::query()->whereKey([$first->id, $second->id])->where('lifecycle_state', LifecycleState::Confirmed->value)->count())->toBe(2);
});
