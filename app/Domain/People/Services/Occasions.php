<?php

namespace App\Domain\People\Services;

use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Experience\Services\RoleLens;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Events\EmployeeLifecycleChanged;
use App\Domain\Notifications\Services\Notifier;
use App\Domain\People\Models\BirthdayWish;
use App\Domain\People\Models\Occasion;
use App\Domain\People\Models\OccasionReaction;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Recognition\Services\SocialWall;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Special occasions: the wish the system sends the person, the notice their colleagues get, and the wishes and emojis
 * colleagues send back.
 *
 * - **E-mail** goes only to the person the occasion is about (with an in-app copy), from the organisation's template
 *   (celebration.{group}.mail_subject / greeting_message). **Colleagues** are told in-app only: one notice for everything
 *   new in the run, never one per person.
 * - Birthdays and anniversaries come from the calendar (Birthdays, Anniversaries). Promotions, confirmations, new joiners
 *   and salary increments are recorded when the change is applied and celebrated on the day it takes effect, or on the
 *   day it was recorded when that is later — but not when it took effect longer ago than MAX_AGE (history being loaded).
 * - A salary increment is private: only the employee hears of it, never with an amount, and no colleague, manager of
 *   celebrations, wall or list shows it.
 * - Everything is checked again on the day: a change undone in the meantime is not celebrated.
 */
final class Occasions
{
    /** label, the emoji of its e-mail and cards, and the settings group (celebration.{settings}.*). */
    public const KINDS = [
        'birthday' => ['label' => 'Birthday', 'emoji' => '🎂', 'settings' => 'birthdays'],
        'work_anniversary' => ['label' => 'Work anniversary', 'emoji' => '🏆', 'settings' => 'work_anniversary'],
        'wedding_anniversary' => ['label' => 'Wedding anniversary', 'emoji' => '💐', 'settings' => 'wedding_anniversary'],
        'promotion' => ['label' => 'Promotion', 'emoji' => '🚀', 'settings' => 'promotion'],
        'confirmation' => ['label' => 'Confirmation', 'emoji' => '🌟', 'settings' => 'confirmation'],
        'new_joiner' => ['label' => 'New joiner', 'emoji' => '👋', 'settings' => 'new_joiner'],
        'salary_increment' => ['label' => 'Salary increment', 'emoji' => '🎉', 'settings' => 'salary_increment'],
    ];

    /** Occasions a change brings about (the others come round every year). */
    public const EVENTS = ['promotion', 'confirmation', 'new_joiner', 'salary_increment'];

    /** Never shown to anyone but the person. */
    public const PRIVATE = ['salary_increment'];

    public const REACTIONS = ['party' => '🎉', 'cake' => '🎂', 'clap' => '👏', 'heart' => '❤️', 'star' => '🌟', 'smile' => '😊'];

    public const REACTION_LABELS = ['party' => 'Celebrate', 'cake' => 'Cake', 'clap' => 'Applause', 'heart' => 'Love', 'star' => 'Star', 'smile' => 'Smile'];

    /** Days (the day itself included) colleagues may congratulate someone on an EVENTS occasion. */
    public const WISH_DAYS = 7;

    /** How long ago a change may have taken effect and still be celebrated once recorded. */
    private const MAX_AGE = ['promotion' => 90, 'confirmation' => 90, 'salary_increment' => 90, 'new_joiner' => 7];

    /** Pay changes that are not a raise of pay in force. */
    private const NOT_INCREMENTS = ['hire', 'rehire', 'correction'];

    public const SUBJECT_MAX = 150;

