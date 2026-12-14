<?php

use App\Domain\Alumni\Models\AlumniFeedback;
use App\Domain\Alumni\Models\AlumniProfile;
use App\Domain\Alumni\Services\AlumniFeedbackAnalytics;
use App\Domain\Alumni\Services\AlumniFeedbacks;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Feedback\Models\FeedbackTemplate;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\AlumniFeedbackResults;
use App\Filament\Pages\AlumniPortal;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';

/* Alumni feedback: alumni rate the company from the alumni portal (off by default, once per interval, questions from the
   alumni feedback template); HR sees only ended quarters with enough answers, never who said what. */

beforeEach(function () {
    $this->travelTo('2026-05-10 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->feedbacks = app(AlumniFeedbacks::class);
    $this->settings = app(SettingsRepository::class);
    $this->alumnus = employeeWithUser(null, ['alumni.portal']);
    $this->profile = AlumniProfile::create(['employee_id' => $this->alumnus->id, 'exited_on' => '2026-03-31', 'portal_enabled' => true]);
});

function alumniTemplate(): FeedbackTemplate
{
    return FeedbackTemplate::create(['code' => 'ALUMNI', 'name' => 'Alumni feedback', 'process' => 'alumni', 'questions' => [
        ['title' => 'Would you work with us again?', 'type' => 'yes_no'],
        ['title' => 'How was your manager?', 'type' => 'rating', 'scale_max' => 5, 'mandatory' => false],
        ['title' => 'What should we change?', 'type' => 'text', 'mandatory' => false],
    ]]);
}

/** A feedback given on a date by a new former employee (straight to the table: the analytics read what is stored). */
function alumniFeedbackOn(string $date, int $rating, ?string $comment = null, array $answers = [], ?FeedbackTemplate $template = null): AlumniFeedback
{
    $employee = Employee::factory()->create();
    $profile = AlumniProfile::create(['employee_id' => $employee->id, 'exited_on' => '2025-06-30']);
    $feedback = AlumniFeedback::create(['alumni_profile_id' => $profile->id, 'employee_id' => $employee->id, 'feedback_template_id' => $template?->id, 'rating' => $rating,
        'comments' => $comment, 'questions' => $template?->questions, 'answers' => $answers ?: null]);
    $feedback->forceFill(['created_at' => $date.' 12:00:00'])->saveQuietly();

    return $feedback;
}

it('is off by default, then lets an alumnus rate the company with the template\'s questions, once per interval', function () {
    $user = $this->alumnus->user;
    expect(config('humiq.settings')['alumni.feedback.enabled'])->toBeFalse()
        ->and($this->feedbacks->mayGive($this->profile))->toBeFalse()
        ->and(fn () => $this->feedbacks->give($this->profile, 4, null, [], $user))->toThrow(RuntimeException::class, 'not open');

    $this->settings->set('alumni.feedback.enabled', true, 'test');
    $template = alumniTemplate();
    $other = employeeWithUser(null, ['alumni.portal']);
    expect($this->feedbacks->mayGive($this->profile))->toBeTrue()
        ->and(fn () => $this->feedbacks->give($this->profile, 4, null, ['q1' => 'yes'], $other->user))->toThrow(RuntimeException::class, 'own alumni profile')
        ->and(fn () => $this->feedbacks->give($this->profile, 6, null, ['q1' => 'yes'], $user))->toThrow(RuntimeException::class, 'Rate from 1 to 5')
        ->and(fn () => $this->feedbacks->give($this->profile, 4, null, [], $user))->toThrow(RuntimeException::class, 'Answer "Would you work with us again?"')
        ->and(fn () => $this->feedbacks->give($this->profile, 4, str_repeat('x', 2001), ['q1' => 'yes'], $user))->toThrow(RuntimeException::class, 'longer than 2000');

    $feedback = $this->feedbacks->give($this->profile, '4', '  Good place to grow.  ', ['q1' => 'yes', 'q3' => 'More remote days', 'junk' => 'x'], $user);
    expect($feedback->rating)->toBe(4)->and($feedback->comments)->toBe('Good place to grow.')
        ->and($feedback->answers)->toBe(['q1' => 'yes', 'q3' => 'More remote days'])
        ->and(array_column($feedback->questions, 'title'))->toBe(array_column($template->questions, 'title'))
        ->and($feedback->feedback_template_id)->toBe($template->id)->and($feedback->employee_id)->toBe($this->alumnus->id);

    // The audit trail keeps that feedback was given and the rating masked — never the comment or the answers.
    $audit = AuditEvent::query()->where('entity_type', AlumniFeedback::class)->where('entity_id', $feedback->id)->sole();
    $changes = $audit->fieldChanges()->get()->keyBy('field');
    expect($audit->reason)->toBe('Alumni feedback given')
        ->and(array_intersect($changes->keys()->all(), ['comments', 'answers', 'questions']))->toBe([])
        ->and($changes['rating']->after)->toBe(config('humiq.audit.mask'));

    // Once a year by default; the template changing later never changes answers given.
    $template->update(['questions' => [['title' => 'Anything else?', 'type' => 'text']]]);
    expect($feedback->refresh()->questions[0]['title'])->toBe('Would you work with us again?')
        ->and($this->feedbacks->mayGive($this->profile))->toBeFalse()
        ->and(fn () => $this->feedbacks->give($this->profile, 5, null, ['q1' => 'x'], $user))->toThrow(RuntimeException::class, 'again from 10 May 2027');
    $this->travelTo('2027-05-10 09:00:00');
    expect($this->feedbacks->mayGive($this->profile))->toBeTrue();
    $this->settings->set('alumni.feedback.every_days', 0, 'test');
    expect($this->feedbacks->mayGive($this->profile))->toBeFalse()
        ->and(fn () => $this->feedbacks->give($this->profile, 5, null, ['q1' => 'Anything'], $user))->toThrow(RuntimeException::class, 'already given');

    $this->profile->update(['portal_enabled' => false]);
    $this->settings->set('alumni.feedback.every_days', 365, 'test');
    expect($this->feedbacks->mayGive($this->profile->refresh()))->toBeFalse();
});

it('shows HR only quarters that have ended, each with enough answers, and texts only from enough of them', function () {
    $template = alumniTemplate();
    $analytics = app(AlumniFeedbackAnalytics::class);
    // Oct–Dec 2025: ten answers, ten comments; the manager rated by six, the free text by three.
    foreach ([5, 5, 4, 4, 4, 3, 3, 2, 5, 1] as $i => $rating) {
        alumniFeedbackOn('2025-1'.(0 + intdiv($i, 4)).'-0'.($i % 4 + 1), $rating, 'Comment '.chr(74 - $i), array_filter(['q1' => $i < 7 ? 'yes' : 'no', 'q2' => $i < 6 ? 4 : null, 'q3' => $i < 3 ? 'Text '.$i : null]), $template);
    }
    // Jan–Mar 2026: four answers (below k); April 2026: the quarter has not ended.
    foreach (['2026-01-15', '2026-02-15', '2026-03-31', '2026-03-31'] as $date) {
        alumniFeedbackOn($date, 2, 'Too few to show');
    }
    alumniFeedbackOn('2026-04-02', 1, 'Not yet');

    expect(array_column($analytics->periods(), 'key'))->toHaveCount(8)->and($analytics->periods()[0])->toMatchArray(['key' => '2026-Q1', 'label' => 'Jan–Mar 2026'])
        ->and($analytics->periods()[1]['key'])->toBe('2025-Q4');

    $q1 = $analytics->results($this->hr, '2026-Q1');
    expect($q1)->toMatchArray(['suppressed' => true, 'responses' => null, 'average' => null, 'comments' => null, 'questions' => [], 'distribution' => []]);

    $q4 = $analytics->results($this->hr, '2025-Q4');
    expect($q4['suppressed'])->toBeFalse()->and($q4['responses'])->toBe(10)->and($q4['average'])->toBe(3.6)
        ->and($q4['distribution'])->toBe([5 => 3, 4 => 3, 3 => 2, 2 => 1, 1 => 1])
        ->and($q4['comments'])->toBe(['Comment A', 'Comment B', 'Comment C', 'Comment D', 'Comment E', 'Comment F', 'Comment G', 'Comment H', 'Comment I', 'Comment J'])
        ->and($q4['questions'][0])->toMatchArray(['title' => 'Would you work with us again?', 'answered' => 10, 'counts' => ['Yes' => 7, 'No' => 3]])
        ->and($q4['questions'][1])->toMatchArray(['answered' => 6, 'average' => 4.0, 'scale_max' => 5])
        ->and($q4['questions'][2])->toMatchArray(['answered' => null, 'texts' => null]);

    expect(fn () => $analytics->results($this->hr, '2026-Q2'))->toThrow(RuntimeException::class, 'quarter that has ended')
        ->and(fn () => $analytics->results(tenantUser($this->tenant, ['alumni.view']), '2025-Q4'))->toThrow(RuntimeException::class, 'cannot see alumni feedback')
        ->and(config('humiq.roles.hr-manager.permissions'))->toContain('alumni.*')
        ->and(config('humiq.roles.auditor.permissions'))->not->toContain('alumni.feedback');
});

it('asks alumni from the portal and shows HR the results page', function () {
    Filament::getPanel('admin')->boot();
    alumniTemplate();

    $this->actingAs($this->alumnus->user);
    Livewire::test(AlumniPortal::class)->assertActionHidden('feedback');
    $this->settings->set('alumni.feedback.enabled', true, 'test');
    Livewire::test(AlumniPortal::class)
        ->assertActionVisible('feedback')
        ->callAction('feedback', data: ['rating' => 5, 'answers' => ['q1' => 'yes'], 'comments' => 'Thanks'])
        ->assertHasNoActionErrors()
        ->assertNotified('Thank you for your feedback');
    expect(AlumniFeedback::query()->withoutGlobalScopes()->sole())->rating->toBe(5)->comments->toBe('Thanks');
    $this->get(AlumniFeedbackResults::getUrl())->assertForbidden();

    $this->actingAs($this->hr);
    $this->get(AlumniFeedbackResults::getUrl())->assertOk()->assertSee('Alumni feedback')->assertSee('Fewer than 5 responses.');
});
