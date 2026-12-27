<?php

use App\Domain\Employment\Actions\PromoteEmployeeAction;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Events\EmployeeLifecycleChanged;
use App\Domain\Notifications\Mail\NotificationMail;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\Organisation\Models\Designation;
use App\Domain\People\Models\BirthdayWish;
use App\Domain\People\Models\Occasion;
use App\Domain\People\Models\OccasionReaction;
use App\Domain\People\Services\Occasions;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Recognition\Models\WallPost;
use App\Domain\Recognition\Services\SocialWall;
use App\Filament\Pages\Birthdays as CelebrationsPage;
use App\Filament\Pages\Home;
use App\Filament\Pages\WishTemplates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/*
| Special occasions: the person gets the organisation's wish by e-mail (and in-app); colleagues get one in-app notice, and
| send wishes and emojis back. A salary increment stays between the organisation and the employee.
*/

function occasionTime(string $local): void
{
    test()->travelTo(Carbon::parse($local, 'Asia/Kolkata'));
}

function runOccasions(): void
{
    test()->artisan('humiq:birthdays:send')->assertSuccessful();
}

/** Deliveries of $event to $employee on $channel. */
function told(string $event, Employee $employee, string $channel = 'in_app')
{
    return NotificationDelivery::query()->where('event', $event)->where('user_id', $employee->user_id)->where('channel', $channel);
}

function promotedOn(Employee $employee, string $date): void
{
    app(PromoteEmployeeAction::class)->handle($employee, ['designation_id' => Designation::factory()->create(['name' => 'Team Lead'])->id], effectiveFrom: $date, reason: 'Well earned');
}