    public const MESSAGE_MAX = 2000;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Birthdays $birthdays,
        private readonly Anniversaries $anniversaries,
        private readonly AccessScopes $scopes,
        private readonly Notifier $notifier,
    ) {}

    // ---- Settings and templates ---------------------------------------------------------------------------------------

    public static function settingKey(string $kind, string $key): string
    {
        return 'celebration.'.(self::KINDS[$kind]['settings'] ?? throw new RuntimeException("Unknown occasion [{$kind}].")).'.'.$key;
    }

    public function setting(string $kind, string $key): mixed
    {
        return $this->settings->get(self::settingKey($kind, $key));
    }

    /** Whether the organisation celebrates $kind (birthdays always: only their greeting can be off). */
    public function enabled(string $kind): bool
    {
        return isset(self::KINDS[$kind]) && ($kind === 'birthday' || (bool) $this->setting($kind, 'enabled'));
    }

    /** Whether the person gets the organisation's own wish. */
    public function greets(string $kind): bool
    {
        return (bool) $this->setting($kind, $kind === 'birthday' ? 'greeting_enabled' : 'enabled');
    }

    /** Whether that wish is e-mailed too (birthdays follow "email the lists and the greeting" until chosen here). */
    public function mails(string $kind): bool
    {
        return (bool) ($this->setting($kind, 'mail') ?? $this->setting($kind, 'email'));
    }

    /** @return list<string> the occasions colleagues can see and the organisation celebrates */
    public function publicKinds(): array
    {
        return array_values(array_filter(array_keys(self::KINDS), fn (string $kind) => ! in_array($kind, self::PRIVATE, true) && $this->enabled($kind)));
    }

    /** @return array<string, string> placeholder => what it stands for, for $kind's template */
    public static function placeholders(string $kind): array
    {
        return ['{name}' => 'First name', '{full_name}' => 'Full name', '{organisation}' => 'Organisation']
            + match ($kind) {
                'work_anniversary' => ['{years}' => 'Years completed'],
                'promotion', 'new_joiner' => ['{designation}' => 'Designation', '{date}' => 'Date'],
                'confirmation', 'salary_increment' => ['{date}' => 'Date'],
                default => [],
            };
    }

    /**
     * $kind's wish as written (or $subject / $message being edited), filled in.
     *
     * @param  array<string, mixed>  $context
     * @return array{subject: string, message: string}
     */
    public function compose(string $kind, string $firstName, string $fullName, array $context = [], ?string $subject = null, ?string $message = null): array
    {
        $date = isset($context['date']) ? Carbon::parse($context['date'])->format('j F Y') : '';
        $values = ['{full_name}' => $fullName, '{years}' => Anniversaries::yearsLabel(max(1, (int) ($context['years'] ?? 1))),
            '{designation}' => (string) ($context['designation'] ?? 'your new role'), '{date}' => $date];
        $fill = fn (string $text) => trim($this->birthdays->render($text, $firstName, $values));

        return [
            'subject' => Str::limit((string) preg_replace('/\s+/', ' ', $fill($subject ?? (string) $this->setting($kind, 'mail_subject'))), 250, ''),
            'message' => $fill($message ?? (string) $this->setting($kind, 'greeting_message')),
        ];
    }

    /** Sample values for a preview of $kind's template. @return array<string, mixed> */
    public function sample(string $kind): array
    {
        return ['years' => 3, 'designation' => 'Senior Manager', 'date' => $this->birthdays->today()->toDateString()];
    }

    // ---- Recording (listeners) ----------------------------------------------------------------------------------------

    /** A promotion or a pay change was applied. */
    public function onEmployment(EmploymentEvent $event): void
    {
        $effective = $event->context['effective_date'] ?? null;
        if ($effective === null) {
            return;
        }
        if ($event->name === 'employee.promoted') {
            $this->record($event->employee, 'promotion', Carbon::parse($effective), $event->subject);
        } elseif ($event->name === 'employee.salary_changed' && ! in_array($event->context['change_type'] ?? null, self::NOT_INCREMENTS, true)) {
            $this->record($event->employee, 'salary_increment', Carbon::parse($effective), $event->subject);
        }
    }

    /** Someone was confirmed after probation, or became a working employee for the first time. */
    public function onLifecycle(EmployeeLifecycleChanged $event): void
    {
        $before = [null, LifecycleState::PreEmployee, LifecycleState::Preboarding, LifecycleState::Onboarding];
        if (in_array($event->to, [LifecycleState::Joined, LifecycleState::Probation, LifecycleState::Confirmed, LifecycleState::Active], true) && in_array($event->from, $before, true)) {
            $this->record($event->employee, 'new_joiner', $event->effectiveDate);
        } elseif ($event->to === LifecycleState::Confirmed) {
            // Not for a record being added as already confirmed.
            if ($event->employee->created_at === null || $event->employee->created_at->lt(now()->subDay())) {
                $this->record($event->employee, 'confirmation', $event->effectiveDate);
            }
        }
    }

    private function record(Employee $employee, string $kind, CarbonInterface $effective, ?Model $subject = null): void
    {
        $today = $this->birthdays->today()->toDateString();
        $on = $effective->toDateString();
        if ($on < Carbon::parse($today)->subDays(self::MAX_AGE[$kind])->toDateString()) {
            return;
        }
        // After the change is saved, and never able to stop it.
        DB::afterCommit(function () use ($employee, $kind, $on, $today, $subject) {
            try {
                $this->open($employee, $kind, Carbon::parse(max($on, $today)), ['date' => $on], $subject);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** The occasion of $kind on $day, made when there is none yet. @param  array<string, mixed>  $context */
    public function open(Employee $employee, string $kind, CarbonInterface $day, array $context = [], ?Model $subject = null): Occasion
    {
        $find = fn () => Occasion::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->getKey())->where('kind', $kind)
            ->whereDate('occurs_on', $day->toDateString())->first();
        if (($found = $find()) !== null) {
            return $found;
        }
        try {
            return DB::transaction(fn () => Occasion::query()->create([
                'employee_id' => $employee->getKey(), 'kind' => $kind, 'occurs_on' => $day->toDateString(), 'context' => $context === [] ? null : $context,
                'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->getKey(),
            ]));
        } catch (UniqueConstraintViolationException $e) {
            return $find() ?? throw $e;
        }
    }

    // ---- Sending (humiq:birthdays:send) -------------------------------------------------------------------------------

    /** The organisation's wish to the person: in-app, and by e-mail when chosen. Returns whether anything was sent. */
    public function greet(Occasion $occasion): bool
    {
        $occasion->update(['greeted_at' => now()]);
        $employee = $occasion->employee;
        $user = $employee?->user;
        if (! $this->greets($occasion->kind) || $user === null || ! $user->isActive()) {
            return false;
        }
        $wish = $this->compose($occasion->kind, (string) $employee->person->first_name, (string) $employee->person->display_name, (array) $occasion->context);
        $event = "celebration.{$occasion->kind}.greeting";
        $this->notifier->send([$user], ['in_app'], $wish['subject'], (string) preg_replace('/\s+/', ' ', $wish['message']), $event, $occasion);
        if ($this->mails($occasion->kind)) {
            $this->notifier->send([$user], ['email'], $wish['subject'], $wish['message'], $event, $occasion);
        }

        return true;
    }

    /** Greets everyone whose promotion, confirmation, joining or increment is due by $today, each once. Returns how many. */
    public function sendDue(CarbonInterface $today): int
    {
        $sent = 0;
        Occasion::query()->whereIn('kind', self::EVENTS)->whereNull('greeted_at')->whereDate('occurs_on', '<=', $today->toDateString())
            ->with(['employee.person', 'employee.user', 'employee.currentPosition.designation'])
            ->chunkById(200, function (Collection $occasions) use ($today, &$sent) {
                foreach ($occasions as $occasion) {
                    // Too old: the daily run was down, or the occasion was off, for longer than people may still wish.
                    $late = $occasion->occurs_on->toDateString() <= $today->copy()->subDays(self::WISH_DAYS)->toDateString();
                    if ($late || ! $this->enabled($occasion->kind) || ! $this->stands($occasion)) {
                        $occasion->delete();

                        continue;
                    }
                    if (Occasion::query()->whereKey($occasion->id)->whereNull('greeted_at')->update(['greeted_at' => now()]) !== 1) {
                        continue; // another run has it
                    }
                    if (($role = $this->designation($occasion)) !== null) {
                        $occasion->context = ['designation' => $role] + (array) $occasion->context;
                    }
                    $this->greet($occasion);
                    $this->postOnWall($occasion);
                    $sent++;
                }
            });

        return $sent;
    }

    /**
     * Tells colleagues in-app of the occasions not announced yet: each person one notice, of those they may see, never
     * their own. People who get HR's list of the day are not told again of what is on it. Returns the people told.
     */
    public function announce(CarbonInterface $today): int
    {
        $due = Occasion::query()->whereNotNull('greeted_at')->whereNull('announced_at')->whereNotIn('kind', self::PRIVATE)
            ->whereDate('occurs_on', '<=', $today->toDateString())->whereDate('occurs_on', '>', $today->copy()->subDays(self::WISH_DAYS)->toDateString())
            ->with(['employee.person', 'employee.currentManager'])->orderBy('id')->get();
        if ($due->isEmpty()) {
            return 0;
        }
        Occasion::query()->whereKey($due->modelKeys())->update(['announced_at' => now()]);

        $due = $due->filter(fn (Occasion $o) => $this->enabled($o->kind) && $this->shared($o) && in_array($o->employee->lifecycle_state, Birthdays::STATES, true)
            // Birthdays and anniversaries told to the manager or team only are sent by their own services.
            && (in_array($o->kind, self::EVENTS, true) ? $this->setting($o->kind, 'announce_to') !== 'none' : $this->setting($o->kind, 'announce_to') === 'everyone'))->values();
        if ($due->isEmpty()) {
            return 0;
        }

        $audience = [];
        foreach ($due as $occasion) {
            $audience[$occasion->id] = match ($this->setting($occasion->kind, 'announce_to')) {
                'manager' => array_filter([(int) $occasion->employee->currentManager?->manager_id]),
                'team' => $this->birthdays->team($occasion->employee),
                default => null,
            };
        }
        $listed = $this->listed();
        $states = Employee::query()->whereNotNull('user_id')->get(['id', 'user_id', 'lifecycle_state'])->keyBy('user_id');
        $told = 0;
        User::forCurrentTenant()->where('status', UserStatus::Active)
            ->whereHas('roles.permissions', fn (Builder $q) => $q->whereIn('key', ['celebration.view', 'celebration.manage']))
            ->chunkById(200, function (Collection $users) use ($due, $audience, $listed, $states, &$told) {
                foreach ($users as $user) {
                    $me = $states->get($user->id);
                    if ($me !== null && ! in_array($me->lifecycle_state, Birthdays::STATES, true)) {
                        continue;
                    }
                    $mine = $due->filter(fn (Occasion $o) => $o->employee_id !== $me?->id && ! in_array($user->id, $listed[$o->kind] ?? [], true)
                        && ($audience[$o->id] === null || in_array($me?->id, $audience[$o->id], true)));
                    $mine = $this->visibleTo($user, $mine);
                    if ($mine->isEmpty()) {
                        continue;
                    }
                    [$subject, $body, $event, $source] = $this->notice($mine);
                    $this->notifier->send([$user], ['in_app'], $subject, $body, $event, $source);
                    $told++;
                }
            });

        return $told;
    }

    /** @param  Collection<int, Occasion>  $occasions  @return array{0: string, 1: string, 2: string, 3: ?Occasion} */
    private function notice(Collection $occasions): array
    {
        if ($occasions->count() === 1) {
            $o = $occasions->first();
            $name = $o->employee->person->display_name;
            $role = $o->context['designation'] ?? null;
            $subject = match ($o->kind) {
                'birthday' => 'It’s '.$name.'’s birthday today',
                'work_anniversary' => 'It’s '.$name.'’s work anniversary today ('.Anniversaries::yearsLabel((int) ($o->context['years'] ?? 1)).')',
                'wedding_anniversary' => 'It’s '.$name.'’s wedding anniversary today',
                'promotion' => $name.' has been promoted'.($role ? ' to '.$role : ''),
                'confirmation' => $name.' has been confirmed',
                default => $name.' has joined us'.($role ? ' as '.$role : ''),
            };

            return [$subject, $o->kind === 'new_joiner' ? 'Say welcome to '.$o->employee->person->first_name.'.' : 'Send '.$o->employee->person->first_name.' your wishes.', "celebration.{$o->kind}.today", $o];
        }
        $names = $occasions->take(8)->map(fn (Occasion $o) => $o->employee->person->display_name.' ('.lcfirst(self::line($o->kind, (array) $o->context)).')')->implode(', ');
        $more = $occasions->count() - 8;

        return [$occasions->count().' colleagues to celebrate today', $names.($more > 0 ? " and {$more} more" : '').'. Send them your wishes.', 'celebration.day', null];
    }

    /** "Promoted to Manager", "3 years work anniversary" … @param  array<string, mixed>  $context */
    public static function line(string $kind, array $context): string
    {
        $role = $context['designation'] ?? null;

        return match ($kind) {
            'work_anniversary' => Anniversaries::yearsLabel((int) ($context['years'] ?? 1)).' work anniversary',
            'promotion' => $role ? 'Promoted to '.$role : 'Promoted',
            'confirmation' => 'Confirmed',
            'new_joiner' => $role ? 'Joined as '.$role : 'New joiner',
            default => self::KINDS[$kind]['label'],
        };
    }

    /** @return array<string, list<int>> occasion => users who get HR's list of the day for it */
    private function listed(): array
    {
        $lists = ['birthday' => $this->birthdays->roleHolders((array) $this->setting('birthday', 'notify_roles'))
            ->merge($this->setting('birthday', 'notify_admins_on_day') ? $this->birthdays->managers() : [])];
        foreach (array_keys(Anniversaries::KINDS) as $kind) {
            $lists[$kind] = $this->birthdays->roleHolders((array) $this->setting($kind, 'notify_roles'));
        }

        return array_map(fn (Collection $users) => $users->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all(), $lists);
    }

    /** The change behind the occasion still holds on the day. */
    private function stands(Occasion $occasion): bool
    {
        $employee = $occasion->employee;
        if ($employee === null || ! in_array($employee->lifecycle_state, Birthdays::STATES, true)) {
            return false;
        }

        return match ($occasion->kind) {
            'promotion' => EmployeePosition::query()->whereKey($occasion->subject_id)->where('employee_id', $employee->id)->where('change_type', 'promotion')->exists(),
            'confirmation' => $employee->confirmation_date !== null,
            'salary_increment' => $this->raised($employee, Carbon::parse($occasion->context['date'] ?? $occasion->occurs_on)),
            default => true,
        };
    }

    /** Pay from $on is higher than the pay before it (a correction on the same date replaces the first figure). */
    private function raised(Employee $employee, CarbonInterface $on): bool
    {
        $rows = EmployeeSalaryAssignment::query()->active()->where('employee_id', $employee->id)->whereDate('effective_from', '<=', $on->toDateString())
            ->orderByDesc('effective_from')->limit(2)->get(['id', 'ctc_annual', 'currency', 'effective_from']);
        [$new, $old] = [$rows->get(0), $rows->get(1)];

        return $new !== null && $old !== null && $new->effective_from->isSameDay($on) && $new->currency === $old->currency && (float) $new->ctc_annual > (float) $old->ctc_annual;
    }

    /** The role to name: a promotion's new designation (when it changed), a joiner's. */
    private function designation(Occasion $occasion): ?string
    {
        if ($occasion->kind === 'new_joiner') {
            return $occasion->employee->currentPosition?->designation?->name;
        }
        if ($occasion->kind !== 'promotion') {
            return null;
        }
        $position = EmployeePosition::query()->with('designation')->find($occasion->subject_id);
        $before = $position === null ? null : EmployeePosition::query()->where('employee_id', $occasion->employee_id)
            ->where('effective_from', '<', $position->effective_from)->orderByDesc('effective_from')->orderByDesc('id')->first();

        return $position === null || $before?->designation_id === $position->designation_id ? null : $position->designation?->name;
    }

    /** Promotions and confirmations on the social wall, when it is on (joiners and the yearly occasions post there already). */
    private function postOnWall(Occasion $occasion): void
    {
        if (! in_array($occasion->kind, ['promotion', 'confirmation'], true)) {
            return;
        }
        try {
            $title = 'Congratulations, '.$occasion->employee->person->display_name.'! '.self::line($occasion->kind, (array) $occasion->context).'.';
            app(SocialWall::class)->system('celebration', $occasion->employee, $occasion->employee, $title, null, "celebration:{$occasion->kind}:{$occasion->id}",
                ['kind' => $occasion->kind, 'icon' => 'heroicon-o-trophy']);
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ---- What colleagues see ------------------------------------------------------------------------------------------

    /** The people whose occasions of $kind $viewer may see. @return Builder<Employee> */
    public function query(string $kind, User $viewer): Builder
    {
        if (in_array($kind, self::PRIVATE, true) || ! $this->enabled($kind)) {
            return Employee::query()->whereRaw('1 = 0');
        }
        if ($kind === 'birthday') {
            return $this->birthdays->query($viewer);
        }
        if (isset(Anniversaries::KINDS[$kind])) {
            return $this->anniversaries->query($kind, $viewer);
        }

        return $this->birthdays->visible(Employee::query()->with(['person', 'user', 'currentPosition.designation', 'currentPosition.department'])
            ->whereIn('lifecycle_state', Birthdays::STATES), $viewer, (string) $this->setting($kind, 'visible_to'));
    }

    /** @param  Collection<int, Occasion>  $occasions  @return Collection<int, Occasion> those $viewer may see */
    private function visibleTo(User $viewer, Collection $occasions): Collection
    {
        if ($occasions->isEmpty()) {
            return $occasions;
        }
        $scoped = $this->scopes->isScoped($viewer);
        $all = $this->birthdays->canSeeAll($viewer);

        return $occasions->groupBy('kind')->flatMap(function (Collection $group, string $kind) use ($viewer, $scoped, $all) {
            // The common case needs no query per person: nothing limits the viewer and the occasion is for everyone.
            if (! $scoped && ($all || $this->setting($kind, 'visible_to') === 'organisation')) {
                return $group;
            }
            $ids = $this->query($kind, $viewer)->whereIn('employees.id', $group->pluck('employee_id')->unique()->all())->pluck('employees.id')->all();

            return $group->whereIn('employee_id', $ids);
        })->sortBy('id')->values();
    }

    /** The person lets colleagues know of it. */
    private function shared(Occasion $occasion): bool
    {
        return match ($occasion->kind) {
            'birthday' => (bool) $occasion->employee->person->birthday_shared,
            'wedding_anniversary' => (bool) $occasion->employee->person->wedding_anniversary_shared,
            default => ! in_array($occasion->kind, self::PRIVATE, true),
        };
    }

    /**
     * What $viewer can celebrate now: today's birthdays and anniversaries, and the promotions, confirmations and joiners
     * of the last WISH_DAYS days (once the person has been told), with the emojis so far.
     *
     * @return Collection<int, array{employee: Employee, kind: string, label: string, day: string, today: bool, mine: bool, wished: bool, reaction: ?string, reactions: array<string, int>}>
     */
    public function cards(User $viewer): Collection
    {
        if (! $viewer->hasPermission('celebration.view') && ! $this->birthdays->canSeeAll($viewer)) {
            return collect();
        }
        $today = $this->birthdays->today();
        $items = $this->birthdays->on($today, $viewer)->map(fn (Employee $e) => ['employee' => $e, 'kind' => 'birthday', 'context' => [], 'occurrence' => 0, 'on' => $today]);
        foreach ($this->anniversaries->enabledKinds() as $kind) {
            $items = $items->concat($this->anniversaries->on($kind, $today, $viewer)
                ->map(fn (Employee $e) => ['employee' => $e, 'kind' => $kind, 'context' => ['years' => Anniversaries::years($e, $today)], 'occurrence' => 0, 'on' => $today]));
        }
        $recent = $this->recent()->get();
        foreach ($recent->groupBy('kind') as $kind => $group) {
            $people = $this->query($kind, $viewer)->whereIn('employees.id', $group->pluck('employee_id')->unique()->all())->get()->keyBy('id');
            $items = $items->concat($group->filter(fn (Occasion $o) => $people->has($o->employee_id))
                ->map(fn (Occasion $o) => ['employee' => $people[$o->employee_id], 'kind' => $kind, 'context' => (array) $o->context, 'occurrence' => $o->occurrence(), 'on' => $o->occurs_on]));
        }
        if ($items->isEmpty()) {
            return collect();
        }

        $ids = $items->pluck('employee.id')->unique()->values()->all();
        $key = fn (int $employee, string $kind, CarbonInterface $on) => $employee.':'.$kind.':'.$on->toDateString();
        $occasions = Occasion::query()->withoutGlobalScope(AccessScope::class)->whereIn('employee_id', $ids)->whereDate('occurs_on', '<=', $today->toDateString())
            ->whereDate('occurs_on', '>', $today->copy()->subDays(self::WISH_DAYS)->toDateString())->with('reactions')->get()
            ->keyBy(fn (Occasion $o) => $key((int) $o->employee_id, $o->kind, $o->occurs_on));
        $wished = BirthdayWish::query()->withoutGlobalScope(AccessScope::class)->whereIn('employee_id', $ids)->where('sender_user_id', $viewer->getKey())->where('year', '>=', $today->year - 1)
            ->get()->mapWithKeys(fn (BirthdayWish $w) => ["{$w->employee_id}:{$w->kind}:{$w->year}:{$w->occurrence}" => true]);

        return $items->map(function (array $item) use ($viewer, $today, $occasions, $wished, $key) {
            $employee = $item['employee'];
            $reactions = $occasions->get($key((int) $employee->id, $item['kind'], $item['on']))?->reactions ?? collect();

            return [
                'employee' => $employee, 'kind' => $item['kind'], 'label' => self::line($item['kind'], $item['context']),
                'day' => $item['on']->toDateString() === $today->toDateString() ? 'Today' : $item['on']->format('D j M'),
                'today' => $item['on']->toDateString() === $today->toDateString(),
                'mine' => (int) $employee->user_id === (int) $viewer->getKey(),
                'wished' => $wished->has("{$employee->id}:{$item['kind']}:{$item['on']->year}:{$item['occurrence']}"),
                'reaction' => $reactions->firstWhere('user_id', $viewer->getKey())?->reaction,
                'reactions' => $reactions->countBy('reaction')->all(),
            ];
        })->values();
    }

    /** Promotions, confirmations and joiners colleagues may still congratulate. @return Builder<Occasion> */
    private function recent(): Builder
    {
        $today = $this->birthdays->today();

        return Occasion::query()->withoutGlobalScope(AccessScope::class)->whereIn('kind', array_diff(self::EVENTS, self::PRIVATE))->whereNotNull('greeted_at')
            ->whereDate('occurs_on', '<=', $today->toDateString())->whereDate('occurs_on', '>', $today->copy()->subDays(self::WISH_DAYS)->toDateString())->orderByDesc('occurs_on')->orderByDesc('id');
    }

    /** The occasion $sender may celebrate with $employee now; refused when it is their own, not visible, or over. */
    private function current(User $sender, Employee $employee, string $kind): Occasion
    {
        if (! isset(self::KINDS[$kind]) || ! $this->query($kind, $sender)->whereKey($employee->getKey())->exists()) {
            throw new RuntimeException('This occasion is not shared with you.');
        }
        if ((int) $employee->user_id === (int) $sender->getKey()) {
            throw new RuntimeException('You cannot wish yourself.');
        }
        $today = $this->birthdays->today();
        if (in_array($kind, self::EVENTS, true)) {
            return $this->recent()->where('kind', $kind)->where('employee_id', $employee->getKey())->first() ?? throw new RuntimeException('This occasion is over.');
        }
        $on = $kind === 'birthday' ? $this->birthdays->on($today, $sender) : $this->anniversaries->on($kind, $today, $sender);
        if (! $on->contains('id', $employee->getKey())) {
            throw new RuntimeException('Wishes can be sent on the day itself.');
        }

        return $this->open($employee, $kind, $today, $kind === 'work_anniversary' ? ['years' => Anniversaries::years($employee, $today)] : []);
    }

    /** $sender writes to $employee on their occasion; the person gets the message in-app. */
    public function wish(User $sender, Employee $employee, string $kind, string $message): BirthdayWish
    {
        if ($kind === 'birthday') {
            return $this->birthdays->wish($sender, $employee, $message);
        }
        if (isset(Anniversaries::KINDS[$kind])) {
            return $this->anniversaries->wish($kind, $sender, $employee, $message);
        }
        $message = trim(strip_tags($message));
        if ($message === '' || mb_strlen($message) > Birthdays::MESSAGE_MAX) {
            throw new RuntimeException('Write a message of at most '.Birthdays::MESSAGE_MAX.' characters.');
        }
        $occasion = $this->current($sender, $employee, $kind);
        $values = ['employee_id' => $employee->id, 'sender_user_id' => $sender->getKey(), 'kind' => $kind, 'year' => $occasion->occurs_on->year, 'occurrence' => $occasion->occurrence()];
        try {
            if (BirthdayWish::query()->withoutGlobalScope(AccessScope::class)->where($values)->exists()) {
                throw new RuntimeException('You have already wished '.$employee->person->display_name.'.');
            }
            $wish = BirthdayWish::create($values + ['sender_employee_id' => app(RoleLens::class)->employee($sender)?->id, 'message' => $message]);
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('You have already wished '.$employee->person->display_name.'.');
        }
        if ($employee->user?->isActive()) {
            $this->notifier->send([$employee->user], ['in_app'], $sender->name.($kind === 'new_joiner' ? ' welcomed you' : ' congratulated you'), $message, "celebration.{$kind}.wish", $wish);
        }

        return $wish;
    }

    /** $sender sends an emoji; the one already sent takes it back. The person is told once per occasion, not per emoji. */
    public function react(User $sender, Employee $employee, string $kind, string $reaction): ?OccasionReaction
    {
        if (! isset(self::REACTIONS[$reaction])) {
            throw new RuntimeException('Unknown reaction.');
        }
        $occasion = $this->current($sender, $employee, $kind);
        $row = OccasionReaction::query()->firstOrNew(['occasion_id' => $occasion->id, 'user_id' => $sender->getKey()]);
        if ($row->exists && $row->reaction === $reaction) {
            $row->delete();

            return null;
        }
        $row->reaction = $reaction;
        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            return OccasionReaction::query()->where('occasion_id', $occasion->id)->where('user_id', $sender->getKey())->first();
        }
        $first = Occasion::query()->withoutGlobalScope(AccessScope::class)->whereKey($occasion->id)->whereNull('cheered_at')->update(['cheered_at' => now()]) === 1;
        if ($first && $employee->user?->isActive()) {
            $this->notifier->send([$employee->user], ['in_app'], 'Colleagues are celebrating with you', $sender->name.' sent you '.self::REACTIONS[$reaction].'.', "celebration.{$kind}.wish", $occasion);
        }

        return $row;
    }

    /**
     * What colleagues sent $employee in the last 30 days, for every occasion.
     *
     * @return array{wishes: Collection<int, BirthdayWish>, reactions: Collection<int, OccasionReaction>}
     */
    public function received(Employee $employee): array
    {
        $since = now()->subDays(30);

        return [
            'wishes' => BirthdayWish::query()->with(['sender', 'senderEmployee.person'])->where('employee_id', $employee->id)->where('created_at', '>=', $since)->latest('id')->get(),
            'reactions' => OccasionReaction::query()->with('user')->where('created_at', '>=', $since)
                ->whereIn('occasion_id', Occasion::query()->where('employee_id', $employee->id)->select('id'))->latest('id')->get(),
        ];
    }
}