beforeEach(function () {
    occasionTime('2026-11-10 09:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->settings = app(SettingsRepository::class);
    $this->hr = tenantUser($this->tenant, ['employee.view', 'celebration.view', 'celebration.manage', 'settings.view', 'settings.update']);
    $this->manager = activeEmployee(null, ['celebration.view']);
    $this->asha = activeEmployee($this->manager, ['celebration.view']);
    $this->ravi = activeEmployee($this->manager, ['celebration.view']);
    $this->other = activeEmployee(null, ['celebration.view']);
    // Hired long ago as far as this test goes: nobody's own joining is celebrated.
    Occasion::query()->delete();
    occasionTime('2026-11-14 07:00');
});

it('celebrates a promotion on the day it takes effect: e-mail to the person, one in-app notice to everyone else', function () {
    promotedOn($this->asha, '2026-11-16');
    runOccasions();
    expect(NotificationDelivery::query()->where('event', 'like', 'celebration.promotion.%')->exists())->toBeFalse();

    occasionTime('2026-11-16 07:00');
    runOccasions();
    expect(told('celebration.promotion.greeting', $this->asha, 'email')->value('subject'))->toBe('Congratulations on your promotion, '.$this->asha->person->first_name.'!')
        ->and(told('celebration.promotion.greeting', $this->asha, 'email')->value('body'))->toContain('Team Lead')->toContain($this->tenant->name)
        ->and(told('celebration.promotion.greeting', $this->asha)->count())->toBe(1);
    foreach ([$this->manager, $this->ravi, $this->other] as $colleague) {
        expect(told('celebration.promotion.today', $colleague)->pluck('subject')->all())->toBe([$this->asha->person->display_name.' has been promoted to Team Lead'])
            ->and(told('celebration.promotion.today', $colleague, 'email')->exists())->toBeFalse();
    }
    expect(told('celebration.promotion.today', $this->asha)->exists())->toBeFalse();

    // Once only.
    $before = NotificationDelivery::query()->count();
    occasionTime('2026-11-16 08:00');
    runOccasions();
    expect(NotificationDelivery::query()->count())->toBe($before);
});

it('celebrates a back-dated change when it is recorded, but not history being loaded', function () {
    promotedOn($this->asha, '2026-10-01');
    promotedOn($this->ravi, '2026-03-01');

    expect(Occasion::query()->where('kind', 'promotion')->pluck('employee_id')->all())->toBe([$this->asha->id])
        ->and(Occasion::query()->sole()->occurs_on->toDateString())->toBe('2026-11-14');
});

it('celebrates a confirmation and a new joiner, together in one notice', function () {
    EmployeeLifecycleChanged::dispatch($this->ravi, LifecycleState::Preboarding, LifecycleState::Joined, Carbon::parse('2026-11-14'), null);
    $this->asha->forceFill(['confirmation_date' => '2026-11-14'])->saveQuietly();
    EmployeeLifecycleChanged::dispatch($this->asha, LifecycleState::Probation, LifecycleState::Confirmed, Carbon::parse('2026-11-14'), null);
    runOccasions();

    expect(told('celebration.confirmation.greeting', $this->asha, 'email')->value('body'))->toContain('confirmed from 14 November 2026')
        ->and(told('celebration.new_joiner.greeting', $this->ravi, 'email')->value('subject'))->toStartWith('Welcome to ')
        ->and(told('celebration.day', $this->other)->value('subject'))->toBe('2 colleagues to celebrate today')
        ->and(NotificationDelivery::query()->where('user_id', $this->other->user_id)->where('event', 'like', 'celebration.%')->count())->toBe(1)
        // The two of them hear of each other only.
        ->and(told('celebration.new_joiner.today', $this->asha)->exists())->toBeTrue()
        ->and(told('celebration.confirmation.today', $this->ravi)->exists())->toBeTrue();
});

it('tells only the employee of a salary increment, without the amount', function () {
    compensate($this->asha, 600000, '2025-01-01');
    compensate($this->asha, 725000, '2026-11-14', changeType: 'annual_increment');
    compensate($this->ravi, 600000, '2025-01-01');
    compensate($this->ravi, 500000, '2026-11-14', changeType: 'revision'); // a cut is nothing to celebrate
    $this->settings->set('engage.wall.enabled', true);
    runOccasions();

    expect(told('celebration.salary_increment.greeting', $this->asha, 'email')->value('body'))->toContain('14 November 2026')->not->toContain('725')->not->toContain('600')
        ->and(NotificationDelivery::query()->where('event', 'like', 'celebration.%')->where('user_id', '!=', $this->asha->user_id)->exists())->toBeFalse()
        ->and(NotificationDelivery::query()->where('event', 'like', 'celebration.salary_increment%')->where('user_id', '!=', $this->asha->user_id)->exists())->toBeFalse()
        ->and(WallPost::query()->exists())->toBeFalse();

    $occasions = app(Occasions::class);
    foreach ([$this->ravi->user, $this->hr] as $viewer) {
        expect($occasions->cards($viewer))->toHaveCount(0)
            ->and(fn () => $occasions->react($viewer, $this->asha, 'salary_increment', 'party'))->toThrow(RuntimeException::class, 'not shared')
            ->and(fn () => $occasions->wish($viewer, $this->asha, 'salary_increment', 'Hi'))->toThrow(RuntimeException::class, 'not shared');
    }
});

it('does not celebrate a change undone before its day, or an occasion switched off', function () {
    promotedOn($this->asha, '2026-11-16');
    $this->asha->forceFill(['lifecycle_state' => LifecycleState::Exited])->saveQuietly();
    promotedOn($this->ravi, '2026-11-16');
    $this->settings->set('celebration.promotion.enabled', false);
    occasionTime('2026-11-16 07:00');
    runOccasions();

    expect(NotificationDelivery::query()->where('event', 'like', 'celebration.promotion.%')->exists())->toBeFalse()->and(Occasion::query()->count())->toBe(0);
});

it('lets colleagues write and send emojis for a week, and tells the person of emojis once', function () {
    promotedOn($this->asha, '2026-11-14');
    $occasions = app(Occasions::class);
    // Not before the person has been told.
    expect(fn () => $occasions->wish($this->other->user, $this->asha, 'promotion', 'Early'))->toThrow(RuntimeException::class);
    runOccasions();

    $occasions->react($this->other->user, $this->asha, 'promotion', 'party');
    $occasions->react($this->ravi->user, $this->asha, 'promotion', 'clap');
    $occasions->react($this->ravi->user, $this->asha, 'promotion', 'heart');
    expect(OccasionReaction::query()->pluck('reaction', 'user_id')->all())->toBe([$this->other->user_id => 'party', $this->ravi->user_id => 'heart'])
        ->and(told('celebration.promotion.wish', $this->asha)->count())->toBe(1)
        ->and($occasions->react($this->ravi->user, $this->asha, 'promotion', 'heart'))->toBeNull()
        ->and(OccasionReaction::query()->count())->toBe(1);

    $occasions->wish($this->other->user, $this->asha, 'promotion', '<b>Well done!</b>');
    expect(BirthdayWish::query()->value('message'))->toBe('Well done!')
        ->and(fn () => $occasions->wish($this->other->user, $this->asha, 'promotion', 'Again'))->toThrow(RuntimeException::class, 'already wished')
        ->and(fn () => $occasions->react($this->asha->user, $this->asha, 'promotion', 'party'))->toThrow(RuntimeException::class, 'yourself')
        ->and(fn () => $occasions->react($this->other->user, $this->asha, 'promotion', '<script>'))->toThrow(RuntimeException::class, 'Unknown');

    occasionTime('2026-11-21 10:00');
    expect(fn () => $occasions->react($this->ravi->user, $this->asha, 'promotion', 'party'))->toThrow(RuntimeException::class, 'over')
        ->and($occasions->cards($this->ravi->user))->toHaveCount(0);

    // A second promotion the same year is a new occasion.
    promotedOn($this->asha, '2026-12-01');
    occasionTime('2026-12-01 07:00');
    runOccasions();
    $occasions->wish($this->other->user, $this->asha, 'promotion', 'Twice in a year!');
    expect(BirthdayWish::query()->count())->toBe(2);
});

it('sends an emoji on a birthday, never on one kept private', function () {
    $this->asha->person->update(['date_of_birth' => '1994-11-14']);
    $this->ravi->person->update(['date_of_birth' => '1990-11-14', 'birthday_shared' => false]);
    runOccasions();

    expect(told('celebration.birthday.today', $this->other)->pluck('subject')->all())->toBe(['It’s '.$this->asha->person->display_name.'’s birthday today'])
        // HR has the day's list, and is not told twice.
        ->and(NotificationDelivery::query()->where('user_id', $this->hr->id)->where('event', 'like', 'celebration.%')->where('channel', 'in_app')->count())->toBe(1);

    $this->actingAs($this->other->user);
    Livewire::test(Home::class)->assertSee('Birthdays today')->call('cheer', $this->asha->id, 'birthday', 'cake')->call('cheer', $this->ravi->id, 'birthday', 'cake')->assertNotified('Could not send');
    expect(OccasionReaction::query()->with('occasion')->get()->pluck('occasion.employee_id')->all())->toBe([$this->asha->id]);
});

it('shows every occasion on Celebrations, with the wishes received', function () {
    promotedOn($this->asha, '2026-11-14');
    runOccasions();

    $this->actingAs($this->other->user);
    Livewire::test(CelebrationsPage::class)->assertSet('kind', 'all')->assertSee('Promoted to Team Lead')
        ->call('cheer', $this->asha->id, 'promotion', 'party')
        ->callAction('wishOccasion', ['message' => 'So well deserved'], ['employee' => $this->asha->id, 'kind' => 'promotion'])->assertNotified('Wishes sent to '.$this->asha->person->first_name)
        ->assertSee('Wished')->assertActionHidden('templates');

    $this->actingAs($this->asha->user);
    $this->get(CelebrationsPage::getUrl())->assertOk()->assertSee('Wishes for you')->assertSee('So well deserved')->assertSee('🎉', false);
});

it('posts promotions on the social wall when it is on', function () {
    $this->settings->set('engage.wall.enabled', true);
    foreach ([$this->ravi, $this->other] as $e) {
        $e->user->roles()->first()->permissions()->syncWithoutDetaching(app(PermissionRegistry::class)->idsMatching(['wall.view']));
    }
    promotedOn($this->asha, '2026-11-14');
    runOccasions();

    expect(app(SocialWall::class)->feed($this->other->user->fresh())->pluck('title')->all())->toBe(['Congratulations, '.$this->asha->person->display_name.'! Promoted to Team Lead.']);
});

it('lets celebration managers write each occasion’s template, preview it and e-mail themselves a test', function () {
    Mail::fake();
    $this->actingAs($this->other->user);
    $this->get(WishTemplates::getUrl())->assertForbidden();

    $this->actingAs($this->hr);
    $this->get(WishTemplates::getUrl())->assertOk()->assertSee('Salary increment');
    $page = Livewire::test(WishTemplates::class)->call('choose', 'promotion')
        ->assertFormFieldExists('announce_to')
        ->fillForm(['subject' => 'Bravo {name}', 'message' => 'Now {designation} at {organisation} <b>x</b>', 'mail' => true])
        ->assertSee('Now Senior Manager at '.$this->tenant->name)
        ->call('sendTest')->call('save')->assertHasNoFormErrors()->assertNotified('Promotion wish saved');
    Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo($this->hr->email) && str_starts_with($mail->subjectLine, 'Bravo ') && str_contains($mail->render(), '🚀') && ! str_contains($mail->render(), '<b>x</b>'));
    expect($this->settings->get('celebration.promotion.mail_subject'))->toBe('Bravo {name}');

    $page->call('restoreDefault')->assertFormSet(['subject' => 'Congratulations on your promotion, {name}!']);
    $page->call('choose', 'salary_increment')->assertFormFieldHidden('announce_to')->call('choose', 'nonsense')->assertSet('kind', 'salary_increment');

    promotedOn($this->asha, '2026-11-14');
    runOccasions();
    expect(told('celebration.promotion.greeting', $this->asha, 'email')->value('subject'))->toBe('Bravo '.$this->asha->person->first_name);
    Mail::assertSent(NotificationMail::class, fn (NotificationMail $mail) => $mail->hasTo($this->asha->user->email) && ($mail->look['view'] ?? null) === 'mail.occasion' && str_contains($mail->render(), 'See your wishes'));
});

it('never lets a failed celebration stop the change behind it', function () {
    EmploymentEvent::dispatch('employee.promoted', $this->asha, $this->asha, ['effective_date' => '2026-11-14']);
    runOccasions();

    expect(told('celebration.promotion.greeting', $this->asha)->exists())->toBeFalse();
});
